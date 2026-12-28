<?php

declare(strict_types=1);

namespace Alama\Arazzo\Tests\Protocol\Rpc\Execution;

use Alama\Arazzo\Protocol\Rpc\Execution\RpcIpNetworkMatcher;

it('detects IPv4-embedded IPv6, NAT64, 6to4, and IPv4-mapped addresses', function (): void {
    // IPv4-compatible IPv6 (::/96)
    expect(RpcIpNetworkMatcher::isLinkLocal('::169.254.169.254'))->toBeTrue()
        ->and(RpcIpNetworkMatcher::isPrivateNetwork('::169.254.169.254'))->toBeFalse()
        ->and(RpcIpNetworkMatcher::isPrivateNetwork('::127.0.0.1'))->toBeTrue()
        ->and(RpcIpNetworkMatcher::isPrivateNetwork('::10.0.0.1'))->toBeTrue()
        ->and(RpcIpNetworkMatcher::isLinkLocal('::93.184.216.34'))->toBeFalse()
        ->and(RpcIpNetworkMatcher::isPrivateNetwork('::93.184.216.34'))->toBeFalse();

    // NAT64 well-known prefix (64:ff9b::/96)
    expect(RpcIpNetworkMatcher::isLinkLocal('64:ff9b::169.254.169.254'))->toBeTrue()
        ->and(RpcIpNetworkMatcher::isLinkLocal('64:ff9b::a9fe:a9fe'))->toBeTrue()
        ->and(RpcIpNetworkMatcher::isPrivateNetwork('64:ff9b::10.0.0.1'))->toBeTrue()
        ->and(RpcIpNetworkMatcher::isPrivateNetwork('64:ff9b::127.0.0.1'))->toBeTrue()
        ->and(RpcIpNetworkMatcher::isLinkLocal('64:ff9b::93.184.216.34'))->toBeFalse()
        ->and(RpcIpNetworkMatcher::isPrivateNetwork('64:ff9b::93.184.216.34'))->toBeFalse();

    // NAT64 local-use prefix (64:ff9b:1::/48)
    expect(RpcIpNetworkMatcher::isLinkLocal('64:ff9b:1::169.254.169.254'))->toBeTrue()
        ->and(RpcIpNetworkMatcher::isPrivateNetwork('64:ff9b:1::10.0.0.1'))->toBeTrue()
        ->and(RpcIpNetworkMatcher::isLinkLocal('64:ff9b:1::93.184.216.34'))->toBeFalse()
        ->and(RpcIpNetworkMatcher::isPrivateNetwork('64:ff9b:1::93.184.216.34'))->toBeFalse();

    // IPv4-translated prefix (::ffff:0:0:0/96)
    expect(RpcIpNetworkMatcher::isLinkLocal('::ffff:0:169.254.169.254'))->toBeTrue()
        ->and(RpcIpNetworkMatcher::isPrivateNetwork('::ffff:0:127.0.0.1'))->toBeTrue()
        ->and(RpcIpNetworkMatcher::isLinkLocal('::ffff:0:93.184.216.34'))->toBeFalse()
        ->and(RpcIpNetworkMatcher::isPrivateNetwork('::ffff:0:93.184.216.34'))->toBeFalse();

    // 6to4 prefix (2002::/16)
    expect(RpcIpNetworkMatcher::isLinkLocal('2002:a9fe:a9fe::1'))->toBeTrue()
        ->and(RpcIpNetworkMatcher::isPrivateNetwork('2002:7f00:0001::1'))->toBeTrue()
        ->and(RpcIpNetworkMatcher::isPrivateNetwork('2002:0a00:0001::1'))->toBeTrue()
        ->and(RpcIpNetworkMatcher::isLinkLocal('2002:5db8:d822::1'))->toBeFalse()
        ->and(RpcIpNetworkMatcher::isPrivateNetwork('2002:5db8:d822::1'))->toBeFalse();

    // IPv4-mapped prefix (::ffff:0:0/96)
    expect(RpcIpNetworkMatcher::isLinkLocal('::ffff:169.254.169.254'))->toBeTrue()
        ->and(RpcIpNetworkMatcher::isPrivateNetwork('::ffff:127.0.0.1'))->toBeTrue();
});

it('handles IPv6 unspecified, loopback, brackets, and zone identifiers', function (): void {
    expect(RpcIpNetworkMatcher::isLinkLocal('::'))->toBeTrue()
        ->and(RpcIpNetworkMatcher::isPrivateNetwork('::'))->toBeFalse()
        ->and(RpcIpNetworkMatcher::isPrivateNetwork('::1'))->toBeTrue()
        ->and(RpcIpNetworkMatcher::isLinkLocal('::1'))->toBeFalse()
        ->and(RpcIpNetworkMatcher::isLinkLocal('[::]'))->toBeTrue()
        ->and(RpcIpNetworkMatcher::isPrivateNetwork('[::1]'))->toBeTrue()
        ->and(RpcIpNetworkMatcher::isLinkLocal('[fe80::1%25eth0]'))->toBeTrue()
        ->and(RpcIpNetworkMatcher::isLinkLocal('fe80::1%eth0'))->toBeTrue();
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
        '010.0.0.1',
        '0177.0.0.01',
        '00.0.0.0',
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
        expect(RpcIpNetworkMatcher::isNonCanonicalIpv4($host))
            ->toBeTrue("Expected '{$host}' to be flagged as non-canonical IPv4")
            ->and(RpcIpNetworkMatcher::isIpLiteral($host))
            ->toBeFalse("Expected '{$host}' NOT to be treated as a canonical IP literal");
    }

    $validOrNonIpv4 = [
        '',
        '127.0.0.1',
        '169.254.169.254',
        '93.184.216.34',
        '::1',
        '[::1]',
        'localhost',
        'rpc.example.com',
        '123.example.com',
        '0x123.example.com',
        '1.2.3.4.5',
    ];

    foreach ($validOrNonIpv4 as $host) {
        expect(RpcIpNetworkMatcher::isNonCanonicalIpv4($host))
            ->toBeFalse("Expected '{$host}' NOT to be flagged as non-canonical IPv4");
    }
});

it('detects localhost and localhost subdomains case-insensitively with trailing dots', function (): void {
    expect(RpcIpNetworkMatcher::isLocalhost('localhost'))->toBeTrue()
        ->and(RpcIpNetworkMatcher::isLocalhost('LOCALHOST.'))->toBeTrue()
        ->and(RpcIpNetworkMatcher::isLocalhost('sub.localhost'))->toBeTrue()
        ->and(RpcIpNetworkMatcher::isLocalhost('a.b.localhost.'))->toBeTrue()
        ->and(RpcIpNetworkMatcher::isLocalhost('notlocalhost'))->toBeFalse()
        ->and(RpcIpNetworkMatcher::isLocalhost('localhost.example.com'))->toBeFalse();
});
