<?php

declare(strict_types=1);

namespace Alama\Arazzo\Runner\Async;

use Alama\Arazzo\Contracts\Spec\Enum\ExecutionStatus;
use Alama\Arazzo\Runner\Events\RunFailedEvent;
use Alama\Arazzo\Runner\Exceptions\ExecutionError;
use Alama\Arazzo\Runner\Exceptions\ExecutionTimeoutException;
use Alama\Arazzo\Runner\ExecutionStoreInterface;
use Alama\Arazzo\Runner\Sync\ExecutionDeadline;
use Psr\Clock\ClockInterface;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Log\LoggerInterface;

/**
 * Enforces persisted cumulative wall-clock deadlines for async executions,
 * mirroring {@see ExecutionDeadline}.
 *
 * @internal stays out of the advertised contract; not part of the public API surface
 */
final readonly class AsyncExecutionDeadline
{
    public const string STARTED_AT_KEY = 'startedAt';

    public function __construct(
        private ExecutionStoreInterface $store,
        private ClockInterface $clock,
        private ?EventDispatcherInterface $events = null,
        private ?LoggerInterface $logger = null,
    ) {}

    /**
     * @param  array<string, mixed>|null  $persisted
     */
    public static function extractStartedAt(?array $persisted): ?float
    {
        if ($persisted === null) {
            return null;
        }

        $value = $persisted[self::STARTED_AT_KEY] ?? null;

        return is_int($value) || is_float($value) ? (float) $value : null;
    }

    public function nowTimestamp(): float
    {
        return (float) $this->clock->now()->format('U.u');
    }

    public function assertWithin(
        string $executionId,
        ?float $timeout,
        float $extraDelay = 0.0,
        ?float $startedAt = null,
    ): void {
        if ($timeout === null) {
            return;
        }

        $origin = $startedAt ?? self::extractStartedAt($this->store->loadState($executionId));
        if ($origin === null) {
            return;
        }

        $elapsed = ($this->nowTimestamp() - $origin) + $extraDelay;
        if ($elapsed > $timeout) {
            $this->store->markCompleted($executionId, ExecutionStatus::Failed);

            throw ExecutionTimeoutException::exceeded($executionId, $timeout, $elapsed);
        }
    }

    public function failIfExceeded(
        string $executionId,
        string $workflowId,
        ?float $timeout,
        float $extraDelay = 0.0,
        ?float $startedAt = null,
    ): void {
        try {
            $this->assertWithin($executionId, $timeout, $extraDelay, $startedAt);
        } catch (ExecutionTimeoutException $exception) {
            $this->logger?->error('Workflow execution timed out.', [
                'executionId' => $executionId,
                'workflowId' => $workflowId,
                'category' => 'transport',
                'exception' => $exception::class,
                'message' => $exception->getMessage(),
            ]);
            $this->events?->dispatch(new RunFailedEvent(
                $executionId,
                $workflowId,
                $exception,
                $this->clock->now(),
                'transport',
            ));

            throw $exception;
        }
    }

    public function markFailed(string $executionId): void
    {
        $this->store->markCompleted($executionId, ExecutionStatus::Failed);
    }

    public function failDependency(string $executionId, string $workflowId, string $depId): void
    {
        $this->store->markCompleted($executionId, ExecutionStatus::Failed);
        $this->logger?->error('Workflow dependency failed.', [
            'executionId' => $executionId,
            'workflowId' => $workflowId,
            'dependencyId' => $depId,
        ]);
        $this->events?->dispatch(new RunFailedEvent(
            $executionId,
            $workflowId,
            ExecutionError::dependencyFailed($depId),
            $this->clock->now(),
            'execution',
        ));
    }

    /**
     * @param  array<string, mixed>  $state
     * @return array<string, mixed>
     */
    public function withPreservedStart(string $executionId, array $state): array
    {
        if (array_key_exists(self::STARTED_AT_KEY, $state)) {
            return $state;
        }

        $startedAt = self::extractStartedAt($this->store->loadState($executionId));
        if ($startedAt !== null) {
            $state[self::STARTED_AT_KEY] = $startedAt;
        }

        return $state;
    }
}
