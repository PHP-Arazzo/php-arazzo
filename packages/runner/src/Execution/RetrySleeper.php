<?php

declare(strict_types=1);

namespace Alama\Arazzo\Runner\Execution;

/**
 * Sleeps between synchronous step retry attempts.
 *
 * Defaults to real wall-clock waiting via {@see usleep()}. Subclass in tests
 * to record retry delays without blocking wall-clock time.
 */
class RetrySleeper
{
    public function sleep(float $seconds): void
    {
        if ($seconds <= 0.0) {
            return;
        }

        usleep(max(1, (int) round($seconds * 1_000_000.0)));
    }
}
