<?php

declare(strict_types=1);

namespace Alama\Arazzo\Tests\Sources\Resolver\Fetchers;

use Alama\Arazzo\Sources\Exceptions\HttpFetchSafetyException;
use Alama\Arazzo\Sources\Exceptions\SourceFetchException;
use Alama\Arazzo\Sources\Policy\FetchPolicy;
use Alama\Arazzo\Sources\Resolver\Fetchers\DefaultFetchers;
use Alama\Arazzo\Sources\Resolver\Fetchers\HttpFetcher;
use Alama\Arazzo\Sources\Resolver\Fetchers\SourceGuzzleHandlerInspector;
use Alama\Arazzo\Sources\Resolver\Fetchers\SourceHostResolver;
use Alama\Arazzo\Sources\Resolver\Fetchers\SourceIpNetworkMatcher;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\CurlHandler;
use GuzzleHttp\Handler\CurlMultiHandler;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\Handler\Proxy;
use GuzzleHttp\Handler\StreamHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\HttpFactory;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Mockery;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamInterface;

/**
 * @param  array<string, list<string>>  $map
 */
function fakeHostResolver(array $map): SourceHostResolver
{
    return new class($map) extends SourceHostResolver
    {
        /** @param array<string, list<string>> $map */
        public function __construct(private readonly array $map) {}

        public function resolveIps(string $host): array
        {
            return $this->map[strtolower($host)] ?? [];
        }
    };
}

function makeUnboundedChunkStream(int $totalBytes, int &$bytesReadCounter, bool &$closedFlag): StreamInterface
{
    return new class($totalBytes, $bytesReadCounter, $closedFlag) implements StreamInterface
    {
        private int $offset = 0;

        public function __construct(
            private readonly int $totalBytes,
            public int &$bytesRead,
            public bool &$closed,
        ) {}

        public function __toString(): string
        {
            throw new \RuntimeException('HttpFetcher must stream via read(), never buffer via __toString().');
        }

        public function close(): void
        {
            $this->closed = true;
        }

        public function detach()
        {
            return null;
        }

        public function getSize(): ?int
        {
            return null;
        }

        public function tell(): int
        {
            return $this->offset;
        }

        public function eof(): bool
        {
            return $this->closed || $this->offset >= $this->totalBytes;
        }

        public function isSeekable(): bool
        {
            return false;
        }

        public function seek(int $offset, int $whence = SEEK_SET): void {}

        public function rewind(): void {}

        public function isWritable(): bool
        {
            return false;
        }

        public function write(string $string): int
        {
            return 0;
        }

        public function isReadable(): bool
        {
            return !$this->closed;
        }

        public function read(int $length): string
        {
            if ($this->eof() || $length <= 0) {
                return '';
            }

            $chunkSize = min($length, $this->totalBytes - $this->offset);
            $this->offset += $chunkSize;
            $this->bytesRead += $chunkSize;

            return str_repeat('x', $chunkSize);
        }

        public function getContents(): string
        {
            throw new \RuntimeException('HttpFetcher must stream via read(), never buffer via getContents().');
        }

        public function getMetadata(?string $key = null)
        {
            return $key === null ? [] : null;
        }
    };
}

