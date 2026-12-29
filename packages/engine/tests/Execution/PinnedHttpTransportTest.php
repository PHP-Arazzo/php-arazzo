<?php

declare(strict_types=1);

namespace Alama\Arazzo\Tests\Engine\Execution;

use Alama\Arazzo\Engine\Execution\GuzzleCurlPinningInspector;
use Alama\Arazzo\Engine\Execution\PinnedHttpTransport;
use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface as GuzzleClientInterface;
use GuzzleHttp\Handler\CurlHandler;
use GuzzleHttp\Handler\CurlMultiHandler;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\Handler\Proxy;
use GuzzleHttp\Handler\StreamHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Mockery;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamInterface;

it('classifies Guzzle and non-Guzzle clients and cURL handler capabilities accurately', function (): void {
    $curlDirect = new Client(['handler' => new CurlHandler()]);
    $curlMulti = new Client(['handler' => HandlerStack::create(new CurlMultiHandler())]);
    $syncProxy = new Client(['handler' => HandlerStack::create(Proxy::wrapSync(new CurlMultiHandler(), new CurlHandler()))]);
    $tlsProxy = new Client(['handler' => HandlerStack::create(Proxy::wrapTlsFallback(new CurlHandler(), new StreamHandler()))]);
    $streamingCurlBoth = new Client(['handler' => HandlerStack::create(Proxy::wrapStreaming(new CurlHandler(), new CurlHandler()))]);
    $streamingProxyDefaultCurl = new Client(['handler' => HandlerStack::create(Proxy::wrapStreaming(new CurlHandler(), new StreamHandler()))]);
    $streamingProxyNoCurl = new Client(['handler' => HandlerStack::create(Proxy::wrapStreaming(new StreamHandler(), new StreamHandler()))]);
    $mockClient = new Client(['handler' => HandlerStack::create(new MockHandler([new Response(200)]))]);
    $streamDirect = new Client(['handler' => new StreamHandler()]);
    $defaultClient = new Client();
    $mockedGuzzle = Mockery::mock(Client::class);
    $closureClient = new Client([
        'handler' => HandlerStack::create(static fn () => Create::promiseFor(new Response(200))),
    ]);
    $noHandlerClient = new Client();
    (new \ReflectionProperty(Client::class, 'config'))->setValue($noHandlerClient, []);

    $psrOnlyClient = new class() implements ClientInterface
    {
        public function sendRequest(RequestInterface $request): ResponseInterface
        {
            return new Response(200);
        }
    };

    $customGuzzle = new class() implements ClientInterface, GuzzleClientInterface
    {
        public function send(RequestInterface $request, array $options = []): ResponseInterface
        {
            return new Response(200);
        }

        public function sendAsync(RequestInterface $request, array $options = []): PromiseInterface
        {
            return Create::promiseFor(new Response(200));
        }

        public function request(string $method, $uri, array $options = []): ResponseInterface
        {
            return new Response(200);
        }

        public function requestAsync(string $method, $uri, array $options = []): PromiseInterface
        {
            return Create::promiseFor(new Response(200));
        }

        public function getConfig(?string $option = null): mixed
        {
            return null;
        }

        public function sendRequest(RequestInterface $request): ResponseInterface
        {
            return new Response(200);
        }
    };

    expect(GuzzleCurlPinningInspector::isGuzzleClient($defaultClient))->toBeTrue()
        ->and(GuzzleCurlPinningInspector::isGuzzleClient($customGuzzle))->toBeTrue()
        ->and(GuzzleCurlPinningInspector::isGuzzleClient($psrOnlyClient))->toBeFalse()
        ->and(GuzzleCurlPinningInspector::canEnforceCurlResolve($curlDirect))->toBeTrue()
        ->and(GuzzleCurlPinningInspector::needsBufferedPinning($curlDirect))->toBeFalse()
        ->and(GuzzleCurlPinningInspector::canEnforceCurlResolve($curlMulti))->toBeTrue()
        ->and(GuzzleCurlPinningInspector::canEnforceCurlResolve($syncProxy))->toBeTrue()
        ->and(GuzzleCurlPinningInspector::canEnforceCurlResolve($tlsProxy))->toBeTrue()
        ->and(GuzzleCurlPinningInspector::canEnforceCurlResolve($streamingCurlBoth))->toBeTrue()
        ->and(GuzzleCurlPinningInspector::needsBufferedPinning($streamingCurlBoth))->toBeFalse()
        ->and(GuzzleCurlPinningInspector::canEnforceCurlResolve($streamingProxyDefaultCurl))->toBeTrue()
        ->and(GuzzleCurlPinningInspector::needsBufferedPinning($streamingProxyDefaultCurl))->toBeTrue()
        ->and(GuzzleCurlPinningInspector::canEnforceCurlResolve($streamingProxyNoCurl))->toBeFalse()
        ->and(GuzzleCurlPinningInspector::needsBufferedPinning($streamingProxyNoCurl))->toBeFalse()
        ->and(GuzzleCurlPinningInspector::canEnforceCurlResolve($mockClient))->toBeFalse()
        ->and(GuzzleCurlPinningInspector::canEnforceCurlResolve($streamDirect))->toBeFalse()
        ->and(GuzzleCurlPinningInspector::canEnforceCurlResolve($customGuzzle))->toBeFalse()
        ->and(GuzzleCurlPinningInspector::canEnforceCurlResolve($defaultClient))->toBeTrue()
        ->and(GuzzleCurlPinningInspector::canEnforceCurlResolve($mockedGuzzle))->toBeTrue()
        ->and(GuzzleCurlPinningInspector::canEnforceCurlResolve($closureClient))->toBeFalse()
        ->and(GuzzleCurlPinningInspector::needsBufferedPinning($closureClient))->toBeFalse()
        ->and(GuzzleCurlPinningInspector::canEnforceCurlResolve($noHandlerClient))->toBeFalse()
        ->and(PinnedHttpTransport::invokeGuzzleRequest($psrOnlyClient, new Request('GET', 'https://example.com'), []))->toBeNull();
});

