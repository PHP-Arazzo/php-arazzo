<?php

declare(strict_types=1);

namespace Alama\Arazzo\Tests\Protocol\Http\Execution;

use Alama\Arazzo\Protocol\Http\Execution\IpNetworkMatcher;

test('it_detects_ipv4_compatible_and_nat64_embedded_addresses', function (): void {
    // IPv4-compatible IPv6 (::/96)
    expect(IpNetworkMatcher::isLinkLocal('::169.254.169.254'))->toBeTrue()
        ->and(IpNetworkMatcher::isPrivateNetwork('::169.254.169.254'))->toBeFalse()
        ->and(IpNetworkMatcher::isPrivateNetwork('::127.0.0.1'))->toBeTrue()
        ->and(IpNetworkMatcher::isLinkLocal('::127.0.0.1'))->toBeFalse()
        ->and(IpNetworkMatcher::isPrivateNetwork('::10.0.0.1'))->toBeTrue()
        ->and(IpNetworkMatcher::isLinkLocal('::93.184.216.34'))->toBeFalse()
        ->and(IpNetworkMatcher::isPrivateNetwork('::93.184.216.34'))->toBeFalse();

    // NAT64 well-known prefix (64:ff9b::/96)
    expect(IpNetworkMatcher::isLinkLocal('64:ff9b::169.254.169.254'))->toBeTrue()
        ->and(IpNetworkMatcher::isLinkLocal('64:ff9b::a9fe:a9fe'))->toBeTrue()
        ->and(IpNetworkMatcher::isPrivateNetwork('64:ff9b::10.0.0.1'))->toBeTrue()
        ->and(IpNetworkMatcher::isPrivateNetwork('64:ff9b::127.0.0.1'))->toBeTrue()
        ->and(IpNetworkMatcher::isLinkLocal('64:ff9b::93.184.216.34'))->toBeFalse()
        ->and(IpNetworkMatcher::isPrivateNetwork('64:ff9b::93.184.216.34'))->toBeFalse();

    // NAT64 local-use prefix (64:ff9b:1::/48)
    expect(IpNetworkMatcher::isLinkLocal('64:ff9b:1::169.254.169.254'))->toBeTrue()
        ->and(IpNetworkMatcher::isPrivateNetwork('64:ff9b:1::10.0.0.1'))->toBeTrue()
        ->and(IpNetworkMatcher::isLinkLocal('64:ff9b:1::93.184.216.34'))->toBeFalse()
        ->and(IpNetworkMatcher::isPrivateNetwork('64:ff9b:1::93.184.216.34'))->toBeFalse();

    // IPv4-translated prefix (::ffff:0:0:0/96)
    expect(IpNetworkMatcher::isLinkLocal('::ffff:0:169.254.169.254'))->toBeTrue()
        ->and(IpNetworkMatcher::isPrivateNetwork('::ffff:0:127.0.0.1'))->toBeTrue()
        ->and(IpNetworkMatcher::isLinkLocal('::ffff:0:93.184.216.34'))->toBeFalse()
        ->and(IpNetworkMatcher::isPrivateNetwork('::ffff:0:93.184.216.34'))->toBeFalse();

    // 6to4 prefix (2002::/16)
    expect(IpNetworkMatcher::isLinkLocal('2002:a9fe:a9fe::1'))->toBeTrue()
        ->and(IpNetworkMatcher::isPrivateNetwork('2002:7f00:0001::1'))->toBeTrue()
        ->and(IpNetworkMatcher::isPrivateNetwork('2002:0a00:0001::1'))->toBeTrue()
        ->and(IpNetworkMatcher::isLinkLocal('2002:5db8:d822::1'))->toBeFalse()
        ->and(IpNetworkMatcher::isPrivateNetwork('2002:5db8:d822::1'))->toBeFalse();

    // IPv4-mapped prefix (::ffff:0:0/96)
    expect(IpNetworkMatcher::isLinkLocal('::ffff:169.254.169.254'))->toBeTrue()
        ->and(IpNetworkMatcher::isPrivateNetwork('::ffff:127.0.0.1'))->toBeTrue();
});

it('preserves unspecified :: as link-local only and loopback ::1 as private only', function (): void {
    expect(IpNetworkMatcher::isLinkLocal('::'))->toBeTrue()
        ->and(IpNetworkMatcher::isPrivateNetwork('::'))->toBeFalse()
        ->and(IpNetworkMatcher::isPrivateNetwork('::1'))->toBeTrue()
        ->and(IpNetworkMatcher::isLinkLocal('::1'))->toBeFalse()
        ->and(IpNetworkMatcher::isLinkLocal('[::]'))->toBeTrue()
        ->and(IpNetworkMatcher::isPrivateNetwork('[::1]'))->toBeTrue()
        ->and(IpNetworkMatcher::isLinkLocal('[::1]'))->toBeFalse();
});

