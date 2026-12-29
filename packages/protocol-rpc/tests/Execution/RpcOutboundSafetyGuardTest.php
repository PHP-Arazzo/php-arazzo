<?php

declare(strict_types=1);

namespace Alama\Arazzo\Tests\Protocol\Rpc\Execution;

use Alama\Arazzo\Contracts\Composition\ObservabilityContext;
use Alama\Arazzo\Contracts\Composition\ProtocolBindings;
use Alama\Arazzo\Contracts\Composition\ProtocolContext;
use Alama\Arazzo\Contracts\Composition\ProtocolPolicies;
use Alama\Arazzo\Contracts\Composition\SourceContext;
use Alama\Arazzo\Contracts\Composition\TransportContext;
use Alama\Arazzo\Contracts\Interfaces\SourceFetcherInterface;
use Alama\Arazzo\Contracts\Interfaces\SourceResolverInterface;
use Alama\Arazzo\Contracts\Spec\SourceDescription;
use Alama\Arazzo\Contracts\Spec\SourceDocument;
use Alama\Arazzo\Expression\Expression;
use Alama\Arazzo\Protocol\Rpc\Exceptions\InvalidRpcPolicyException;
use Alama\Arazzo\Protocol\Rpc\Exceptions\RpcPolicyViolationException;
use Alama\Arazzo\Protocol\Rpc\Execution\RpcHostResolver;
use Alama\Arazzo\Protocol\Rpc\Execution\RpcOperationExecutor;
use Alama\Arazzo\Protocol\Rpc\Execution\RpcOutboundSafetyGuard;
use Alama\Arazzo\Protocol\Rpc\Plugins\Protocol\RpcProtocolExtension;
use Alama\Arazzo\Protocol\Rpc\Policy\RpcNetworkPolicy;
use Alama\Arazzo\Protocol\Rpc\Policy\RpcOutboundSafetyPolicy;
use GuzzleHttp\Psr7\HttpFactory;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\Uri;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use RuntimeException;

function fakeRpcHostResolver(array|false $dnsRecords, array|false $osHosts): RpcHostResolver
{
    return new class($dnsRecords, $osHosts) extends RpcHostResolver
    {
        /**
         * @param  list<array<string, mixed>>|false  $dnsRecords
         * @param  list<string>|false  $osHosts
         */
        public function __construct(
            private readonly array|false $dnsRecords,
            private readonly array|false $osHosts,
        ) {}

        protected function queryDnsRecords(string $host): array|false
        {
            return $this->dnsRecords;
        }

        protected function queryOsHosts(string $host): array|false
        {
            return $this->osHosts;
        }
    };
}

it('rejects empty allowedSchemes on RpcOutboundSafetyPolicy', function (): void {
    expect(fn () => new RpcNetworkPolicy(allowedSchemes: []))
        ->toThrow(InvalidRpcPolicyException::class);

    expect(fn () => RpcOutboundSafetyPolicy::default()->withAllowedSchemes(['  ']))
        ->toThrow(InvalidRpcPolicyException::class);
});

it('supports immutable policy withers and scheme filtering', function (): void {
    $httpsOnly = RpcOutboundSafetyPolicy::default()->withAllowedSchemes(['HTTPS']);
    $guard = new RpcOutboundSafetyGuard($httpsOnly, fakeRpcHostResolver([['ip' => '93.184.216.34']], false));

    expect($guard->assertTargetAllowed(new Uri('https://rpc.example.com/Svc/Call')))
        ->toBe(['93.184.216.34']);

    expect(fn () => $guard->assertTargetAllowed(new Uri('http://rpc.example.com/Svc/Call')))
        ->toThrow(RpcPolicyViolationException::class, 'scheme');

    $allowLinkLocal = RpcOutboundSafetyPolicy::default()
        ->withBlockLinkLocal(false)
        ->withBlockPrivateNetworks(false);

    expect($allowLinkLocal->allowsIp('169.254.169.254'))->toBeTrue()
        ->and($allowLinkLocal->allowsIp('127.0.0.1'))->toBeTrue()
        ->and($allowLinkLocal->allowsIp('not-an-ip'))->toBeFalse();
});