test('it_blocks_ssrf_redirects_and_oversized_streaming_bodies', function (): void {
    // 1. Direct cloud metadata target is blocked before any outbound request
    $requestsMade = 0;
    $spyClient = new class($requestsMade) implements ClientInterface
    {
        public function __construct(public int &$calls) {}

        public function sendRequest(RequestInterface $request): ResponseInterface
        {
            $this->calls++;

            return new Response(200, [], 'should never run');
        }
    };

    $fetcher = (new HttpFetcher($spyClient, new HttpFactory()))
        ->withHostResolver(fakeHostResolver(['public.example.com' => ['93.184.216.34']]));

    expect(fn () => $fetcher->fetch('http://169.254.169.254/latest/meta-data/', ''))
        ->toThrow(SourceFetchException::class);
    expect($requestsMade)->toBe(0);

    // 2. Redirect from public host to loopback 127.0.0.1 is blocked before hop 2 executes
    $mock = new MockHandler([
        new Response(302, ['Location' => 'http://127.0.0.1/admin']),
        new Response(200, [], 'secret'),
    ]);
    $history = [];
    $stack = HandlerStack::create($mock);
    $stack->push(Middleware::history($history));
    $redirectFetcher = (new HttpFetcher(new Client(['handler' => $stack]), new HttpFactory()))
        ->withHostResolver(fakeHostResolver(['public.example.com' => ['93.184.216.34']]));

    expect(fn () => $redirectFetcher->fetch('https://public.example.com/start.yaml', ''))
        ->toThrow(SourceFetchException::class);
    expect($history)->toHaveCount(1);

    // 3. Oversized streaming response stops immediately without buffering the full payload
    $bytesRead = 0;
    $closed = false;
    $hugeStream = makeUnboundedChunkStream(10_000_000, $bytesRead, $closed);
    $streamClient = new class($hugeStream) implements ClientInterface
    {
        public function __construct(private readonly StreamInterface $stream) {}

        public function sendRequest(RequestInterface $request): ResponseInterface
        {
            return new Response(200, [], $this->stream);
        }
    };

    $boundedFetcher = (new HttpFetcher(
        $streamClient,
        new HttpFactory(),
        FetchPolicy::default()->withMaxBytes(1024),
    ))->withHostResolver(fakeHostResolver(['public.example.com' => ['93.184.216.34']]));

    expect(fn () => $boundedFetcher->fetch('https://public.example.com/huge.yaml', ''))
        ->toThrow(SourceFetchException::class, 'exceeded maximum size of 1024 bytes');
    expect($bytesRead)->toBeLessThanOrEqual(2048)
        ->and($closed)->toBeTrue();
});

