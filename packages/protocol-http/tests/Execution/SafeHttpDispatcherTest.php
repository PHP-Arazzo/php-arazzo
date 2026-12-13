<?php

declare(strict_types=1);

namespace Alama\Arazzo\Tests\Protocol\Http\Execution;

use Alama\Arazzo\Protocol\Http\Exceptions\HttpPolicyViolationException;
use Alama\Arazzo\Protocol\Http\Execution\HostResolver;
use Alama\Arazzo\Protocol\Http\Execution\OutboundSafetyGuard;
use Alama\Arazzo\Protocol\Http\Execution\SafeHttpDispatcher;
use Alama\Arazzo\Protocol\Http\Policy\OutboundSafetyPolicy;
use Alama\Arazzo\Protocol\Http\Policy\TransferPolicy;
use GuzzleHttp\Client;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\Utils;
use Mockery;
use Psr\Http\Client\ClientInterface;

function pinningResolver(array $map): HostResolver
{
    return new class($map) extends HostResolver
    {
        /** @param array<string, list<string>> $map */
        public function __construct(private readonly array $map) {}

        public function resolveIps(string $host): array
        {
            return $this->map[strtolower($host)] ?? [];
        }
    };
}

test('it_pins_resolved_ip_against_dns_rebinding', function (): void {
    $capturedOptions = [];
    $guzzle = Mockery::mock(Client::class);
    $guzzle->shouldReceive('request')->once()->withArgs(function (string $method, string $uri, array $options) use (&$capturedOptions): bool {
        $capturedOptions[] = $options;

        return $method === 'GET' && $uri === 'https://api.example.com/items';
    })->andReturn(new Response(200, [], '{"ok":true}'));

    $resolver = pinningResolver(['api.example.com' => ['93.184.216.34']]);
    $dispatcher = new SafeHttpDispatcher($guzzle, new OutboundSafetyGuard($resolver));

    $response = $dispatcher->dispatch(
        new Request('GET', 'https://api.example.com/items'),
        OutboundSafetyPolicy::default(),
    );

    expect($response->getStatusCode())->toBe(200)
        ->and($capturedOptions[0]['curl'][CURLOPT_RESOLVE] ?? null)->toBe(['api.example.com:443:93.184.216.34']);
});

it('pins default HTTP port 80, explicit ports, and bracketed IPv6 addresses', function (): void {
    $capturedOptions = [];
    $guzzle = Mockery::mock(Client::class);
    $guzzle->shouldReceive('request')->twice()->withArgs(function (string $method, string $uri, array $options) use (&$capturedOptions): bool {
        $capturedOptions[] = $options;

        return true;
    })->andReturn(
        new Response(200, [], 'ok1'),
        new Response(200, [], 'ok2'),
    );

    $resolver = pinningResolver([
        'plain.example.com' => ['93.184.216.34'],
        'dual.example.com' => ['93.184.216.34', '2606:2800:220:1:248:1893:25c8:1946'],
    ]);
    $dispatcher = new SafeHttpDispatcher($guzzle, new OutboundSafetyGuard($resolver));

    $dispatcher->dispatch(new Request('GET', 'http://plain.example.com/ping'), OutboundSafetyPolicy::default());
    $dispatcher->dispatch(new Request('GET', 'https://dual.example.com:8443/ping'), OutboundSafetyPolicy::default());

    expect($capturedOptions[0]['curl'][CURLOPT_RESOLVE] ?? null)
        ->toBe(['plain.example.com:80:93.184.216.34'])
        ->and($capturedOptions[1]['curl'][CURLOPT_RESOLVE] ?? null)
        ->toBe(['dual.example.com:8443:93.184.216.34,[2606:2800:220:1:248:1893:25c8:1946]']);
});

it('re-pins each redirect hop to its own validated IP', function (): void {
    $capturedOptions = [];
    $guzzle = Mockery::mock(Client::class);
    $guzzle->shouldReceive('request')->twice()->withArgs(function (string $method, string $uri, array $options) use (&$capturedOptions): bool {
        $capturedOptions[] = $options;

        return true;
    })->andReturn(
        new Response(302, ['Location' => 'https://cdn.example.com/final']),
        new Response(200, [], 'done'),
    );

    $resolver = pinningResolver([
        'origin.example.com' => ['93.184.216.34'],
        'cdn.example.com' => ['93.184.216.35'],
    ]);
    $dispatcher = new SafeHttpDispatcher($guzzle, new OutboundSafetyGuard($resolver));

    $response = $dispatcher->dispatch(
        new Request('GET', 'https://origin.example.com/start'),
        OutboundSafetyPolicy::default(),
    );

    expect($response->getStatusCode())->toBe(200)
        ->and($capturedOptions[0]['curl'][CURLOPT_RESOLVE] ?? null)->toBe(['origin.example.com:443:93.184.216.34'])
        ->and($capturedOptions[1]['curl'][CURLOPT_RESOLVE] ?? null)->toBe(['cdn.example.com:443:93.184.216.35']);
});