it('rejects non-canonical IPv4 literals even when private networks and link-local are allowed', function (): void {
    $permissive = RpcOutboundSafetyPolicy::default()
        ->withBlockLinkLocal(false)
        ->withBlockPrivateNetworks(false);
    $guard = new RpcOutboundSafetyGuard($permissive);

    foreach ([
        'http://2852039166/rpc',
        'http://127.1/rpc',
        'http://0177.0.0.1/rpc',
        'http://010.0.0.1/rpc',
        'http://0177.0.0.01/rpc',
        'http://0x7f000001/rpc',
    ] as $url) {
        expect(fn () => $guard->assertTargetAllowed(new Uri($url)))
            ->toThrow(RpcPolicyViolationException::class);
    }

    expect($permissive->allowsIp('0177.0.0.1'))->toBeFalse()
        ->and($permissive->allowsIp('010.0.0.1'))->toBeFalse();
});

it('rejects disallowed schemes, empty host, and relative paths', function (): void {
    $guard = new RpcOutboundSafetyGuard();

    foreach (['file:///etc/passwd', 'ftp://rpc.example/call', '/relative/path', ''] as $badSchemeUrl) {
        try {
            $guard->assertTargetAllowed(new Uri($badSchemeUrl));
            test()->fail("Expected scheme refusal for '{$badSchemeUrl}'");
        } catch (RpcPolicyViolationException $e) {
            expect($e->getErrorCode())->toBe(RpcPolicyViolationException::CODE_SCHEME_REFUSED);
        }
    }

    try {
        $guard->assertTargetAllowed((new Uri('/Svc/Call'))->withScheme('http'));
        test()->fail('Expected denied host for empty host');
    } catch (RpcPolicyViolationException $e) {
        expect($e->getErrorCode())->toBe(RpcPolicyViolationException::CODE_DENIED_HOST);
    }
});

it('blocks IPv6 OS hosts file entries pointing to private or link-local ranges', function (): void {
    $hostsFile = tempnam(sys_get_temp_dir(), 'arazzo-rpc-hosts-');
    expect($hostsFile)->toBeString();

    file_put_contents($hostsFile, implode("\n", [
        '# Synthetic OS hosts file for RPC IPv6 resolution testing',
        '::1 ipv6-loopback.invalid',
        "fe80::1%eth0\tipv6-linklocal.invalid alias-ll.invalid # inline comment",
        'FC00::42 ipv6-ula.invalid',
        '2606:2800:220:1:248:1893:25c8:1946 ipv6-public.invalid',
        'not-an-ip malformed.invalid',
        '127.0.0.1',
    ]));

    try {
        $resolver = new class($hostsFile) extends RpcHostResolver
        {
            public function __construct(private readonly string $path) {}

            protected function queryDnsRecords(string $host): array|false
            {
                return false;
            }

            protected function queryIpv4OsHosts(string $host): array|false
            {
                return false;
            }

            protected function hostsFilePath(): string
            {
                return $this->path;
            }
        };

        expect($resolver->resolveIps('ipv6-loopback.invalid'))->toBe(['::1'])
            ->and($resolver->resolveIps('IPV6-LINKLOCAL.INVALID.'))->toBe(['fe80::1'])
            ->and($resolver->resolveIps('alias-ll.invalid'))->toBe(['fe80::1'])
            ->and($resolver->resolveIps('ipv6-ula.invalid'))->toBe(['fc00::42'])
            ->and($resolver->resolveIps('ipv6-public.invalid'))->toBe(['2606:2800:220:1:248:1893:25c8:1946'])
            ->and($resolver->resolveIps('malformed.invalid'))->toBe([]);

        $guard = new RpcOutboundSafetyGuard(hostResolver: $resolver);

        foreach ([
            'http://ipv6-loopback.invalid/Svc/Call',
            'http://ipv6-linklocal.invalid/Svc/Call',
            'http://alias-ll.invalid/Svc/Call',
            'http://ipv6-ula.invalid/Svc/Call',
        ] as $url) {
            expect(fn () => $guard->assertTargetAllowed(new Uri($url)))
                ->toThrow(RpcPolicyViolationException::class);
        }

        expect($guard->assertTargetAllowed(new Uri('https://ipv6-public.invalid/Svc/Call')))
            ->toBe(['2606:2800:220:1:248:1893:25c8:1946']);
    } finally {
        @unlink($hostsFile);
    }
});