it('blocks loopback, link-local, metadata, RFC1918, CGNAT, ULA, non-canonical IPv4, IPv6 zone-IDs, and mapped IPv6 by default', function (string $blockedUrl): void {
    $calls = 0;
    $client = new class($calls) implements ClientInterface
    {
        public function __construct(public int &$calls) {}

        public function sendRequest(RequestInterface $request): ResponseInterface
        {
            $this->calls++;

            return new Response(200, [], 'unexpected');
        }
    };

    $fetcher = (new HttpFetcher($client, new HttpFactory()))
        ->withHostResolver(fakeHostResolver([]));

    expect(fn () => $fetcher->fetch($blockedUrl, ''))
        ->toThrow(SourceFetchException::class);
    expect($calls)->toBe(0);
})->with([
    'ipv4 loopback' => ['http://127.0.0.1/spec.yaml'],
    'ipv4 loopback range' => ['http://127.255.255.254/spec.yaml'],
    'ipv6 loopback' => ['http://[::1]/spec.yaml'],
    'localhost' => ['http://localhost/spec.yaml'],
    'localhost trailing dot' => ['http://localhost./spec.yaml'],
    'subdomain localhost' => ['http://api.localhost/spec.yaml'],
    'cloud metadata' => ['http://169.254.169.254/latest/meta-data/'],
    'ipv4 link-local' => ['http://169.254.0.1/spec.yaml'],
    'ipv4 unspecified' => ['http://0.0.0.0/spec.yaml'],
    'ipv6 link-local' => ['http://[fe80::1]/spec.yaml'],
    'ipv6 unspecified' => ['http://[::]/spec.yaml'],
    'rfc1918 10/8' => ['http://10.0.0.1/spec.yaml'],
    'rfc1918 172.16/12' => ['http://172.16.0.1/spec.yaml'],
    'rfc1918 192.168/16' => ['http://192.168.1.1/spec.yaml'],
    'cgnat 100.64/10' => ['http://100.64.0.1/spec.yaml'],
    'ipv6 ula fc00' => ['http://[fc00::1]/spec.yaml'],
    'ipv6 ula fd00' => ['http://[fd12:3456::1]/spec.yaml'],
    'octal ipv4 loopback' => ['http://0177.0.0.1/spec.yaml'],
    'octal ipv4 metadata' => ['http://0251.0376.0251.0376/spec.yaml'],
    'decimal integer ipv4' => ['http://2130706433/spec.yaml'],
    'hex integer ipv4' => ['http://0x7f000001/spec.yaml'],
    'hex dotted ipv4' => ['http://0x7f.0.0.1/spec.yaml'],
    'short ipv4' => ['http://127.1/spec.yaml'],
    'leading zero ipv4' => ['http://127.00.0.1/spec.yaml'],
    'ipv6 zone id percent25' => ['http://[fe80::1%25eth0]/spec.yaml'],
    'ipv6 zone id literal' => ['http://[fe80::1%eth0]/spec.yaml'],
    'ipv6 loopback zone id' => ['http://[::1%25lo0]/spec.yaml'],
    'ipv4-mapped ipv6 loopback' => ['http://[::ffff:127.0.0.1]/spec.yaml'],
    'ipv4-mapped ipv6 hex loopback' => ['http://[::ffff:7f00:1]/spec.yaml'],
    'ipv4-mapped ipv6 metadata' => ['http://[::ffff:169.254.169.254]/spec.yaml'],
    'ipv4-mapped ipv6 hex metadata' => ['http://[::ffff:a9fe:a9fe]/spec.yaml'],
    'nat64 embedded loopback' => ['http://[64:ff9b::127.0.0.1]/spec.yaml'],
    '6to4 embedded loopback' => ['http://[2002:7f00:0001::1]/spec.yaml'],
    'deprecated ipv4-compatible loopback' => ['http://[::127.0.0.1]/spec.yaml'],
]);

it('blocks hostnames that resolve via DNS or hosts file to private or metadata IPs', function (): void {
    $calls = 0;
    $client = new class($calls) implements ClientInterface
    {
        public function __construct(public int &$calls) {}

        public function sendRequest(RequestInterface $request): ResponseInterface
        {
            $this->calls++;

            return new Response(200, [], 'ok');
        }
    };

    $resolver = fakeHostResolver([
        'rebind.example.com' => ['93.184.216.34', '127.0.0.1'],
        'meta.example.com' => ['169.254.169.254'],
        'mapped.example.com' => ['::ffff:10.0.0.5'],
        'public.example.com' => ['93.184.216.34'],
    ]);

    $fetcher = (new HttpFetcher($client, new HttpFactory()))->withHostResolver($resolver);

    expect(fn () => $fetcher->fetch('https://rebind.example.com/spec.yaml', ''))
        ->toThrow(HttpFetchSafetyException::class, '127.0.0.1')
        ->and(fn () => $fetcher->fetch('https://meta.example.com/spec.yaml', ''))
        ->toThrow(HttpFetchSafetyException::class, '169.254.169.254')
        ->and(fn () => $fetcher->fetch('https://mapped.example.com/spec.yaml', ''))
        ->toThrow(HttpFetchSafetyException::class, '::ffff:10.0.0.5')
        ->and($calls)->toBe(0);

    expect($fetcher->fetch('https://public.example.com/spec.yaml', ''))->toBe('ok')
        ->and($calls)->toBe(1);
});

