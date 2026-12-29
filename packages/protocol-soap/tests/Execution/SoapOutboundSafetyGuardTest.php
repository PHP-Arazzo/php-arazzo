<?php

declare(strict_types=1);

namespace Alama\Arazzo\Tests\Protocol\Soap\Execution;

use Alama\Arazzo\Protocol\Soap\Exceptions\InvalidSoapPolicyException;
use Alama\Arazzo\Protocol\Soap\Exceptions\SoapPolicyViolationException;
use Alama\Arazzo\Protocol\Soap\Execution\SoapHostResolver;
use Alama\Arazzo\Protocol\Soap\Execution\SoapNetworkMatcher;
use Alama\Arazzo\Protocol\Soap\Execution\SoapOutboundSafetyGuard;
use Alama\Arazzo\Protocol\Soap\Policy\SoapNetworkPolicy;
use Alama\Arazzo\Protocol\Soap\Policy\SoapPolicy;
use GuzzleHttp\Psr7\Uri;

function fakeSoapHostResolver(array|false $dnsRecords, array|false $osHosts): SoapHostResolver
{
    return new class($dnsRecords, $osHosts) extends SoapHostResolver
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

it('rejects empty allowed schemes in SoapPolicy', function (): void {
    expect(fn () => SoapPolicy::default()->withAllowedSchemes([]))
        ->toThrow(InvalidSoapPolicyException::class, 'at least one allowed URI scheme');
    expect(fn () => new SoapNetworkPolicy(allowedSchemes: ['   ']))
        ->toThrow(InvalidSoapPolicyException::class);
});

it('blocks disallowed schemes and relative URIs by default', function (): void {
    $guard = new SoapOutboundSafetyGuard(fakeSoapHostResolver(false, false));
    $policy = SoapPolicy::default();

    foreach (['file:///etc/passwd', 'ftp://example.com/soap', 'gopher://127.0.0.1:6379/_INFO', 'data:text/xml,<a/>', '/relative/soap', ''] as $url) {
        try {
            $guard->assertTargetAllowed(new Uri($url), $policy);
            test()->fail("Expected SoapPolicyViolationException for scheme '{$url}'");
        } catch (SoapPolicyViolationException $e) {
            expect($e->getErrorCode())->toBe(SoapPolicyViolationException::CODE_SCHEME_REFUSED);
        }
    }

    // Empty host with allowed scheme is denied as host violation.
    $emptyHostUri = (new Uri())->withScheme('http')->withPath('/soap');
    expect(fn () => $guard->assertTargetAllowed($emptyHostUri, $policy))
        ->toThrow(SoapPolicyViolationException::class);
});

it('blocks localhost, non-canonical IPv4, loopback, private, link-local, IPv4-embedded IPv6, and NAT64 targets by default', function (): void {
    $guard = new SoapOutboundSafetyGuard(fakeSoapHostResolver(false, false));
    $policy = SoapPolicy::default();

    $blocked = [
        'http://localhost/soap',
        'http://LOCALHOST./soap',
        'http://sub.localhost/soap',
        'http://a.b.localhost./soap',
        'http://2852039166/soap',
        'http://127.1/soap',
        'http://127.0.1/soap',
        'http://169.254.43518/soap',
        'http://0177.0.0.1/soap',
        'http://0251.0376.0251.0376/soap',
        'http://0x7f000001/soap',
        'http://0x7f.0.0.1/soap',
        'http://127.0.0.1/soap',
        'http://10.0.0.1/soap',
        'http://172.16.0.1/soap',
        'http://192.168.1.1/soap',
        'http://100.64.0.1/soap',
        'http://169.254.169.254/soap',
        'http://0.0.0.0/soap',
        'http://[::1]/soap',
        'http://[::]/soap',
        'http://[fe80::1]/soap',
        'http://[fe80::1%25eth0]/soap',
        'http://[fc00::1]/soap',
        'http://[fd12:3456::1]/soap',
        'http://[::ffff:169.254.169.254]/soap',
        'http://[::ffff:127.0.0.1]/soap',
        'http://[::169.254.169.254]/soap',
        'http://[::127.0.0.1]/soap',
        'http://[64:ff9b::169.254.169.254]/soap',
        'http://[64:ff9b:1::10.0.0.1]/soap',
        'http://[::ffff:0:127.0.0.1]/soap',
        'http://[2002:a9fe:a9fe::1]/soap',
    ];

    foreach ($blocked as $url) {
        try {
            $guard->assertTargetAllowed(new Uri($url), $policy);
            test()->fail("Expected SoapPolicyViolationException for '{$url}'");
        } catch (SoapPolicyViolationException $e) {
            expect($e->getErrorCode())->toBe(SoapPolicyViolationException::CODE_DENIED_HOST);
        }
    }
});

it('rejects non-canonical IPv4 even when private and link-local blocking are disabled', function (): void {
    $guard = new SoapOutboundSafetyGuard(fakeSoapHostResolver(false, false));
    $permissive = SoapPolicy::default()
        ->withBlockLinkLocal(false)
        ->withBlockPrivateNetworks(false);

    foreach (['http://2852039166/', 'http://127.1/', 'http://0177.0.0.1/', 'http://0x7f000001/'] as $url) {
        expect(fn () => $guard->assertTargetAllowed(new Uri($url), $permissive))
            ->toThrow(SoapPolicyViolationException::class);
    }

    // Opt-in allows localhost and loopback while link-local can remain blocked independently.
    $localOptIn = SoapPolicy::default()->withBlockPrivateNetworks(false);
    $guard->assertTargetAllowed(new Uri('http://localhost:8080/soap/calculator'), $localOptIn);
    $guard->assertTargetAllowed(new Uri('http://127.0.0.1:8080/soap'), $localOptIn);
    expect(fn () => $guard->assertTargetAllowed(new Uri('http://169.254.169.254/soap'), $localOptIn))
        ->toThrow(SoapPolicyViolationException::class);
});

it('enforces allowedHosts, deniedHosts, wildcards, and CIDR rules', function (): void {
    $guard = new SoapOutboundSafetyGuard(fakeSoapHostResolver([['ip' => '93.184.216.34']], false));

    $allowList = SoapPolicy::default()->withAllowedHosts(['*.example.com', '198.51.100.0/24']);
    $guard->assertTargetAllowed(new Uri('https://soap.example.com/service'), $allowList);
    $guard->assertTargetAllowed(new Uri('https://198.51.100.42/service'), $allowList);
    expect(fn () => $guard->assertTargetAllowed(new Uri('https://example.com/service'), $allowList))
        ->toThrow(SoapPolicyViolationException::class);
    expect(fn () => $guard->assertTargetAllowed(new Uri('https://other.org/service'), $allowList))
        ->toThrow(SoapPolicyViolationException::class);

    $denyList = SoapPolicy::default()->withDeniedHosts(['evil.example.com', '93.184.216.0/24', '']);
    expect(fn () => $guard->assertTargetAllowed(new Uri('https://evil.example.com/soap'), $denyList))
        ->toThrow(SoapPolicyViolationException::class);
    expect(fn () => $guard->assertTargetAllowed(new Uri('https://api.example.com/soap'), $denyList))
        ->toThrow(SoapPolicyViolationException::class, '93.184.216.34');

    // Public literal IP is allowed under default policy.
    $guard->assertTargetAllowed(new Uri('https://93.184.216.34/soap'), SoapPolicy::default());
    expect(SoapPolicy::default()->allowsIp('not-an-ip'))->toBeFalse();
    expect(SoapNetworkMatcher::matchesAnyPattern('93.184.216.34', ['invalid/cidr', '93.184.216.34/99', 'not-ip/24', '2001:db8::/32', '']))->toBeFalse();
});

it('resolves DNS A/AAAA and OS IPv4/IPv6 hosts entries and blocks private/link-local resolved IPs', function (): void {
    $hostsFile = tempnam(sys_get_temp_dir(), 'arazzo-soap-hosts-');
    expect($hostsFile)->toBeString();

    file_put_contents($hostsFile, implode("\n", [
        '# Synthetic OS hosts file',
        '::1 soap-loopback.invalid',
        "fe80::1%eth0\tsoap-linklocal.invalid alias-soap-ll.invalid # inline comment",
        'FC00::42 soap-ula.invalid',
        '2606:2800:220:1:248:1893:25c8:1946 soap-public.invalid',
        'not-an-ip malformed.invalid',
        '127.0.0.1',
    ]));

    try {
        $resolver = new class($hostsFile) extends SoapHostResolver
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

        expect($resolver->resolveIps('soap-loopback.invalid'))->toBe(['::1'])
            ->and($resolver->resolveIps('SOAP-LINKLOCAL.INVALID.'))->toBe(['fe80::1'])
            ->and($resolver->resolveIps('alias-soap-ll.invalid'))->toBe(['fe80::1'])
            ->and($resolver->resolveIps('soap-ula.invalid'))->toBe(['fc00::42'])
            ->and($resolver->resolveIps('soap-public.invalid'))->toBe(['2606:2800:220:1:248:1893:25c8:1946'])
            ->and($resolver->resolveIps('malformed.invalid'))->toBe([])
            ->and($resolver->resolveIps(''))->toBe([])
            ->and($resolver->resolveIps('93.184.216.34'))->toBe([]);

        $guard = new SoapOutboundSafetyGuard($resolver);
        $policy = SoapPolicy::default();

        foreach ([
            'http://soap-loopback.invalid/soap',
            'http://soap-linklocal.invalid/soap',
            'http://alias-soap-ll.invalid/soap',
            'http://soap-ula.invalid/soap',
        ] as $url) {
            expect(fn () => $guard->assertTargetAllowed(new Uri($url), $policy))
                ->toThrow(SoapPolicyViolationException::class);
        }

        // Public IPv6 hosts entry is permitted.
        $guard->assertTargetAllowed(new Uri('https://soap-public.invalid/soap'), $policy);
    } finally {
        @unlink($hostsFile);
    }
});

it('merges DNS and OS IPs and handles missing hosts files cleanly in SoapHostResolver', function (): void {
    $merged = fakeSoapHostResolver(
        dnsRecords: [
            ['ip' => '93.184.216.34'],
            ['ipv6' => '2606:2800:220:1:248:1893:25c8:1946'],
        ],
        osHosts: ['93.184.216.34', '93.184.216.35'],
    );

    expect($merged->resolveIps('example.com'))->toBe([
        '93.184.216.34',
        '2606:2800:220:1:248:1893:25c8:1946',
        '93.184.216.35',
    ]);

    $missingPath = sys_get_temp_dir().DIRECTORY_SEPARATOR.'arazzo-soap-missing-hosts-'.bin2hex(random_bytes(8));
    $missingResolver = new class($missingPath) extends SoapHostResolver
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

    // Default resolver exercises real OS path lookup for localhost.
    $defaultResolver = new SoapHostResolver();
    expect($defaultResolver->resolveIps('localhost'))->toContain('127.0.0.1');
});

it('handles URI implementations that leave getScheme/getHost empty and fall back to parse_url', function (): void {
    $rawUri = new class('http://169.254.169.254/soap') extends Uri
    {
        public function getScheme(): string
        {
            return '';
        }

        public function getHost(): string
        {
            return '';
        }
    };

    $guard = new SoapOutboundSafetyGuard(fakeSoapHostResolver(false, false));

    expect(fn () => $guard->assertTargetAllowed($rawUri, SoapPolicy::default()))
        ->toThrow(SoapPolicyViolationException::class);
});

test('it_blocks_non_canonical_ipv4_including_octal_on_all_platforms', function (): void {
    $nonCanonical = [
        '0177.0.0.1',
        '010.0.0.1',
        '0177.0.0.01',
        '00.0.0.0',
        '0177.0000.0000.0001',
        '0251.0376.0251.0376',
        '2852039166',
        '2130706433',
        '0',
        '127.1',
        '127.0.1',
        '169.254.43518',
        '0x7f000001',
        '0X7F000001',
        '0x7f.0.0.1',
        '0x7f.1',
        '0177.0x0.0.1',
        '127.1.',
        '127.0.0.256',
    ];

    $guard = new SoapOutboundSafetyGuard(fakeSoapHostResolver(false, false));
    $defaultPolicy = SoapPolicy::default();
    $permissivePolicy = SoapPolicy::default()
        ->withBlockLinkLocal(false)
        ->withBlockPrivateNetworks(false);

    foreach ($nonCanonical as $host) {
        expect(SoapNetworkMatcher::isNonCanonicalIpv4($host))
            ->toBeTrue("Expected '{$host}' to be flagged as non-canonical IPv4")
            ->and(SoapNetworkMatcher::isIpLiteral($host))
            ->toBeFalse("Expected '{$host}' NOT to be treated as a canonical IP literal")
            ->and($defaultPolicy->allowsIp($host))->toBeFalse();

        expect(fn () => $guard->assertTargetAllowed(new Uri("http://{$host}/soap"), $defaultPolicy))
            ->toThrow(SoapPolicyViolationException::class);
        expect(fn () => $guard->assertTargetAllowed(new Uri("http://{$host}/soap"), $permissivePolicy))
            ->toThrow(SoapPolicyViolationException::class);
    }

    $canonicalOrHostnames = [
        '',
        '0.0.0.0',
        '127.0.0.1',
        '169.254.169.254',
        '93.184.216.34',
        '::1',
        '[::1]',
        '[fe80::1%25eth0]',
        'localhost',
        'soap.example',
        '123.example',
        '0x123.example',
        '1.2.3.4.5',
    ];

    foreach ($canonicalOrHostnames as $host) {
        expect(SoapNetworkMatcher::isNonCanonicalIpv4($host))
            ->toBeFalse("Expected '{$host}' NOT to be flagged as non-canonical IPv4");
    }
});