it('supports fail-open default and opt-in fail-closed rejection for unresolvable hosts', function (): void {
    $resolver = fakeRpcHostResolver(false, false);

    $defaultGuard = new RpcOutboundSafetyGuard(RpcOutboundSafetyPolicy::default(), $resolver);
    expect($defaultGuard->assertTargetAllowed(new Uri('https://missing.invalid/Svc/Call')))->toBe([]);

    $strictPolicy = RpcOutboundSafetyPolicy::default()->withBlockUnresolvable(true);
    $strictGuard = new RpcOutboundSafetyGuard($strictPolicy, $resolver);

    expect(fn () => $strictGuard->assertTargetAllowed(new Uri('https://missing.invalid/Svc/Call')))
        ->toThrow(RpcPolicyViolationException::class, 'could not be resolved');

    // Public IP literal remains allowed under strict fail-closed resolution.
    expect($strictGuard->assertTargetAllowed(new Uri('https://93.184.216.34/Svc/Call')))->toBe([]);
});

it('merges and deduplicates DNS A/AAAA records with OS resolver IPs in RpcHostResolver', function (): void {
    $resolver = fakeRpcHostResolver(
        dnsRecords: [
            ['ip' => '93.184.216.34'],
            ['ipv6' => '2606:2800:220:1:248:1893:25c8:1946'],
        ],
        osHosts: ['93.184.216.34', '93.184.216.35'],
    );

    expect($resolver->resolveIps('rpc.example.com'))->toBe([
        '93.184.216.34',
        '2606:2800:220:1:248:1893:25c8:1946',
        '93.184.216.35',
    ])
        ->and($resolver->resolveIps(''))->toBe([])
        ->and($resolver->resolveIps('93.184.216.34'))->toBe([]);
});

it('resolves localhost via default RpcHostResolver and allows it only when opted in', function (): void {
    $resolver = new RpcHostResolver();
    $ips = $resolver->resolveIps('localhost');

    expect($ips)->toContain('127.0.0.1');

    $defaultGuard = new RpcOutboundSafetyGuard(hostResolver: $resolver);
    expect(fn () => $defaultGuard->assertTargetAllowed(new Uri('http://localhost:9090/Svc/Call')))
        ->toThrow(RpcPolicyViolationException::class);

    $localGuard = new RpcOutboundSafetyGuard(
        RpcOutboundSafetyPolicy::default()->withBlockPrivateNetworks(false),
        $resolver,
    );
    expect($localGuard->assertTargetAllowed(new Uri('http://localhost:9090/Svc/Call')))
        ->toContain('127.0.0.1');
});

it('wires RpcOutboundSafetyPolicy through RpcProtocolExtension and ProtocolContext::policy()', function (): void {
    $factory = new HttpFactory();
    $client = new class() implements ClientInterface
    {
        public function sendRequest(RequestInterface $request): ResponseInterface
        {
            return new Response(200);
        }
    };
    $fetcher = new class() implements SourceFetcherInterface, SourceResolverInterface
    {
        public function fetch(string $urlOrPath, string $basePath = ''): string
        {
            return '';
        }

        public function resolve(SourceDescription $source, string $basePath = ''): SourceDocument
        {
            throw new RuntimeException('unused');
        }
    };

    $context = new ProtocolContext(
        expression: Expression::make(),
        sources: new SourceContext(resolver: $fetcher, fetcher: $fetcher),
        transport: TransportContext::fromPsrClient($client, $factory),
        observability: ObservabilityContext::make(),
        policies: new ProtocolPolicies([
            RpcOutboundSafetyPolicy::class => RpcOutboundSafetyPolicy::default()->withBlockPrivateNetworks(false),
        ]),
    );

    $extension = (new RpcProtocolExtension())->withSafetyPolicy(RpcOutboundSafetyPolicy::default());
    $bindings = $extension->register($context, new ProtocolBindings());

    expect($bindings->executors[0])->toBeInstanceOf(RpcOperationExecutor::class);
});