it('resolves DNS records, IPv4 OS hosts, and /etc/hosts entries including IPv6 zone IDs and comments', function (): void {
    $resolver = new class() extends SourceHostResolver
    {
        protected function queryDnsRecords(string $host): array|false
        {
            return [
                ['ip' => '93.184.216.34'],
                ['ipv6' => '2606:2800:220:1:248:1893:25c8:1946'],
            ];
        }

        protected function queryIpv4OsHosts(string $host): array|false
        {
            return ['93.184.216.34', '10.0.0.2'];
        }

        protected function readHostsFile(): ?string
        {
            return implode("\n", [
                '# comment line',
                '127.0.0.1 localhost internal.example.test # inline comment',
                'fe80::1%eth0 internal.example.test',
                'invalid-ip internal.example.test',
                'single-token-line',
            ]);
        }
    };

    expect($resolver->resolveIps('internal.example.test'))->toBe([
        '93.184.216.34',
        '2606:2800:220:1:248:1893:25c8:1946',
        '10.0.0.2',
        '127.0.0.1',
        'fe80::1',
    ])
        ->and($resolver->resolveIps('127.0.0.1'))->toBe([])
        ->and($resolver->resolveIps(''))->toBe([]);
});

it('respects FetchPolicy blockPrivateNetworks, allowedHosts, and deniedHosts options', function (): void {
    $client = new class() implements ClientInterface
    {
        public function sendRequest(RequestInterface $request): ResponseInterface
        {
            return new Response(200, [], 'ok');
        }
    };
    $resolver = fakeHostResolver([
        'allowed.example.com' => ['93.184.216.34'],
        'sub.trusted.example' => ['93.184.216.35'],
        'trusted.example' => ['93.184.216.36'],
        'denied.trusted.example' => ['93.184.216.37'],
        'cidr-denied.example.com' => ['198.51.100.42'],
        'local.dev' => ['10.0.0.9'],
    ]);

    // 1. blockPrivateNetworks=false allows loopback/RFC1918 while still blocking metadata & octal IPv4
    $devPolicy = FetchPolicy::default()->withBlockPrivateNetworks(false);
    $devFetcher = (new HttpFetcher($client, new HttpFactory(), $devPolicy))->withHostResolver($resolver);

    expect($devFetcher->fetch('http://127.0.0.1:8080/spec.yaml', ''))->toBe('ok')
        ->and($devFetcher->fetch('http://localhost:8080/spec.yaml', ''))->toBe('ok')
        ->and($devFetcher->fetch('http://local.dev/spec.yaml', ''))->toBe('ok')
        ->and(fn () => $devFetcher->fetch('http://169.254.169.254/latest/meta-data/', ''))
        ->toThrow(SourceFetchException::class)
        ->and(fn () => $devFetcher->fetch('http://0177.0.0.1/spec.yaml', ''))
        ->toThrow(SourceFetchException::class);

    // 2. allowedHosts + deniedHosts (exact, wildcard, CIDR; denied overrides allowed)
    $filteredPolicy = FetchPolicy::default()
        ->withAllowedHosts(['allowed.example.com', '*.trusted.example', 'cidr-denied.example.com'])
        ->withDeniedHosts(['denied.trusted.example', '198.51.100.0/24']);
    $filteredFetcher = (new HttpFetcher($client, new HttpFactory(), $filteredPolicy))->withHostResolver($resolver);

    expect($filteredFetcher->fetch('https://allowed.example.com/spec.yaml', ''))->toBe('ok')
        ->and($filteredFetcher->fetch('https://sub.trusted.example/spec.yaml', ''))->toBe('ok')
        ->and(fn () => $filteredFetcher->fetch('https://trusted.example/spec.yaml', ''))
        ->toThrow(SourceFetchException::class)
        ->and(fn () => $filteredFetcher->fetch('https://denied.trusted.example/spec.yaml', ''))
        ->toThrow(SourceFetchException::class)
        ->and(fn () => $filteredFetcher->fetch('https://cidr-denied.example.com/spec.yaml', ''))
        ->toThrow(SourceFetchException::class);
});

