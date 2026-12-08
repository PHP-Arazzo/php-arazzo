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

it('fails closed in HostResolver when DNS and OS lookups yield no IPs or host is empty', function (): void {
    $resolver = fakeDnsHostResolver(false, false);

    try {
        $resolver->resolveIps('unresolvable.invalid');
        test()->fail('Expected HttpPolicyViolationException');
    } catch (HttpPolicyViolationException $e) {
        expect($e->getErrorCode())->toBe(HttpPolicyViolationException::CODE_DENIED_HOST);
    }

    try {
        $resolver->resolveIps('');
        test()->fail('Expected HttpPolicyViolationException');
    } catch (HttpPolicyViolationException $e) {
        expect($e->getErrorCode())->toBe(HttpPolicyViolationException::CODE_DENIED_HOST);
    }

    $emptyResolver = fakeDnsHostResolver([], []);
    expect(fn () => $emptyResolver->resolveIps('empty.invalid'))
        ->toThrow(HttpPolicyViolationException::class);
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

it('fails closed in OutboundSafetyGuard even if a custom HostResolver returns an empty array', function (): void {
    $emptyCustomResolver = new class() extends HostResolver
    {
        public function resolveIps(string $host): array
        {
            return [];
        }
    };

    $guard = new OutboundSafetyGuard($emptyCustomResolver);

    try {
        $guard->assertTargetAllowed(new Uri('https://custom-empty.example/api'), NetworkPolicy::default());
        test()->fail('Expected HttpPolicyViolationException');
    } catch (HttpPolicyViolationException $e) {
        expect($e->getErrorCode())->toBe(HttpPolicyViolationException::CODE_DENIED_HOST);
    }
});

it('fails closed in OutboundSafetyGuard when HostResolver throws on unresolvable host', function (): void {
    $guard = new OutboundSafetyGuard(fakeDnsHostResolver(false, false));

    try {
        $guard->assertTargetAllowed(new Uri('https://missing.invalid/api'), NetworkPolicy::default());
        test()->fail('Expected HttpPolicyViolationException');
    } catch (HttpPolicyViolationException $e) {
        expect($e->getErrorCode())->toBe(HttpPolicyViolationException::CODE_DENIED_HOST)
            ->and($e->getMessage())->toContain('https://missing.invalid/api');
    }
});

it('returns validated IPs for hostname targets and empty list for relative URIs and canonical IP literals', function (): void {
    $resolver = fakeDnsHostResolver([['ip' => '93.184.216.34']], false);
    $guard = new OutboundSafetyGuard($resolver);
    $policy = NetworkPolicy::default();

    expect($guard->assertTargetAllowed(new Uri('/relative/path'), $policy))->toBe([])
        ->and($guard->assertTargetAllowed(new Uri('https://93.184.216.34/items'), $policy))->toBe([])
        ->and($guard->assertTargetAllowed(new Uri('https://api.example.com/items'), $policy))->toBe(['93.184.216.34']);
});
