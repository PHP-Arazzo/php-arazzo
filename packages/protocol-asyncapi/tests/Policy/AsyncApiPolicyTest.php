<?php

declare(strict_types=1);

namespace Alama\Arazzo\Tests\Protocol\AsyncApi\Policy;

use Alama\Arazzo\Protocol\AsyncApi\Exceptions\InvalidAsyncApiPolicyException;
use Alama\Arazzo\Protocol\AsyncApi\Policy\AsyncApiPolicy;

it('provides immutable defaults and fluent withers', function (): void {
    $default = AsyncApiPolicy::default();

    expect(AsyncApiPolicy::DEFAULT_RECEIVE_TIMEOUT_MS)->toBe(30_000)
        ->and($default->receiveTimeoutMs)->toBe(30_000)
        ->and($default->allowBlocking)->toBeTrue();

    $custom = $default
        ->withDefaultReceiveTimeoutMs(5_000)
        ->withAllowBlockingReceive(false);

    expect($default->receiveTimeoutMs)->toBe(30_000)
        ->and($default->allowBlocking)->toBeTrue()
        ->and($custom->receiveTimeoutMs)->toBe(5_000)
        ->and($custom->allowBlocking)->toBeFalse();
});

it('rejects non-positive receive timeouts', function (int $timeoutMs): void {
    expect(fn () => new AsyncApiPolicy($timeoutMs))
        ->toThrow(InvalidAsyncApiPolicyException::class);
})->with([0, -1, -500]);