it('follows valid redirects up to maxRedirects, strips cross-origin credentials, and rejects loops, disallowed schemes, or missing Location', function (): void {
    $resolver = fakeHostResolver([
        'origin.example.com' => ['93.184.216.34'],
        'cdn.example.com' => ['93.184.216.35'],
    ]);

    // 1. Valid 2-hop redirect (relative + cross-origin) strips Authorization on cross-origin hop
    $mock = new MockHandler([
        new Response(301, ['Location' => '/v2/spec.yaml']),
        new Response(307, ['Location' => 'https://cdn.example.com/final.yaml']),
        new Response(200, [], 'openapi: 3.1.0'),
    ]);
    $history = [];
    $stack = HandlerStack::create($mock);
    $stack->push(Middleware::history($history));

    $authFactory = new class() implements RequestFactoryInterface
    {
        public function createRequest(string $method, $uri): RequestInterface
        {
            return new Request($method, $uri, ['Authorization' => 'Bearer secret-token']);
        }
    };

    $fetcher = (new HttpFetcher(
        new Client(['handler' => $stack]),
        $authFactory,
        FetchPolicy::default()->withMaxRedirects(2),
    ))->withHostResolver($resolver);

    expect($fetcher->fetch('https://origin.example.com/v1/spec.yaml', ''))->toBe('openapi: 3.1.0')
        ->and($history)->toHaveCount(3)
        ->and((string) $history[1]['request']->getUri())->toBe('https://origin.example.com/v2/spec.yaml')
        ->and($history[1]['request']->getHeaderLine('Authorization'))->toBe('Bearer secret-token')
        ->and((string) $history[2]['request']->getUri())->toBe('https://cdn.example.com/final.yaml')
        ->and($history[2]['request']->getHeaderLine('Authorization'))->toBe('');

    // 2. Exceeding maxRedirects throws SourceFetchException
    $tooMany = new MockHandler([
        new Response(302, ['Location' => 'https://origin.example.com/h1']),
        new Response(302, ['Location' => 'https://origin.example.com/h2']),
        new Response(200, [], 'never'),
    ]);
    $limitFetcher = (new HttpFetcher(
        new Client(['handler' => HandlerStack::create($tooMany)]),
        new HttpFactory(),
        FetchPolicy::default()->withMaxRedirects(1),
    ))->withHostResolver($resolver);

    expect(fn () => $limitFetcher->fetch('https://origin.example.com/h0', ''))
        ->toThrow(SourceFetchException::class, 'redirect limit');

    // 3. Redirect loop detected immediately
    $loopMock = new MockHandler([
        new Response(302, ['Location' => 'https://cdn.example.com/b']),
        new Response(302, ['Location' => 'https://origin.example.com/a']),
    ]);
    $loopFetcher = (new HttpFetcher(
        new Client(['handler' => HandlerStack::create($loopMock)]),
        new HttpFactory(),
    ))->withHostResolver($resolver);

    expect(fn () => $loopFetcher->fetch('https://origin.example.com/a', ''))
        ->toThrow(SourceFetchException::class, 'Redirect loop');

    // 4. Redirect to file:// scheme is blocked even though FetchPolicy allows file:// for LocalFetcher
    $fileRedirect = new MockHandler([
        new Response(302, ['Location' => 'file:///etc/passwd']),
    ]);
    $fileRedirectFetcher = (new HttpFetcher(
        new Client(['handler' => HandlerStack::create($fileRedirect)]),
        new HttpFactory(),
    ))->withHostResolver($resolver);

    expect(fn () => $fileRedirectFetcher->fetch('https://origin.example.com/spec.yaml', ''))
        ->toThrow(SourceFetchException::class, "Scheme 'file' is disallowed");

    // 5. Redirect from https to http blocked when allowedSchemes is ['https']
    $downgradeMock = new MockHandler([
        new Response(302, ['Location' => 'http://cdn.example.com/spec.yaml']),
    ]);
    $httpsOnlyFetcher = (new HttpFetcher(
        new Client(['handler' => HandlerStack::create($downgradeMock)]),
        new HttpFactory(),
        FetchPolicy::default()->withAllowedSchemes(['https']),
    ))->withHostResolver($resolver);

    expect(fn () => $httpsOnlyFetcher->fetch('https://origin.example.com/spec.yaml', ''))
        ->toThrow(SourceFetchException::class, "Scheme 'http' is disallowed");

    // 6. Redirect with missing Location header throws SourceFetchException
    $missingLocMock = new MockHandler([
        new Response(302),
    ]);
    $missingLocFetcher = (new HttpFetcher(
        new Client(['handler' => HandlerStack::create($missingLocMock)]),
        new HttpFactory(),
    ))->withHostResolver($resolver);

    expect(fn () => $missingLocFetcher->fetch('https://origin.example.com/spec.yaml', ''))
        ->toThrow(SourceFetchException::class, 'Location');
});

