<?php

declare(strict_types=1);

namespace Alama\Arazzo\Tests\Protocol\Http\Execution;

use Alama\Arazzo\Protocol\Http\Exceptions\HttpPolicyViolationException;
use Alama\Arazzo\Protocol\Http\Execution\GuzzleHandlerInspector;
use Alama\Arazzo\Protocol\Http\Execution\HostResolver;
use Alama\Arazzo\Protocol\Http\Execution\OutboundSafetyGuard;
use Alama\Arazzo\Protocol\Http\Execution\SafeHttpDispatcher;
use Alama\Arazzo\Protocol\Http\Policy\NetworkPolicy;
use Alama\Arazzo\Protocol\Http\Policy\OutboundSafetyPolicy;
use Alama\Arazzo\Protocol\Http\Policy\RedirectPolicy;
use Alama\Arazzo\Protocol\Http\Policy\TransferPolicy;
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

it('dispatches explicitly opted-in non-Guzzle PSR-18 clients via sendRequest after validating resolved IPs', function (): void {
    $psrClient = Mockery::mock(ClientInterface::class);
    $psrClient->shouldReceive('sendRequest')->once()->andReturn(new Response(200, [], 'psr18'));

    $resolver = pinningResolver(['api.example.com' => ['93.184.216.34']]);
    $dispatcher = new SafeHttpDispatcher($psrClient, new OutboundSafetyGuard($resolver));
    $policy = OutboundSafetyPolicy::default()->withTransfer(
        TransferPolicy::default()->withAllowUnsafeClient(true),
    );

    $response = $dispatcher->dispatch(
        new Request('GET', 'https://api.example.com/items'),
        $policy,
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

test('it_refuses_non_guzzle_psr18_client_even_when_step_timeout_is_set', function (): void {
    $psrClient = Mockery::mock(ClientInterface::class);
    $psrClient->shouldNotReceive('sendRequest');

    $resolver = pinningResolver(['api.example.com' => ['93.184.216.34']]);
    $dispatcher = new SafeHttpDispatcher($psrClient, new OutboundSafetyGuard($resolver));

    try {
        $dispatcher->dispatch(
            new Request('GET', 'https://api.example.com/items'),
            OutboundSafetyPolicy::default(),
            5.0,
        );
        test()->fail('Expected HttpPolicyViolationException');
    } catch (HttpPolicyViolationException $e) {
        expect($e->getErrorCode())->toBe(HttpPolicyViolationException::CODE_NON_GUZZLE_TIMEOUT)
            ->and($e->getMessage())->toContain('https://api.example.com/items')
            ->and($e->getMessage())->toContain('GuzzleHttp\\ClientInterface')
            ->and($e->getMessage())->toContain('withAllowUnsafeClient(true)');
    }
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
        expect($e->getErrorCode())->toBe(HttpPolicyViolationException::CODE_NON_GUZZLE_TIMEOUT)
            ->and($e->getMessage())->toContain('https://api.example.com/items');
    }
});

test('it_enforces_response_cap_for_opted_in_non_guzzle_client', function (): void {
    $totalBytesRead = 0;
    $reads = 0;
    $stream = Mockery::mock(StreamInterface::class);
    $stream->shouldReceive('isSeekable')->andReturn(false);
    $stream->shouldReceive('eof')->andReturnUsing(static function () use (&$reads): bool {
        return $reads >= 10;
    });
    $stream->shouldReceive('read')->andReturnUsing(static function (int $length) use (&$reads, &$totalBytesRead): string {
        $reads++;
        $chunk = str_repeat('a', min($length, 40));
        $totalBytesRead += strlen($chunk);

        return $chunk;
    });
    $stream->shouldReceive('close')->once();

    $psrClient = Mockery::mock(ClientInterface::class);
    $psrClient->shouldReceive('sendRequest')->once()->andReturn(new Response(200, [], $stream));

    $dispatcher = new SafeHttpDispatcher($psrClient, new OutboundSafetyGuard(pinningResolver([])));
    $policy = OutboundSafetyPolicy::default()->withTransfer(
        new TransferPolicy(maxResponseBytes: 64, allowUnsafeClient: true),
    );

    try {
        $dispatcher->dispatch(
            new Request('GET', 'https://93.184.216.34/items'),
            $policy,
            5.0,
        );
        test()->fail('Expected HttpPolicyViolationException');
    } catch (HttpPolicyViolationException $e) {
        expect($e->getErrorCode())->toBe(HttpPolicyViolationException::CODE_RESPONSE_TOO_LARGE)
            ->and($totalBytesRead)->toBeLessThanOrEqual(65)
            ->and($reads)->toBe(2);
    }
});

it('rejects unexpected 3xx redirects from opted-in non-Guzzle PSR-18 clients while permitting 304 Not Modified', function (): void {
    // 1. 302 with Location when maxRedirects=0 is rejected via redirect_limit before a second hop.
    $limitedClient = Mockery::mock(ClientInterface::class);
    $limitedClient->shouldReceive('sendRequest')->once()->andReturn(
        new Response(302, ['Location' => 'https://93.184.216.34/other']),
    );

    $noRedirectPolicy = OutboundSafetyPolicy::default()
        ->withRedirects(RedirectPolicy::default()->withMaxRedirects(0))
        ->withTransfer(TransferPolicy::default()->withAllowUnsafeClient(true));

    $limitedDispatcher = new SafeHttpDispatcher($limitedClient, new OutboundSafetyGuard(pinningResolver([])));

    try {
        $limitedDispatcher->dispatch(new Request('GET', 'https://93.184.216.34/items'), $noRedirectPolicy, 5.0);
        test()->fail('Expected HttpPolicyViolationException');
    } catch (HttpPolicyViolationException $e) {
        expect($e->getErrorCode())->toBe(HttpPolicyViolationException::CODE_REDIRECT_LIMIT);
    }

    // 2. 302 without Location (or 300/305) is rejected as unexpected_redirect and closes the response stream.
    $closedBody = Mockery::mock(StreamInterface::class);
    $closedBody->shouldReceive('close')->once();
    $missingLocationClient = Mockery::mock(ClientInterface::class);
    $missingLocationClient->shouldReceive('sendRequest')->once()->andReturn(
        new Response(302, [], $closedBody),
    );

    $optedInPolicy = OutboundSafetyPolicy::default()->withTransfer(
        TransferPolicy::default()->withAllowUnsafeClient(true),
    );
    $missingLocationDispatcher = new SafeHttpDispatcher($missingLocationClient, new OutboundSafetyGuard(pinningResolver([])));

    try {
        $missingLocationDispatcher->dispatch(new Request('GET', 'https://93.184.216.34/items'), $optedInPolicy, 5.0);
        test()->fail('Expected HttpPolicyViolationException');
    } catch (HttpPolicyViolationException $e) {
        expect($e->getErrorCode())->toBe(HttpPolicyViolationException::CODE_UNEXPECTED_REDIRECT)
            ->and($e->getMessage())->toContain('https://93.184.216.34/items')
            ->and($e->getMessage())->toContain('302');
    }

    // 3. 304 Not Modified is cache revalidation, not a redirect, so it is returned normally.
    $notModifiedClient = Mockery::mock(ClientInterface::class);
    $notModifiedClient->shouldReceive('sendRequest')->once()->andReturn(new Response(304));
    $notModifiedDispatcher = new SafeHttpDispatcher($notModifiedClient, new OutboundSafetyGuard(pinningResolver([])));

    $response = $notModifiedDispatcher->dispatch(new Request('GET', 'https://93.184.216.34/items'), $optedInPolicy, 5.0);
    expect($response->getStatusCode())->toBe(304);
});

test('it_rejects_unpinned_dispatch_when_handler_cannot_enforce_curlopt_resolve', function (): void {
    $resolver = pinningResolver(['api.example.com' => ['93.184.216.34']]);
    $guard = new OutboundSafetyGuard($resolver);
    $strictPrivate = OutboundSafetyPolicy::default()->withNetwork(
        NetworkPolicy::default()->withBlockPrivateNetworks(true),
    );

    // 1. Guzzle Client backed by StreamHandler (directly or via HandlerStack) cannot enforce CURLOPT_RESOLVE
    foreach ([
        new Client(['handler' => new StreamHandler()]),
        new Client(['handler' => HandlerStack::create(new StreamHandler())]),
    ] as $streamClient) {
        $dispatcher = new SafeHttpDispatcher($streamClient, $guard);

        try {
            $dispatcher->dispatch(new Request('GET', 'https://api.example.com/items'), $strictPrivate);
            test()->fail('Expected HttpPolicyViolationException for StreamHandler');
        } catch (HttpPolicyViolationException $e) {
            expect($e->getErrorCode())->toBe(HttpPolicyViolationException::CODE_UNPINNED_DISPATCH)
                ->and($e->getMessage())->toContain('CURLOPT_RESOLVE')
                ->and($e->getMessage())->toContain('withAllowUnsafeClient(true)');
        }
    }

    // 2. Guzzle Client backed by MockHandler or custom closure is rejected before invoking the handler
    $mockHandler = new MockHandler([new Response(200, [], 'should-not-run')]);
    $mockClient = new Client(['handler' => HandlerStack::create($mockHandler)]);
    $mockDispatcher = new SafeHttpDispatcher($mockClient, $guard);

    try {
        $mockDispatcher->dispatch(new Request('GET', 'https://api.example.com/items'), $strictPrivate);
        test()->fail('Expected HttpPolicyViolationException for MockHandler');
    } catch (HttpPolicyViolationException $e) {
        expect($e->getErrorCode())->toBe(HttpPolicyViolationException::CODE_UNPINNED_DISPATCH)
            ->and($mockHandler->count())->toBe(1);
    }

    $closureCalled = false;
    $closureClient = new Client([
        'handler' => HandlerStack::create(static function () use (&$closureCalled): PromiseInterface {
            $closureCalled = true;

            return Create::promiseFor(new Response(200, [], 'closure'));
        }),
    ]);
    $closureDispatcher = new SafeHttpDispatcher($closureClient, $guard);

    expect(fn () => $closureDispatcher->dispatch(new Request('GET', 'https://api.example.com/items'), $strictPrivate))
        ->toThrow(HttpPolicyViolationException::class)
        ->and($closureCalled)->toBeFalse();

    // 3. Explicit opt-in via TransferPolicy::withAllowUnsafeClient(true) permits unpinned non-cURL dispatch
    $optedInPolicy = $strictPrivate->withTransfer(TransferPolicy::default()->withAllowUnsafeClient(true));
    $response = $mockDispatcher->dispatch(new Request('GET', 'https://api.example.com/items'), $optedInPolicy);
    expect($response->getStatusCode())->toBe(200)
        ->and((string) $response->getBody())->toBe('should-not-run');

    // 4. Non-cURL handler is permitted when NetworkPolicy blocks neither link-local nor private networks
    $permissiveNetwork = OutboundSafetyPolicy::default()->withNetwork(
        new NetworkPolicy(blockLinkLocal: false, blockPrivateNetworks: false),
    );
    $permissiveMock = new Client(['handler' => HandlerStack::create(new MockHandler([new Response(200, [], 'permissive')]))]);
    $permissiveDispatcher = new SafeHttpDispatcher($permissiveMock, $guard);
    expect($permissiveDispatcher->dispatch(new Request('GET', 'https://api.example.com/items'), $permissiveNetwork)->getStatusCode())
        ->toBe(200);

    // 5. Non-cURL handler is permitted for IP literals (no DNS rebinding surface / empty resolvedIps)
    $ipLiteralMock = new Client(['handler' => HandlerStack::create(new MockHandler([new Response(200, [], 'ip')]))]);
    $ipLiteralDispatcher = new SafeHttpDispatcher($ipLiteralMock, $guard);
    expect($ipLiteralDispatcher->dispatch(new Request('GET', 'https://93.184.216.34/items'), $strictPrivate)->getStatusCode())
        ->toBe(200);

    // 6. Custom non-Client GuzzleClientInterface cannot prove cURL pinning and is rejected unless opted in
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
            return new Response(200, [], 'custom-guzzle');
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

    $customDispatcher = new SafeHttpDispatcher($customGuzzle, $guard);
    expect(fn () => $customDispatcher->dispatch(new Request('GET', 'https://api.example.com/items'), $strictPrivate))
        ->toThrow(HttpPolicyViolationException::class)
        ->and($customDispatcher->dispatch(new Request('GET', 'https://api.example.com/items'), $optedInPolicy)->getStatusCode())
        ->toBe(200);
});

it('classifies cURL, streaming proxy, TLS fallback, and non-cURL Guzzle handlers accurately in GuzzleHandlerInspector', function (): void {
    $curlDirect = new Client(['handler' => new CurlHandler()]);
    $curlMulti = new Client(['handler' => HandlerStack::create(new CurlMultiHandler())]);
    $syncProxy = new Client(['handler' => HandlerStack::create(Proxy::wrapSync(new CurlMultiHandler(), new CurlHandler()))]);
    $tlsProxy = new Client(['handler' => HandlerStack::create(Proxy::wrapTlsFallback(new CurlHandler(), new StreamHandler()))]);
    $streamingCurlBoth = new Client(['handler' => HandlerStack::create(Proxy::wrapStreaming(new CurlHandler(), new CurlHandler()))]);
    $streamingProxyDefaultCurl = new Client(['handler' => HandlerStack::create(Proxy::wrapStreaming(new CurlHandler(), new StreamHandler()))]);
    $streamingProxyNoCurl = new Client(['handler' => HandlerStack::create(Proxy::wrapStreaming(new StreamHandler(), new StreamHandler()))]);
    $defaultClient = new Client();

    expect(GuzzleHandlerInspector::canEnforceCurlResolve($curlDirect))->toBeTrue()
        ->and(GuzzleHandlerInspector::needsBufferedPinning($curlDirect))->toBeFalse()
        ->and(GuzzleHandlerInspector::canEnforceCurlResolve($curlMulti))->toBeTrue()
        ->and(GuzzleHandlerInspector::canEnforceCurlResolve($syncProxy))->toBeTrue()
        ->and(GuzzleHandlerInspector::canEnforceCurlResolve($tlsProxy))->toBeTrue()
        ->and(GuzzleHandlerInspector::canEnforceCurlResolve($streamingCurlBoth))->toBeTrue()
        ->and(GuzzleHandlerInspector::needsBufferedPinning($streamingCurlBoth))->toBeFalse()
        ->and(GuzzleHandlerInspector::canEnforceCurlResolve($streamingProxyDefaultCurl))->toBeTrue()
        ->and(GuzzleHandlerInspector::needsBufferedPinning($streamingProxyDefaultCurl))->toBeTrue()
        ->and(GuzzleHandlerInspector::canEnforceCurlResolve($streamingProxyNoCurl))->toBeFalse()
        ->and(GuzzleHandlerInspector::needsBufferedPinning($streamingProxyNoCurl))->toBeFalse()
        ->and(GuzzleHandlerInspector::canEnforceCurlResolve($defaultClient))->toBeTrue();
});