it('omits CURLOPT_RESOLVE for canonical IP literals and relative URIs', function (): void {
    $capturedOptions = [];
    $guzzle = Mockery::mock(Client::class);
    $guzzle->shouldReceive('request')->twice()->withArgs(function (string $method, string $uri, array $options) use (&$capturedOptions): bool {
        $capturedOptions[] = $options;

        return true;
    })->andReturn(
        new Response(200, [], 'ip'),
        new Response(200, [], 'rel'),
    );

    $dispatcher = new SafeHttpDispatcher($guzzle, new OutboundSafetyGuard(pinningResolver([])));

    $dispatcher->dispatch(new Request('GET', 'https://93.184.216.34/items'), OutboundSafetyPolicy::default());
    $dispatcher->dispatch(new Request('GET', '/relative/items'), OutboundSafetyPolicy::default());

    expect($capturedOptions[0])->not->toHaveKey('curl')
        ->and($capturedOptions[1])->not->toHaveKey('curl');
});

it('dispatches non-Guzzle PSR-18 clients via sendRequest after validating resolved IPs', function (): void {
    $psrClient = Mockery::mock(ClientInterface::class);
    $psrClient->shouldReceive('sendRequest')->once()->andReturn(new Response(200, [], 'psr18'));

    $resolver = pinningResolver(['api.example.com' => ['93.184.216.34']]);
    $dispatcher = new SafeHttpDispatcher($psrClient, new OutboundSafetyGuard($resolver));

    $response = $dispatcher->dispatch(
        new Request('GET', 'https://api.example.com/items'),
        OutboundSafetyPolicy::default(),
        5.0,
    );

    expect($response->getStatusCode())->toBe(200);
});

it('applies the default total timeout when the step omits timeoutSeconds', function (): void {
    $capturedOptions = [];
    $guzzle = Mockery::mock(Client::class);
    $guzzle->shouldReceive('request')->once()->withArgs(function (string $method, string $uri, array $options) use (&$capturedOptions): bool {
        $capturedOptions[] = $options;

        return $method === 'GET' && $uri === 'https://api.example.com/items';
    })->andReturn(new Response(200, [], '{"ok":true}'));

    $resolver = pinningResolver(['api.example.com' => ['93.184.216.34']]);
    $dispatcher = new SafeHttpDispatcher($guzzle, new OutboundSafetyGuard($resolver));

    $response = $dispatcher->dispatch(
        new Request('GET', 'https://api.example.com/items'),
        OutboundSafetyPolicy::default(),
    );

    expect($response->getStatusCode())->toBe(200)
        ->and($capturedOptions[0]['timeout'])->toBe(TransferPolicy::DEFAULT_TOTAL_TIMEOUT)
        ->and($capturedOptions[0]['connect_timeout'])->toBe(TransferPolicy::DEFAULT_CONNECT_TIMEOUT);
});

it('applies an explicit timeoutSeconds over the default total timeout', function (): void {
    $capturedOptions = [];
    $guzzle = Mockery::mock(Client::class);
    $guzzle->shouldReceive('request')->once()->withArgs(function (string $method, string $uri, array $options) use (&$capturedOptions): bool {
        $capturedOptions[] = $options;

        return $method === 'GET' && $uri === 'https://api.example.com/items';
    })->andReturn(new Response(200, [], '{"ok":true}'));

    $resolver = pinningResolver(['api.example.com' => ['93.184.216.34']]);
    $dispatcher = new SafeHttpDispatcher($guzzle, new OutboundSafetyGuard($resolver));

    $response = $dispatcher->dispatch(
        new Request('GET', 'https://api.example.com/items'),
        OutboundSafetyPolicy::default(),
        5.0,
    );

    expect($response->getStatusCode())->toBe(200)
        ->and($capturedOptions[0]['timeout'])->toBe(5.0)
        ->and($capturedOptions[0]['connect_timeout'])->toBe(TransferPolicy::DEFAULT_CONNECT_TIMEOUT);
});

it('rejects non-Guzzle PSR-18 clients when no timeout is set', function (): void {
    $psrClient = Mockery::mock(ClientInterface::class);
    $psrClient->shouldNotReceive('sendRequest');

    $resolver = pinningResolver(['api.example.com' => ['93.184.216.34']]);
    $dispatcher = new SafeHttpDispatcher($psrClient, new OutboundSafetyGuard($resolver));

    try {
        $dispatcher->dispatch(
            new Request('GET', 'https://api.example.com/items'),
            OutboundSafetyPolicy::default(),
        );
        test()->fail('Expected HttpPolicyViolationException');
    } catch (HttpPolicyViolationException $e) {
        expect($e->getErrorCode())->toBe('transport.non_guzzle_timeout_unsupported');
    }
});

it('enforces the response size cap for non-Guzzle PSR-18 clients without buffering the full stream', function (): void {
    $stream = Utils::streamFor(str_repeat('a', 512));
    $psrClient = Mockery::mock(ClientInterface::class);
    $psrClient->shouldReceive('sendRequest')->once()->andReturn(new Response(200, [], $stream));

    $dispatcher = new SafeHttpDispatcher($psrClient, new OutboundSafetyGuard(pinningResolver([])));
    $policy = OutboundSafetyPolicy::default()->withTransfer(new TransferPolicy(maxResponseBytes: 64));

    try {
        $dispatcher->dispatch(
            new Request('GET', 'https://93.184.216.34/items'),
            $policy,
            5.0,
        );
        test()->fail('Expected HttpPolicyViolationException');
    } catch (HttpPolicyViolationException $e) {
        expect($e->getErrorCode())->toBe('transport.response_too_large');
    }
});
