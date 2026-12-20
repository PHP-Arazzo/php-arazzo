<?php

declare(strict_types=1);

namespace Alama\Arazzo\Runner\Sync;

use Alama\Arazzo\Runner\Exceptions\ExecutionTimeoutException;
use Alama\Arazzo\Runner\Execution\Data\Transition;
use Alama\Arazzo\Runner\Execution\RetrySleeper;
use Psr\Clock\ClockInterface;

/**
 * Tracks cumulative synchronous execution wall-clock deadlines and performs
 * deadline-checked retry backoff waits.
 *
 * @internal stays out of the advertised contract; not part of the public API surface
 */
final class ExecutionDeadline
{
    private ?float $runStartedAt = null;

    public function __construct(
        private readonly ClockInterface $clock,
        private readonly RetrySleeper $sleeper,
    ) {}

    /**
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    public function run(callable $callback): mixed
    {
        $previousStart = $this->runStartedAt;
        $this->runStartedAt ??= $this->currentTimestamp();

        try {
            return $callback();
        } finally {
            $this->runStartedAt = $previousStart;
        }
    }

    public function assertWithin(string $executionId, ?float $timeoutSeconds, float $additionalDelay = 0.0): void
    {
        if ($timeoutSeconds === null || $this->runStartedAt === null) {
            return;
        }

        $elapsed = ($this->currentTimestamp() - $this->runStartedAt) + $additionalDelay;
        if ($elapsed > $timeoutSeconds) {
            throw ExecutionTimeoutException::exceeded($executionId, $timeoutSeconds, $elapsed);
        }
    }

    public function waitForRetry(string $executionId, Transition $transition, ?float $timeoutSeconds): void
    {
        if (!$transition->isRetry() || $transition->delaySeconds <= 0) {
            return;
        }

        $delaySeconds = (float) $transition->delaySeconds;
        $this->assertWithin($executionId, $timeoutSeconds, $delaySeconds);
        $this->sleeper->sleep($delaySeconds);
    }

    private function currentTimestamp(): float
    {
        return (float) $this->clock->now()->format('U.u');
    }
}
