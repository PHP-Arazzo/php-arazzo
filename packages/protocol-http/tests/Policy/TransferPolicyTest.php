<?php

declare(strict_types=1);

namespace Alama\Arazzo\Tests\Protocol\Http\Policy;

use Alama\Arazzo\Protocol\Http\Exceptions\InvalidHttpPolicyException;
use Alama\Arazzo\Protocol\Http\Policy\TransferPolicy;

it('defaults the total request timeout to a finite 30 seconds and disallows unsafe clients', function (): void {
    $transfer = TransferPolicy::default();

    expect($transfer->totalTimeout)->toBe(TransferPolicy::DEFAULT_TOTAL_TIMEOUT)
        ->and($transfer->totalTimeout)->toBe(30.0)
        ->and($transfer->connectTimeout)->toBe(TransferPolicy::DEFAULT_CONNECT_TIMEOUT)
        ->and(TransferPolicy::DEFAULT_TOTAL_TIMEOUT)->toBe(30.0)
        ->and($transfer->allowUnsafeClient)->toBeFalse()
        ->and(TransferPolicy::DEFAULT_ALLOW_UNSAFE_CLIENT)->toBeFalse();
});

it('supports explicitly opting in to unsafe non-Guzzle clients immutably', function (): void {
    $default = TransferPolicy::default();
    $optedIn = $default->withAllowUnsafeClient(true);
    $optedOut = $optedIn->withAllowUnsafeClient(false);

    expect($default->allowUnsafeClient)->toBeFalse()
        ->and($optedIn->allowUnsafeClient)->toBeTrue()
        ->and($optedIn->maxResponseBytes)->toBe($default->maxResponseBytes)
        ->and($optedIn->connectTimeout)->toBe($default->connectTimeout)
        ->and($optedIn->totalTimeout)->toBe($default->totalTimeout)
        ->and($optedOut->allowUnsafeClient)->toBeFalse();
});

it('supports overriding the total request timeout', function (): void {
    $transfer = TransferPolicy::default()->withConnectTimeout(1.0)->withTotalTimeout(5.0);

    expect($transfer->totalTimeout)->toBe(5.0)
        ->and($transfer->connectTimeout)->toBe(1.0);
});

it('rejects a non-positive total timeout', function (): void {
    expect(fn () => new TransferPolicy(totalTimeout: 0.0))->toThrow(InvalidHttpPolicyException::class)
        ->and(fn () => new TransferPolicy(totalTimeout: -1.0))->toThrow(InvalidHttpPolicyException::class);
});

it('rejects a total timeout below the connect timeout', function (): void {
    expect(fn () => new TransferPolicy(connectTimeout: 20.0, totalTimeout: 10.0))->toThrow(InvalidHttpPolicyException::class)
        ->and(fn () => TransferPolicy::default()->withTotalTimeout(1.0))->toThrow(InvalidHttpPolicyException::class)
        ->and(fn () => TransferPolicy::default()->withConnectTimeout(40.0))->toThrow(InvalidHttpPolicyException::class);
});
