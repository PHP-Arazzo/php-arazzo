<?php

declare(strict_types=1);

namespace Alama\Arazzo\Tests\Protocol\Http\Execution;

use Alama\Arazzo\Protocol\Http\Exceptions\HttpPolicyViolationException;
use Alama\Arazzo\Protocol\Http\Execution\HostResolver;
use Alama\Arazzo\Protocol\Http\Execution\OutboundSafetyGuard;
use Alama\Arazzo\Protocol\Http\Policy\NetworkPolicy;
use GuzzleHttp\Psr7\Uri;

function fakeDnsHostResolver(array|false $dnsRecords, array|false $osHosts): HostResolver
{
    return new class($dnsRecords, $osHosts) extends HostResolver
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

test('it_blocks_localhost_and_non_canonical_ipv4_ssrf_bypasses', function (): void {
    $policy = new NetworkPolicy(
        blockLinkLocal: true,
        blockPrivateNetworks: true,
    );
    $guard = new OutboundSafetyGuard();

    $bypassUrls = [
        'http://localhost/admin',
        'http://LOCALHOST./admin',
        'http://sub.localhost/admin',
        'http://2852039166/latest/meta-data/',
        'http://127.1/admin',
        'http://127.0.1/admin',
        'http://169.254.43518/latest/meta-data/',
        'http://0177.0.0.1/admin',
        'http://0251.0376.0251.0376/latest/meta-data/',
        'http://0x7f000001/admin',
        'http://0x7f.0.0.1/admin',
        'http://[::169.254.169.254]/latest/meta-data/',
        'http://[::127.0.0.1]/admin',
        'http://[64:ff9b::169.254.169.254]/latest/meta-data/',
        'http://[2002:a9fe:a9fe::1]/latest/meta-data/',
    ];

    foreach ($bypassUrls as $url) {
        try {
            $guard->assertTargetAllowed(new Uri($url), $policy);
            test()->fail("Expected HttpPolicyViolationException for SSRF bypass URL '{$url}'");
        } catch (HttpPolicyViolationException $e) {
            expect($e->getErrorCode())->toBe(HttpPolicyViolationException::CODE_DENIED_HOST);
        }
    }
});

it('rejects non-canonical IPv4 literals even when private networks and link-local are allowed', function (): void {
    $permissive = new NetworkPolicy(
        blockLinkLocal: false,
        blockPrivateNetworks: false,
    );
    $guard = new OutboundSafetyGuard();

    foreach (['http://2852039166/', 'http://127.1/', 'http://0177.0.0.1/', 'http://0x7f000001/'] as $url) {
        expect(fn () => $guard->assertTargetAllowed(new Uri($url), $permissive))
            ->toThrow(HttpPolicyViolationException::class);
    }
});

it('resolves localhost via OS resolver and allows it when private networks are not blocked', function (): void {
    $resolver = new HostResolver();
    $ips = $resolver->resolveIps('localhost');

    expect($ips)->not->toBeEmpty()
        ->and($ips)->toContain('127.0.0.1');

    $guard = new OutboundSafetyGuard($resolver);
    $allowPrivate = new NetworkPolicy(blockLinkLocal: true, blockPrivateNetworks: false);

    $resolved = $guard->assertTargetAllowed(new Uri('http://localhost/health'), $allowPrivate);
    expect($resolved)->toContain('127.0.0.1');
});

it('returns an empty list in HostResolver when DNS and OS lookups yield no IPs or host is empty (fail-open: an unresolvable host is not an SSRF vector)', function (): void {
    $resolver = fakeDnsHostResolver(false, false);

    expect($resolver->resolveIps('unresolvable.invalid'))->toBe([]);
    expect($resolver->resolveIps(''))->toBe([]);

    $emptyResolver = fakeDnsHostResolver([], []);
    expect($emptyResolver->resolveIps('empty.invalid'))->toBe([]);
});

it('merges and deduplicates DNS A/AAAA records with OS resolver IPs', function (): void {
    $resolver = fakeDnsHostResolver(
        dnsRecords: [
            ['ip' => '93.184.216.34'],
            ['ipv6' => '2606:2800:220:1:248:1893:25c8:1946'],
        ],
        osHosts: ['93.184.216.34', '93.184.216.35'],
    );

    expect($resolver->resolveIps('example.com'))->toBe([
        '93.184.216.34',
        '2606:2800:220:1:248:1893:25c8:1946',
        '93.184.216.35',
    ]);
});

it('returns an empty list from OutboundSafetyGuard when a custom HostResolver returns an empty array', function (): void {
    $emptyCustomResolver = new class() extends HostResolver
    {
        public function resolveIps(string $host): array
        {
            return [];
        }
    };

    $guard = new OutboundSafetyGuard($emptyCustomResolver);

    expect($guard->assertTargetAllowed(new Uri('https://custom-empty.example/api'), NetworkPolicy::default()))->toBe([]);
});

it('returns an empty list from OutboundSafetyGuard when HostResolver cannot resolve the host', function (): void {
    $guard = new OutboundSafetyGuard(fakeDnsHostResolver(false, false));

    expect($guard->assertTargetAllowed(new Uri('https://missing.invalid/api'), NetworkPolicy::default()))->toBe([]);
});

it('returns validated IPs for hostname targets and empty list for relative URIs and canonical IP literals', function (): void {
    $resolver = fakeDnsHostResolver([['ip' => '93.184.216.34']], false);
    $guard = new OutboundSafetyGuard($resolver);
    $policy = NetworkPolicy::default();

    expect($guard->assertTargetAllowed(new Uri('/relative/path'), $policy))->toBe([])
        ->and($guard->assertTargetAllowed(new Uri('https://93.184.216.34/items'), $policy))->toBe([])
        ->and($guard->assertTargetAllowed(new Uri('https://api.example.com/items'), $policy))->toBe(['93.184.216.34']);
});

test('it_blocks_ipv6_only_os_host_entries_pointing_to_private_or_link_local', function (): void {
    $hostsFile = tempnam(sys_get_temp_dir(), 'arazzo-hosts-');
    expect($hostsFile)->toBeString();

    file_put_contents($hostsFile, implode("\n", [
        '# Synthetic OS hosts file for IPv6 resolution testing',
        '::1 ipv6-loopback.invalid',
        "fe80::1%eth0\tipv6-linklocal.invalid alias-ll.invalid # inline comment",
        'FC00::42 ipv6-ula.invalid',
        '2606:2800:220:1:248:1893:25c8:1946 ipv6-public.invalid',
        'not-an-ip malformed.invalid',
        '127.0.0.1',
    ]));

    try {
        $resolver = new class($hostsFile) extends HostResolver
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

        // C1: HostResolver surfaces IPv6 OS hosts entries (including zone-id stripping and case normalization)
        expect($resolver->resolveIps('ipv6-loopback.invalid'))->toBe(['::1'])
            ->and($resolver->resolveIps('IPV6-LINKLOCAL.INVALID.'))->toBe(['fe80::1'])
            ->and($resolver->resolveIps('alias-ll.invalid'))->toBe(['fe80::1'])
            ->and($resolver->resolveIps('ipv6-ula.invalid'))->toBe(['fc00::42'])
            ->and($resolver->resolveIps('ipv6-public.invalid'))->toBe(['2606:2800:220:1:248:1893:25c8:1946'])
            ->and($resolver->resolveIps('malformed.invalid'))->toBe([]);

        $guard = new OutboundSafetyGuard($resolver);
        $strictPolicy = new NetworkPolicy(blockLinkLocal: true, blockPrivateNetworks: true);

        foreach ([
            'http://ipv6-loopback.invalid/admin',
            'http://ipv6-linklocal.invalid/meta',
            'http://alias-ll.invalid/meta',
            'http://ipv6-ula.invalid/internal',
        ] as $url) {
            try {
                $guard->assertTargetAllowed(new Uri($url), $strictPolicy);
                test()->fail("Expected HttpPolicyViolationException for IPv6 hosts entry '{$url}'");
            } catch (HttpPolicyViolationException $e) {
                expect($e->getErrorCode())->toBe(HttpPolicyViolationException::CODE_DENIED_HOST);
            }
        }

        // Link-local IPv6 hosts entry is also blocked under default policy (blockLinkLocal=true, blockPrivateNetworks=false)
        expect(fn () => $guard->assertTargetAllowed(new Uri('http://ipv6-linklocal.invalid/meta'), NetworkPolicy::default()))
            ->toThrow(HttpPolicyViolationException::class);

        // Public IPv6 hosts entry is permitted and returned for IP pinning
        expect($guard->assertTargetAllowed(new Uri('https://ipv6-public.invalid/items'), $strictPolicy))
            ->toBe(['2606:2800:220:1:248:1893:25c8:1946']);
    } finally {
        @unlink($hostsFile);
    }
});

test('it_rejects_unresolvable_host_when_strict_fail_closed_policy_is_enabled', function (): void {
    $guard = new OutboundSafetyGuard(fakeDnsHostResolver(false, false));
    $strictPolicy = NetworkPolicy::default()->withBlockUnresolvable(true);

    try {
        $guard->assertTargetAllowed(new Uri('https://missing.invalid/api'), $strictPolicy);
        test()->fail('Expected HttpPolicyViolationException for unresolvable host under strict fail-closed policy');
    } catch (HttpPolicyViolationException $e) {
        expect($e->getErrorCode())->toBe(HttpPolicyViolationException::CODE_DENIED_HOST)
            ->and($e->getMessage())->toContain('missing.invalid')
            ->and($e->getMessage())->toContain('could not be resolved');
    }

    // Relative URIs and canonical IP literals remain permitted under fail-closed host resolution
    expect($guard->assertTargetAllowed(new Uri('/relative/path'), $strictPolicy))->toBe([])
        ->and($guard->assertTargetAllowed(new Uri('https://93.184.216.34/items'), $strictPolicy))->toBe([]);

    // Disabling strict fail-closed returns to backward-compatible fail-open behavior
    $failOpenPolicy = $strictPolicy->withBlockUnresolvable(false);
    expect($guard->assertTargetAllowed(new Uri('https://missing.invalid/api'), $failOpenPolicy))->toBe([]);
});

it('handles missing or empty hosts files and deduplicates IPv4/IPv6 OS host entries in HostResolver', function (): void {
    $missingPath = sys_get_temp_dir().DIRECTORY_SEPARATOR.'arazzo-missing-hosts-'.bin2hex(random_bytes(8));
    $missingResolver = new class($missingPath) extends HostResolver
    {
        public function __construct(private readonly string $path) {}

        protected function queryDnsRecords(string $host): array|false
        {
            return false;
        }

        protected function queryIpv4OsHosts(string $host): array|false
        {
            return ['93.184.216.34'];
        }

        protected function hostsFilePath(): string
        {
            return $this->path;
        }
    };

    expect($missingResolver->resolveIps('dual.invalid'))->toBe(['93.184.216.34']);

    $multiResolver = new class() extends HostResolver
    {
        protected function queryDnsRecords(string $host): array|false
        {
            return false;
        }

        protected function queryIpv4OsHosts(string $host): array|false
        {
            return ['127.0.0.1'];
        }

        protected function readHostsFile(): ?string
        {
            return "127.0.0.1 multi.invalid\r\n::1 multi.invalid\r\n::1 multi.invalid\r\n";
        }
    };

    expect($multiResolver->resolveIps('multi.invalid'))->toBe(['127.0.0.1', '::1']);
});

test('it_blocks_ipv6_literals_with_zone_identifiers', function (): void {
    $guard = new OutboundSafetyGuard(fakeDnsHostResolver([['ip' => '93.184.216.34']], false));
    $defaultPolicy = NetworkPolicy::default();
    $privateBlockedPolicy = NetworkPolicy::default()->withBlockPrivateNetworks(true);

    $linkLocalHosts = [
        '[fe80::1%25eth0]',
        '[FE80::1%25ETH0]',
        'fe80::1%eth0',
        'fe80::1%25eth0',
        '[fe80::1%25]',
        '[fe80::1%]',
        '[fe80::1%25eth0%25extra]',
        '[::ffff:169.254.169.254%25eth0]',
    ];

    foreach ($linkLocalHosts as $host) {
        expect($defaultPolicy->allowsHost($host))
            ->toBeFalse("Expected default policy to reject link-local IPv6 zone host '{$host}'")
            ->and($privateBlockedPolicy->allowsHost($host))
            ->toBeFalse("Expected private-blocked policy to reject link-local IPv6 zone host '{$host}'");
    }

    $privateHosts = [
        '[::1%25lo0]',
        '::1%lo0',
        '[fd00::1%25eth0]',
        '[fc00::1%25eth0]',
        '[::ffff:127.0.0.1%25lo0]',
    ];

    foreach ($privateHosts as $host) {
        expect($privateBlockedPolicy->allowsHost($host))
            ->toBeFalse("Expected private-blocked policy to reject private IPv6 zone host '{$host}'");
    }

    $linkLocalUrls = [
        'http://[fe80::1%25eth0]/latest/meta-data/',
        'http://[FE80::1%25ETH0]/latest/meta-data/',
        'http://[fe80::1%eth0]/latest/meta-data/',
        'http://[fe80::1%25]/latest/meta-data/',
        'http://[fe80::1%]/latest/meta-data/',
        'http://[::ffff:169.254.169.254%25eth0]/latest/meta-data/',
    ];

    foreach ($linkLocalUrls as $url) {
        try {
            $guard->assertTargetAllowed(new Uri($url), $defaultPolicy);
            test()->fail("Expected HttpPolicyViolationException for link-local IPv6 zone URL '{$url}'");
        } catch (HttpPolicyViolationException $e) {
            expect($e->getErrorCode())->toBe(HttpPolicyViolationException::CODE_DENIED_HOST);
        }
    }

    $privateUrls = [
        'http://[::1%25lo0]/admin',
        'http://[fd00::1%25eth0]/internal',
        'http://[fc00::1%25eth0]/internal',
        'http://[::ffff:127.0.0.1%25lo0]/admin',
    ];

    foreach ($privateUrls as $url) {
        try {
            $guard->assertTargetAllowed(new Uri($url), $privateBlockedPolicy);
            test()->fail("Expected HttpPolicyViolationException for private IPv6 zone URL '{$url}'");
        } catch (HttpPolicyViolationException $e) {
            expect($e->getErrorCode())->toBe(HttpPolicyViolationException::CODE_DENIED_HOST);
        }
    }

    // Also verify PSR-7 URI implementations that preserve literal %25 in getHost()
    $rawEncodedUri = new class() extends Uri
    {
        public function getScheme(): string
        {
            return 'http';
        }

        public function getHost(): string
        {
            return '[fe80::1%25eth0]';
        }

        public function __toString(): string
        {
            return 'http://[fe80::1%25eth0]/latest/meta-data/';
        }
    };

    try {
        $guard->assertTargetAllowed($rawEncodedUri, $defaultPolicy);
        test()->fail('Expected HttpPolicyViolationException for raw percent-encoded IPv6 zone host');
    } catch (HttpPolicyViolationException $e) {
        expect($e->getErrorCode())->toBe(HttpPolicyViolationException::CODE_DENIED_HOST);
    }

    // Valid public IPv6 literals and public hostnames remain allowed
    expect($guard->assertTargetAllowed(new Uri('https://[2606:2800:220:1:248:1893:25c8:1946]/items'), $privateBlockedPolicy))->toBe([])
        ->and($guard->assertTargetAllowed(new Uri('https://api.example.com/items'), $privateBlockedPolicy))->toBe(['93.184.216.34']);
});
