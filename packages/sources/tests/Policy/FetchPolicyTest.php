<?php

declare(strict_types=1);

use Alama\Arazzo\Sources\Policy\FetchPolicy;

it('constructs with spec-aligned defaults', function (): void {
    $policy = FetchPolicy::default();

    expect($policy->connectTimeout)->toBe(FetchPolicy::DEFAULT_CONNECT_TIMEOUT)
        ->and($policy->timeout)->toBe(FetchPolicy::DEFAULT_TIMEOUT)
        ->and($policy->maxBytes)->toBe(FetchPolicy::DEFAULT_MAX_BYTES)
        ->and($policy->allowedSchemes)->toBe(['http', 'https', 'file'])
        ->and($policy->strictReachability)->toBeFalse()
        ->and($policy->maxRedirects)->toBe(FetchPolicy::DEFAULT_MAX_REDIRECTS)
        ->and($policy->blockPrivateNetworks)->toBe(FetchPolicy::DEFAULT_BLOCK_PRIVATE_NETWORKS)
        ->and($policy->allowedHosts)->toBe([])
        ->and($policy->deniedHosts)->toBe([])
        ->and($policy->allowsScheme('HTTP'))->toBeTrue()
        ->and($policy->allowsScheme('https'))->toBeTrue()
        ->and($policy->allowsScheme('file'))->toBeTrue()
        ->and($policy->allowsScheme('ftp'))->toBeFalse();
});

it('produces immutable modified copies via fluent with* methods', function (): void {
    $base = FetchPolicy::default();
    $custom = $base
        ->withMaxRedirects(3)
        ->withBlockPrivateNetworks(false)
        ->withAllowedHosts(['API.Example.com.', '*.trusted.example'])
        ->withDeniedHosts(['evil.example.com', '10.0.0.0/8'])
        ->withConnectTimeout(1.5)
        ->withTimeout(12.0)
        ->withMaxBytes(1024)
        ->withAllowedSchemes(['HTTPS', 'https', 'file'])
        ->withStrictReachability();

    expect($base->connectTimeout)->toBe(2.0)
        ->and($base->timeout)->toBe(5.0)
        ->and($base->maxBytes)->toBe(FetchPolicy::DEFAULT_MAX_BYTES)
        ->and($base->strictReachability)->toBeFalse()
        ->and($base->maxRedirects)->toBe(5)
        ->and($base->blockPrivateNetworks)->toBeTrue()
        ->and($base->allowedHosts)->toBe([])
        ->and($base->deniedHosts)->toBe([])
        ->and($custom->connectTimeout)->toBe(1.5)
        ->and($custom->timeout)->toBe(12.0)
        ->and($custom->maxBytes)->toBe(1024)
        ->and($custom->allowedSchemes)->toBe(['https', 'file'])
        ->and($custom->strictReachability)->toBeTrue()
        ->and($custom->maxRedirects)->toBe(3)
        ->and($custom->blockPrivateNetworks)->toBeFalse()
        ->and($custom->allowedHosts)->toBe(['api.example.com', '*.trusted.example'])
        ->and($custom->deniedHosts)->toBe(['evil.example.com', '10.0.0.0/8'])
        ->and($custom->allowsScheme('http'))->toBeFalse()
        ->and($custom->allowsScheme('https'))->toBeTrue();
});

it('rejects non-positive connectTimeout', function (): void {
    FetchPolicy::default()->withConnectTimeout(0.0);
})->throws(InvalidArgumentException::class, 'connectTimeout');

it('rejects non-positive timeout', function (): void {
    FetchPolicy::default()->withTimeout(-1.0);
})->throws(InvalidArgumentException::class, 'timeout');

it('rejects maxBytes below 1', function (): void {
    FetchPolicy::default()->withMaxBytes(0);
})->throws(InvalidArgumentException::class, 'maxBytes');

it('rejects negative maxRedirects while permitting 0', function (): void {
    expect(FetchPolicy::default()->withMaxRedirects(0)->maxRedirects)->toBe(0);

    FetchPolicy::default()->withMaxRedirects(-1);
})->throws(InvalidArgumentException::class, 'maxRedirects');

it('sets allowed base directories via an immutable builder', function (): void {
    $policy = FetchPolicy::default()->withAllowedBaseDirs(['/app/data', '/app/data']);

    expect($policy->allowedBaseDirs)->toBe(['/app/data'])
        ->and(FetchPolicy::default()->allowedBaseDirs)->toBe([]);
});

it('toggles whether absolute local paths are allowed via an immutable builder', function (): void {
    $policy = FetchPolicy::default()->withAllowAbsoluteLocalPaths(true);

    expect($policy->allowAbsolute)->toBeTrue()
        ->and(FetchPolicy::default()->allowAbsolute)->toBeFalse();
});

it('remoteOnly disables the file scheme while keeping remote schemes', function (): void {
    $policy = FetchPolicy::remoteOnly();

    expect($policy->allowedSchemes)->toBe(['http', 'https'])
        ->and($policy->allowsScheme('file'))->toBeFalse()
        ->and($policy->allowsScheme('https'))->toBeTrue()
        ->and($policy->allowsScheme('http'))->toBeTrue();
});
