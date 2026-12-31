<?php

declare(strict_types=1);

namespace Alama\Arazzo\Tests\Protocol\Http\Plugins\AsyncTransport;

use Alama\Arazzo\Contracts\Async\AsyncChannelTarget;
use Alama\Arazzo\Contracts\Async\AsyncMessageEnvelope;
use Alama\Arazzo\Contracts\Async\AsyncOutboundMessage;
use Alama\Arazzo\Contracts\Async\AsyncReceiveRequest;
use Alama\Arazzo\Contracts\Attributes\AsAsyncTransportPlugin;
use Alama\Arazzo\Contracts\Composition\TransportContext;
use Alama\Arazzo\Contracts\Discovery\PluginDiscovery;
use Alama\Arazzo\Contracts\Policy\Credential;
use Alama\Arazzo\Contracts\Policy\SourcePolicy;
use Alama\Arazzo\Protocol\AsyncApi\Exceptions\AsyncApiStepException;
use Alama\Arazzo\Protocol\Http\Exceptions\HttpPolicyViolationException;
use Alama\Arazzo\Protocol\Http\Execution\HostResolver;
use Alama\Arazzo\Protocol\Http\Plugins\AsyncTransport\HttpAsyncTransport;
use Alama\Arazzo\Protocol\Http\Policy\HttpPolicy;
use Alama\Arazzo\Protocol\Http\Policy\NetworkPolicy;
use Alama\Arazzo\Protocol\Http\Policy\OutboundSafetyPolicy;
use Alama\Arazzo\Protocol\Http\Policy\TransferPolicy;
use GuzzleHttp\Psr7\HttpFactory;
use GuzzleHttp\Psr7\Response;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

it('is discoverable via AsAsyncTransportPlugin and reports push-only capabilities', function (): void {
    $classes = PluginDiscovery::classesWith(AsAsyncTransportPlugin::class);
    expect($classes)->toContain(HttpAsyncTransport::class);

    $transport = HttpAsyncTransport::make();
    expect($transport->name())->toBe('http-async')
        ->and($transport->priority())->toBe(0)
        ->and($transport->protocols())->toBe(['http', 'https'])
        ->and($transport->supportsProtocol('HTTPS'))->toBeTrue()
        ->and($transport->supportsProtocol('mqtt'))->toBeFalse()
        ->and($transport->capabilities()->supportsBlockingReceive())->toBeFalse();
});

it('dispatches outbound HTTP AsyncAPI messages through SafeHttpDispatcher with SSRF and SourcePolicy enforcement', function (): void {
    $captured = null;
    $client = new class($captured) implements ClientInterface
    {
        public function __construct(public ?RequestInterface &$captured) {}

        public function sendRequest(RequestInterface $request): ResponseInterface
        {
            $this->captured = $request;

            return new Response(202, ['X-Accepted' => 'true']);
        }
    };

    $factory = new HttpFactory();
    $policy = HttpPolicy::default()->withSafety(
        OutboundSafetyPolicy::default()->withTransfer(
            TransferPolicy::default()->withAllowUnsafeClient(true),
        ),
    );
    $hostResolver = new class() extends HostResolver
    {
        public function resolveIps(string $host): array
        {
            return ['93.184.216.34'];
        }
    };

    $transport = HttpAsyncTransport::make(TransportContext::fromPsrClient($client, $factory), $policy)
        ->withHostResolver($hostResolver);

    $sourcePolicy = SourcePolicy::default()
        ->withHeader('X-Tenant', 'acme')
        ->withCredential('bearer', Credential::bearer('secret-tok'));

    $receipt = $transport->send(new AsyncOutboundMessage(
        target: new AsyncChannelTarget('https', 'https://broker.example.com/events?v=1', 'events', 'https://broker.example.com', 'broker'),
        envelope: new AsyncMessageEnvelope(['orderId' => 'o-1'], 'application/json', ['X-Trace' => 't-1'], [], ['origin' => 'api']),
        sourcePolicy: $sourcePolicy,
        timeoutSeconds: 3.0,
        stepId: 'publishOrder',
    ));

    expect($receipt->statusCode)->toBe(202)
        ->and($receipt->headers)->toBe(['X-Accepted' => 'true'])
        ->and($captured)->not->toBeNull()
        ->and((string) $captured->getUri())->toBe('https://broker.example.com/events?v=1&origin=api')
        ->and($captured->getHeaderLine('X-Trace'))->toBe('t-1')
        ->and($captured->getHeaderLine('X-Tenant'))->toBe('acme')
        ->and($captured->getHeaderLine('Authorization'))->toBe('Bearer secret-tok');

    // SSRF guard blocks link-local IP before calling PSR-18 client.
    $ssrfClient = new class() implements ClientInterface
    {
        public int $calls = 0;

        public function sendRequest(RequestInterface $request): ResponseInterface
        {
            $this->calls++;

            return new Response(200);
        }
    };
    $ssrfTransport = HttpAsyncTransport::make(
        TransportContext::fromPsrClient($ssrfClient, $factory),
        HttpPolicy::default()->withSafety(
            OutboundSafetyPolicy::default()->withNetwork(NetworkPolicy::default()->withBlockLinkLocal(true)),
        ),
    );

    expect(fn () => $ssrfTransport->send(new AsyncOutboundMessage(
        target: new AsyncChannelTarget('http', 'http://169.254.169.254/latest/meta-data/'),
        stepId: 'ssrf',
    )))->toThrow(HttpPolicyViolationException::class)
        ->and($ssrfClient->calls)->toBe(0);
});

it('throws AsyncApiStepException when receive() is called directly on push-only HttpAsyncTransport', function (): void {
    $transport = HttpAsyncTransport::make();

    expect(fn () => $transport->receive(new AsyncReceiveRequest(
        new AsyncChannelTarget('https', 'https://broker.example.com/hook', 'hook'),
        5000,
    )))->toThrow(AsyncApiStepException::class);
});
