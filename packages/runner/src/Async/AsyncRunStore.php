<?php

declare(strict_types=1);

namespace Alama\Arazzo\Runner\Async;

use Alama\Arazzo\Contracts\Spec\Enum\ExecutionStatus;
use Alama\Arazzo\Contracts\Spec\PendingCorrelation;
use Alama\Arazzo\Runner\ExecutionStoreInterface;
use Psr\Clock\ClockInterface;

/**
 * Decorates an {@see ExecutionStoreInterface} for async runs so persisted run
 * timing metadata survives worker state writes and workers inherit the
 * runner's configured PSR-20 clock.
 *
 * @internal stays out of the advertised contract; not part of the public API surface
 */
final readonly class AsyncRunStore implements ExecutionStoreInterface
{
    public function __construct(
        private ExecutionStoreInterface $inner,
        private ClockInterface $clock,
    ) {}

    public function getClock(): ClockInterface
    {
        return $this->clock;
    }

    /**
     * @param  array<string, mixed>  $state
     */
    public function saveState(string $executionId, array $state, ?int $ttlSeconds = null): void
    {
        if (!array_key_exists(AsyncExecutionDeadline::STARTED_AT_KEY, $state)) {
            $existing = $this->inner->loadState($executionId);
            if ($existing !== null && array_key_exists(AsyncExecutionDeadline::STARTED_AT_KEY, $existing)) {
                $state[AsyncExecutionDeadline::STARTED_AT_KEY] = $existing[AsyncExecutionDeadline::STARTED_AT_KEY];
            }
        }

        $this->inner->saveState($executionId, $state, $ttlSeconds);
    }

    /**
     * @return array<string, mixed>|null
     */
    public function loadState(string $executionId): ?array
    {
        return $this->inner->loadState($executionId);
    }

    public function deleteState(string $executionId): void
    {
        $this->inner->deleteState($executionId);
    }

    public function markStarted(string $executionId, string $definitionId, string $workflowId): void
    {
        $this->inner->markStarted($executionId, $definitionId, $workflowId);
    }

    public function markCompleted(string $executionId, ExecutionStatus $status): void
    {
        $this->inner->markCompleted($executionId, $status);
    }

    public function saveCorrelation(
        string $correlationId,
        string $executionId,
        string $stepId,
        string $channelPath,
        ?int $timeoutSeconds = null,
    ): void {
        $this->inner->saveCorrelation($correlationId, $executionId, $stepId, $channelPath, $timeoutSeconds);
    }

    public function findCorrelation(string $correlationId): ?PendingCorrelation
    {
        return $this->inner->findCorrelation($correlationId);
    }

    public function consumeCorrelation(string $correlationId): void
    {
        $this->inner->consumeCorrelation($correlationId);
    }

    public function hasPendingCorrelations(string $executionId): bool
    {
        return $this->inner->hasPendingCorrelations($executionId);
    }
}
