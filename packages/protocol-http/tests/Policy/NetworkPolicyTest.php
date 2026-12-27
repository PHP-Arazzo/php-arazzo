<?php

declare(strict_types=1);

namespace Alama\Arazzo\Tests\Protocol\Http\Policy;

use Alama\Arazzo\Protocol\Http\Exceptions\HttpPolicyViolationException;
use Alama\Arazzo\Protocol\Http\Execution\HostResolver;
use Alama\Arazzo\Protocol\Http\Execution\OutboundSafetyGuard;
use Alama\Arazzo\Protocol\Http\Policy\NetworkPolicy;
use GuzzleHttp\Psr7\Uri;

test('it_provides_fail_closed_strict_preset', function (): void {
    $strict = NetworkPolicy::strict();

    expect($strict->allowedSchemes)->toBe(NetworkPolicy::DEFAULT_ALLOWED_SCHEMES)
        ->and($strict->allowedHosts)->toBe([])
        ->and($strict->deniedHosts)->toBe([])
        ->and($strict->blockLinkLocal)->toBeTrue()
        ->and($strict->blockPrivateNetworks)->toBeTrue()
        ->and($strict->blockUnresolvable)->toBeTrue()
        ->and($strict->allowsHost('localhost'))->toBeFalse()
        ->and($strict->allowsHost('127.0.0.1'))->toBeFalse()
        ->and($strict->allowsHost('10.0.0.1'))->toBeFalse()
        ->and($strict->allowsHost('169.254.169.254'))->toBeFalse()
        ->and($strict->allowsHost('[fe80::1%25eth0]'))->toBeFalse()
        ->and($strict->allowsHost('fe80::1%eth0'))->toBeFalse()
        ->and($strict->allowsHost('[::1%25lo0]'))->toBeFalse()
        ->and($strict->allowsHost('[fd00::1%25eth0]'))->toBeFalse()
        ->and($strict->allowsHost('[fc00::1%25eth0]'))->toBeFalse()
        ->and($strict->allowsHost('93.184.216.34'))->toBeTrue()
        ->and($strict->allowsHost('[2606:2800:220:1:248:1893:25c8:1946]'))->toBeTrue();

    // Strict preset remains immutable across fluent with* chains
    $customized = $strict->withAllowedSchemes(['https'])->withAllowedHosts(['api.example.com']);
    expect($strict->allowedSchemes)->toBe(['http', 'https'])
        ->and($strict->allowedHosts)->toBe([])
        ->and($customized->allowedSchemes)->toBe(['https'])
        ->and($customized->allowedHosts)->toBe(['api.example.com'])
        ->and($customized->blockLinkLocal)->toBeTrue()
        ->and($customized->blockPrivateNetworks)->toBeTrue()
        ->and($customized->blockUnresolvable)->toBeTrue();

    // Unresolvable and private targets are rejected fail-closed by OutboundSafetyGuard
    $resolver = new class() extends HostResolver
    {
        public function resolveIps(string $host): array
        {
            return match (strtolower($host)) {
                'public.example.com' => ['93.184.216.34'],
                'internal.example.com' => ['10.0.0.42'],
                default => [],
            };
        }
    };
    $guard = new OutboundSafetyGuard($resolver);

    try {
        $guard->assertTargetAllowed(new Uri('https://missing.invalid/api'), $strict);
        test()->fail('Expected HttpPolicyViolationException for unresolvable host under NetworkPolicy::strict()');
    } catch (HttpPolicyViolationException $e) {
        expect($e->getErrorCode())->toBe(HttpPolicyViolationException::CODE_DENIED_HOST)
            ->and($e->getMessage())->toContain('could not be resolved');
    }

    try {
        $guard->assertTargetAllowed(new Uri('https://internal.example.com/api'), $strict);
        test()->fail('Expected HttpPolicyViolationException for private resolved IP under NetworkPolicy::strict()');
    } catch (HttpPolicyViolationException $e) {
        expect($e->getErrorCode())->toBe(HttpPolicyViolationException::CODE_DENIED_HOST);
    }

    expect($guard->assertTargetAllowed(new Uri('https://public.example.com/api'), $strict))->toBe(['93.184.216.34'])
        ->and($guard->assertTargetAllowed(new Uri('https://[2606:2800:220:1:248:1893:25c8:1946]/api'), $strict))->toBe([]);
});

it('rejects IPv6 zone-ID literals in allowsHost and allowsIp while preserving valid public IPv6 literals', function (): void {
    $default = NetworkPolicy::default();
    $strict = NetworkPolicy::strict();

    expect($default->allowsIp('[fe80::1%25eth0]'))->toBeFalse()
        ->and($default->allowsIp('fe80::1%eth0'))->toBeFalse()
        ->and($strict->allowsIp('[::1%25lo0]'))->toBeFalse()
        ->and($strict->allowsIp('[fd00::1%25eth0]'))->toBeFalse()
        ->and($strict->allowsIp('[fc00::1%25eth0]'))->toBeFalse()
        ->and($strict->allowsIp('2606:2800:220:1:248:1893:25c8:1946'))->toBeTrue()
        ->and($strict->allowsIp('[2606:2800:220:1:248:1893:25c8:1946]'))->toBeTrue();
});