it('builds CURLOPT_RESOLVE entries and safe Guzzle options', function (): void {
    $httpsReq = new Request('POST', 'https://api.example.com/soap', ['X-Test' => '1'], '<env/>');
    $httpReq = new Request('POST', 'http://plain.example.com/rpc');
    $ipv6Req = new Request('POST', 'https://dual.example.com:8443/rpc');
    $relReq = new Request('POST', '/relative');

    expect(PinnedHttpTransport::buildCurlResolve($httpsReq, ['93.184.216.34']))
        ->toBe('api.example.com:443:93.184.216.34')
        ->and(PinnedHttpTransport::buildCurlResolve($httpReq, ['93.184.216.34']))
        ->toBe('plain.example.com:80:93.184.216.34')
        ->and(PinnedHttpTransport::buildCurlResolve($ipv6Req, ['93.184.216.34', '2606:2800:220:1:248:1893:25c8:1946']))
        ->toBe('dual.example.com:8443:93.184.216.34,[2606:2800:220:1:248:1893:25c8:1946]')
        ->and(PinnedHttpTransport::buildCurlResolve($httpsReq, []))->toBeNull()
        ->and(PinnedHttpTransport::buildCurlResolve($relReq, ['93.184.216.34']))->toBeNull();

    $options = PinnedHttpTransport::buildGuzzleOptions(
        $httpsReq,
        connectTimeout: 5.0,
        totalTimeout: 15.0,
        curlResolve: 'api.example.com:443:93.184.216.34',
        stream: true,
    );

    expect($options['allow_redirects'])->toBeFalse()
        ->and($options['http_errors'])->toBeFalse()
        ->and($options['stream'])->toBeTrue()
        ->and($options['connect_timeout'])->toBe(5.0)
        ->and($options['timeout'])->toBe(15.0)
        ->and($options['body'])->toBe('<env/>')
        ->and($options['curl'][CURLOPT_RESOLVE])->toBe(['api.example.com:443:93.184.216.34']);

    $unpinnedOptions = PinnedHttpTransport::buildGuzzleOptions($httpsReq, 5.0, 15.0);
    expect($unpinnedOptions)->not->toHaveKey('curl');
});

it('enforces bounded streaming response reads and identifies 3xx redirect statuses', function (): void {
    expect(PinnedHttpTransport::isRedirectStatus(200))->toBeFalse()
        ->and(PinnedHttpTransport::isRedirectStatus(300))->toBeTrue()
        ->and(PinnedHttpTransport::isRedirectStatus(301))->toBeTrue()
        ->and(PinnedHttpTransport::isRedirectStatus(302))->toBeTrue()
        ->and(PinnedHttpTransport::isRedirectStatus(307))->toBeTrue()
        ->and(PinnedHttpTransport::isRedirectStatus(308))->toBeTrue()
        ->and(PinnedHttpTransport::isRedirectStatus(400))->toBeFalse();

    // Content-Length header exceeding cap closes stream without reading.
    $headerStream = Mockery::mock(StreamInterface::class);
    $headerStream->shouldNotReceive('read');
    $headerStream->shouldReceive('close')->once();
    $headerResponse = new Response(200, ['Content-Length' => '100'], $headerStream);
    expect(PinnedHttpTransport::readBoundedBody($headerResponse, 64))->toBeNull();

    // Streaming body exceeding cap without Content-Length stops early and closes stream.
    $bytesRead = 0;
    $reads = 0;
    $stream = Mockery::mock(StreamInterface::class);
    $stream->shouldReceive('isSeekable')->andReturn(false);
    $stream->shouldReceive('eof')->andReturnUsing(static fn (): bool => $reads >= 10);
    $stream->shouldReceive('read')->andReturnUsing(static function (int $length) use (&$reads, &$bytesRead): string {
        $reads++;
        $chunk = str_repeat('x', min($length, 40));
        $bytesRead += strlen($chunk);

        return $chunk;
    });
    $stream->shouldReceive('close')->once();

    expect(PinnedHttpTransport::readBoundedBody(new Response(200, [], $stream), 64))->toBeNull()
        ->and($bytesRead)->toBeLessThanOrEqual(65)
        ->and($reads)->toBe(2);

    // Payload at exact cap succeeds.
    $exact = new Response(200, ['Content-Length' => '64'], str_repeat('a', 64));
    expect(PinnedHttpTransport::readBoundedBody($exact, 64))->toBe(str_repeat('a', 64));
});