it('identifies non-canonical IPv4 literals without false positives on canonical IPs or hostnames', function (): void {
    $nonCanonical = [
        '2852039166',
        '2130706433',
        '0',
        '127.1',
        '127.0.1',
        '169.254.43518',
        '0177.0.0.1',
        '0177.0000.0000.0001',
        '0251.0376.0251.0376',
        '0x7f000001',
        '0X7F000001',
        '0x7f.0.0.1',
        '0x7f.1',
        '0177.0x0.0.1',
        '127.1.',
        '127.0.0.256',
    ];

    foreach ($nonCanonical as $host) {
        expect(IpNetworkMatcher::isNonCanonicalIpv4($host))
            ->toBeTrue("Expected '{$host}' to be flagged as non-canonical IPv4");
    }

    $validOrNonIpv4 = [
        '',
        '127.0.0.1',
        '169.254.169.254',
        '93.184.216.34',
        '::1',
        '[::1]',
        'localhost',
        'api.example.com',
        '123.example.com',
        '0x123.example.com',
        '1.2.3.4.5',
    ];

    foreach ($validOrNonIpv4 as $host) {
        expect(IpNetworkMatcher::isNonCanonicalIpv4($host))
            ->toBeFalse("Expected '{$host}' NOT to be flagged as non-canonical IPv4");
    }
});

it('detects localhost and localhost subdomains case-insensitively with trailing dots', function (): void {
    expect(IpNetworkMatcher::isLocalhost('localhost'))->toBeTrue()
        ->and(IpNetworkMatcher::isLocalhost('LOCALHOST.'))->toBeTrue()
        ->and(IpNetworkMatcher::isLocalhost('sub.localhost'))->toBeTrue()
        ->and(IpNetworkMatcher::isLocalhost('a.b.localhost.'))->toBeTrue()
        ->and(IpNetworkMatcher::isLocalhost('notlocalhost'))->toBeFalse()
        ->and(IpNetworkMatcher::isLocalhost('localhost.example.com'))->toBeFalse();
});

it('strips percent-encoded, raw, uppercase, and malformed IPv6 zone identifiers without regressing public IPv6 or hostnames', function (): void {
    $linkLocalZoneLiterals = [
        '[fe80::1%25eth0]',
        '[FE80::1%25ETH0]',
        'fe80::1%eth0',
        'fe80::1%25eth0',
        '[fe80::1%eth0]',
        '[fe80::1%25]',
        '[fe80::1%]',
        '[fe80::1%25eth0%25extra]',
        '[fe80::1%25eth0].',
        '[::%25eth0]',
        '[::ffff:169.254.169.254%25eth0]',
    ];

    foreach ($linkLocalZoneLiterals as $literal) {
        expect(IpNetworkMatcher::isIpLiteral($literal))
            ->toBeTrue("Expected '{$literal}' to be classified as an IP literal")
            ->and(IpNetworkMatcher::isLinkLocal($literal))
            ->toBeTrue("Expected '{$literal}' to be classified as link-local");
    }

    $privateZoneLiterals = [
        '[::1%25lo0]',
        '::1%lo0',
        '[fd00::1%25eth0]',
        'fd00::1%eth0',
        '[fc00::1%25eth0]',
        '[FC00::1%25ETH0]',
        '[::ffff:127.0.0.1%25lo0]',
    ];

    foreach ($privateZoneLiterals as $literal) {
        expect(IpNetworkMatcher::isIpLiteral($literal))
            ->toBeTrue("Expected '{$literal}' to be classified as an IP literal")
            ->and(IpNetworkMatcher::isPrivateNetwork($literal))
            ->toBeTrue("Expected '{$literal}' to be classified as private network");
    }

    // Valid public IPv6 literals and hostnames remain intact
    expect(IpNetworkMatcher::normalizeHost('[2606:2800:220:1:248:1893:25c8:1946]'))
        ->toBe('2606:2800:220:1:248:1893:25c8:1946')
        ->and(IpNetworkMatcher::isIpLiteral('[2606:2800:220:1:248:1893:25c8:1946]'))->toBeTrue()
        ->and(IpNetworkMatcher::isLinkLocal('[2606:2800:220:1:248:1893:25c8:1946]'))->toBeFalse()
        ->and(IpNetworkMatcher::isPrivateNetwork('[2606:2800:220:1:248:1893:25c8:1946]'))->toBeFalse()
        ->and(IpNetworkMatcher::normalizeHost('2606:2800:220:1:248:1893:25c8:1946'))
        ->toBe('2606:2800:220:1:248:1893:25c8:1946')
        ->and(IpNetworkMatcher::normalizeHost('API.Example.COM.'))->toBe('api.example.com')
        ->and(IpNetworkMatcher::isIpLiteral('api.example.com'))->toBeFalse()
        ->and(IpNetworkMatcher::matchesAnyPattern('[fe80::1%25eth0]', ['fe80::/10']))->toBeTrue()
        ->and(IpNetworkMatcher::matchesAnyPattern('[2001:db8::1%25eth0]', ['2001:db8::/32']))->toBeTrue();
});