it('rejects oversized Content-Length before reading stream and wraps Guzzle timeout/connect errors', function (): void {
    $bytesRead = 0;
    $closed = false;
    $stream = makeUnboundedChunkStream(10_000, $bytesRead, $closed);

    $client = new class($stream) implements ClientInterface
    {
        public function __construct(private readonly StreamInterface $stream) {}

        public function sendRequest(RequestInterface $request): ResponseInterface
        {
            return new Response(200, ['Content-Length' => '999999'], $this->stream);
        }
    };

    $fetcher = (new HttpFetcher(
        $client,
        new HttpFactory(),
        FetchPolicy::default()->withMaxBytes(512),
    ))->withHostResolver(fakeHostResolver(['public.example.com' => ['93.184.216.34']]));

    expect(fn () => $fetcher->fetch('https://public.example.com/spec.yaml', ''))
        ->toThrow(SourceFetchException::class, 'exceeded maximum size of 512 bytes');
    expect($bytesRead)->toBe(0)
        ->and($closed)->toBeTrue();

    // Guzzle ConnectException (e.g. connect/total timeout) wraps into SourceFetchException
    $timeoutMock = new MockHandler([
        new ConnectException('cURL error 28: Operation timed out', new Request('GET', 'https://public.example.com/slow.yaml')),
    ]);
    $timeoutFetcher = (new HttpFetcher(
        new Client(['handler' => HandlerStack::create($timeoutMock)]),
        new HttpFactory(),
        FetchPolicy::default()->withConnectTimeout(0.5)->withTimeout(1.0),
    ))->withHostResolver(fakeHostResolver(['public.example.com' => ['93.184.216.34']]));

    expect(fn () => $timeoutFetcher->fetch('https://public.example.com/slow.yaml', ''))
        ->toThrow(SourceFetchException::class, 'HTTP connection failed');
});

it('pins resolved IPs via CURLOPT_RESOLVE on cURL-capable Guzzle clients, forwards timeouts, and sets allow_redirects false', function (): void {
    $capturedOptions = [];
    $guzzle = Mockery::mock(Client::class);
    $guzzle->shouldReceive('request')->twice()->withArgs(function (string $method, string $uri, array $options) use (&$capturedOptions): bool {
        $capturedOptions[] = $options;

        return $method === 'GET' && str_starts_with($uri, 'https://');
    })->andReturn(
        new Response(302, ['Location' => 'https://cdn.example.com:8443/spec.yaml']),
        new Response(200, [], 'spec-ok'),
    );

    $resolver = fakeHostResolver([
        'origin.example.com' => ['93.184.216.34'],
        'cdn.example.com' => ['93.184.216.35', '2606:2800:220:1:248:1893:25c8:1946'],
    ]);

    $policy = FetchPolicy::default()
        ->withConnectTimeout(1.25)
        ->withTimeout(4.5)
        ->withMaxBytes(256);

    $fetcher = (new HttpFetcher($guzzle, new HttpFactory(), $policy))->withHostResolver($resolver);

    expect($fetcher->fetch('https://origin.example.com/spec.yaml', ''))->toBe('spec-ok');

    expect($capturedOptions[0]['allow_redirects'])->toBeFalse()
        ->and($capturedOptions[0]['http_errors'])->toBeFalse()
        ->and($capturedOptions[0]['connect_timeout'])->toBe(1.25)
        ->and($capturedOptions[0]['timeout'])->toBe(4.5)
        ->and($capturedOptions[0]['curl'][CURLOPT_RESOLVE] ?? null)->toBe(['origin.example.com:443:93.184.216.34'])
        ->and($capturedOptions[1]['curl'][CURLOPT_RESOLVE] ?? null)->toBe(['cdn.example.com:8443:93.184.216.35,[2606:2800:220:1:248:1893:25c8:1946]']);

    // Progress callback aborts transfer if download exceeds maxBytes
    $progress = $capturedOptions[0]['progress'];
    expect($progress)->toBeCallable();
    expect(fn () => $progress(0, 257, 0, 0))->toThrow(SourceFetchException::class, 'exceeded maximum size of 256 bytes');

    // DefaultFetchers::httpClient disables auto-redirects
    $defaultConfig = DefaultFetchers::httpClient()->getConfig();
    expect($defaultConfig['allow_redirects'])->toBeFalse();
});

it('classifies Guzzle handlers accurately in SourceGuzzleHandlerInspector and matches CIDR/wildcard patterns in SourceIpNetworkMatcher', function (): void {
    $curlDirect = new Client(['handler' => HandlerStack::create(new CurlHandler())]);
    $curlMulti = new Client(['handler' => HandlerStack::create(new CurlMultiHandler())]);
    $mockClient = new Client(['handler' => HandlerStack::create(new MockHandler())]);
    $streamClient = new Client(['handler' => HandlerStack::create(new StreamHandler())]);
    $streamingProxyDefaultCurl = new Client([
        'handler' => HandlerStack::create(Proxy::wrapStreaming(new CurlHandler(), new StreamHandler())),
    ]);
    $defaultClient = new Client();

    expect(SourceGuzzleHandlerInspector::canEnforceCurlResolve($curlDirect))->toBeTrue()
        ->and(SourceGuzzleHandlerInspector::needsBufferedPinning($curlDirect))->toBeFalse()
        ->and(SourceGuzzleHandlerInspector::canEnforceCurlResolve($curlMulti))->toBeTrue()
        ->and(SourceGuzzleHandlerInspector::canEnforceCurlResolve($mockClient))->toBeFalse()
        ->and(SourceGuzzleHandlerInspector::canEnforceCurlResolve($streamClient))->toBeFalse()
        ->and(SourceGuzzleHandlerInspector::canEnforceCurlResolve($streamingProxyDefaultCurl))->toBeTrue()
        ->and(SourceGuzzleHandlerInspector::needsBufferedPinning($streamingProxyDefaultCurl))->toBeTrue()
        ->and(SourceGuzzleHandlerInspector::canEnforceCurlResolve($defaultClient))->toBeTrue()
        ->and(SourceIpNetworkMatcher::isIpLiteral('93.184.216.34'))->toBeTrue()
        ->and(SourceIpNetworkMatcher::isIpLiteral('0177.0.0.1'))->toBeFalse()
        ->and(SourceIpNetworkMatcher::isNonCanonicalIpv4('0177.0.0.1'))->toBeTrue()
        ->and(SourceIpNetworkMatcher::isPrivateNetwork('::ffff:127.0.0.1'))->toBeTrue()
        ->and(SourceIpNetworkMatcher::isLinkLocal('fe80::1%eth0'))->toBeTrue()
        ->and(SourceIpNetworkMatcher::matchesAnyPattern('api.example.com', ['*.example.com']))->toBeTrue()
        ->and(SourceIpNetworkMatcher::matchesAnyPattern('example.com', ['*.example.com']))->toBeFalse();
});
