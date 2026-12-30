<?php

declare(strict_types=1);

namespace Alama\Arazzo\Cli\Console\Cli;

use Alama\Arazzo\Contracts\Clock\SystemClock;
use Alama\Arazzo\Contracts\Spec\Enum\ExecutionStatus;
use Alama\Arazzo\Contracts\Spec\PendingCorrelation;
use Alama\Arazzo\Runner\ExecutionStoreInterface;
use Alama\Arazzo\Runtime\State\Interfaces\StateStoreInterface;
use DateTimeImmutable;
use DateTimeInterface;
use Psr\Clock\ClockInterface;

/**
 * CLI execution store combining a file-backed {@see StateStoreInterface}
 * for resumable hot state with in-process run status and correlation tracking.
 *
 * @internal stays out of the advertised contract; not part of the public API surface
 */
final class CliExecutionStore implements ExecutionStoreInterface
{
    /** @var array<string, ExecutionStatus> */
    private array $statuses = [];

    /** @var array<string, PendingCorrelation> */
    private array $correlations = [];

    public function __construct(
        private readonly StateStoreInterface $stateStore,
        private readonly ClockInterface $clock = new SystemClock(),
    ) {}

    public function saveState(string $executionId, array $state, ?int $ttlSeconds = null): void
    {
        $this->stateStore->save($executionId, $state, $ttlSeconds);
    }

    public function loadState(string $executionId): ?array
    {
        return $this->stateStore->load($executionId);
    }

    public function deleteState(string $executionId): void
    {
        $this->stateStore->delete($executionId);
        $this->stateStore->delete(self::statusKey($executionId));
        unset($this->statuses[$executionId]);
    }

    public function markStarted(string $executionId, string $definitionId, string $workflowId): void
    {
        $this->statuses[$executionId] = ExecutionStatus::Running;
        $this->stateStore->save(self::statusKey($executionId), [
            'status' => ExecutionStatus::Running->value,
            'definitionId' => $definitionId,
            'workflowId' => $workflowId,
        ]);
    }

    public function markCompleted(string $executionId, ExecutionStatus $status): void
    {
        $this->statuses[$executionId] = $status;
        $this->stateStore->save(self::statusKey($executionId), [
            'status' => $status->value,
        ]);
    }

    public function saveCorrelation(
        string $correlationId,
        string $executionId,
        string $stepId,
        string $channelPath,
        ?int $timeoutSeconds = null,
    ): void {
        $expiresAt = $timeoutSeconds !== null
            ? $this->clock->now()->modify("+{$timeoutSeconds} seconds")
            : null;

        $correlation = new PendingCorrelation(
            correlationId: $correlationId,
            executionId: $executionId,
            stepId: $stepId,
            channelPath: $channelPath,
            expiresAt: $expiresAt,
        );

        $this->correlations[$correlationId] = $correlation;
        $this->stateStore->save(self::correlationKey($correlationId), [
            'correlationId' => $correlationId,
            'executionId' => $executionId,
            'stepId' => $stepId,
            'channelPath' => $channelPath,
            'expiresAt' => $expiresAt?->format(DateTimeInterface::ATOM),
        ], $timeoutSeconds);
        $this->addExecutionCorrelation($executionId, $correlationId);
    }

    public function findCorrelation(string $correlationId): ?PendingCorrelation
    {
        if (isset($this->correlations[$correlationId])) {
            return $this->correlations[$correlationId];
        }

        $persisted = $this->stateStore->load(self::correlationKey($correlationId));
        if ($persisted === null) {
            return null;
        }

        $hydrated = self::hydrateCorrelation($persisted);
        if ($hydrated !== null) {
            $this->correlations[$correlationId] = $hydrated;
        }

        return $hydrated;
    }

    public function consumeCorrelation(string $correlationId): void
    {
        $existing = $this->findCorrelation($correlationId);
        unset($this->correlations[$correlationId]);
        $this->stateStore->delete(self::correlationKey($correlationId));

        if ($existing !== null) {
            $this->removeExecutionCorrelation($existing->executionId, $correlationId);
        }
    }

    public function hasPendingCorrelations(string $executionId): bool
    {
        foreach ($this->correlations as $correlation) {
            if ($correlation->executionId === $executionId) {
                return true;
            }
        }

        $ids = $this->loadExecutionCorrelationIds($executionId);
        foreach ($ids as $correlationId) {
            if ($this->findCorrelation($correlationId) !== null) {
                return true;
            }
        }

        return false;
    }

    public function statusOf(string $executionId): ?ExecutionStatus
    {
        if (isset($this->statuses[$executionId])) {
            return $this->statuses[$executionId];
        }

        $persisted = $this->stateStore->load(self::statusKey($executionId));
        $rawStatus = is_array($persisted) ? ($persisted['status'] ?? null) : null;
        if (!is_string($rawStatus)) {
            return null;
        }

        $status = ExecutionStatus::tryFrom($rawStatus);
        if ($status !== null) {
            $this->statuses[$executionId] = $status;
        }

        return $status;
    }

    private static function statusKey(string $executionId): string
    {
        return "cli_status:{$executionId}";
    }

    private static function correlationKey(string $correlationId): string
    {
        return "cli_corr:{$correlationId}";
    }

    private static function executionCorrelationsKey(string $executionId): string
    {
        return "cli_exec_corrs:{$executionId}";
    }

    /**
     * @param  array<string, mixed>  $persisted
     */
    private static function hydrateCorrelation(array $persisted): ?PendingCorrelation
    {
        $correlationId = $persisted['correlationId'] ?? null;
        $executionId = $persisted['executionId'] ?? null;
        $stepId = $persisted['stepId'] ?? null;
        $channelPath = $persisted['channelPath'] ?? null;

        if (!is_string($correlationId) || !is_string($executionId) || !is_string($stepId) || !is_string($channelPath)) {
            return null;
        }

        $rawExpiresAt = $persisted['expiresAt'] ?? null;
        $expiresAt = is_string($rawExpiresAt) ? new DateTimeImmutable($rawExpiresAt) : null;

        return new PendingCorrelation(
            correlationId: $correlationId,
            executionId: $executionId,
            stepId: $stepId,
            channelPath: $channelPath,
            expiresAt: $expiresAt,
        );
    }

    /**
     * @return list<string>
     */
    private function loadExecutionCorrelationIds(string $executionId): array
    {
        $persisted = $this->stateStore->load(self::executionCorrelationsKey($executionId));
        $rawIds = is_array($persisted) ? ($persisted['ids'] ?? null) : null;
        if (!is_array($rawIds)) {
            return [];
        }

        return array_values(array_filter($rawIds, 'is_string'));
    }

    private function addExecutionCorrelation(string $executionId, string $correlationId): void
    {
        $ids = $this->loadExecutionCorrelationIds($executionId);
        if (!in_array($correlationId, $ids, true)) {
            $ids[] = $correlationId;
            $this->stateStore->save(self::executionCorrelationsKey($executionId), ['ids' => $ids]);
        }
    }

    private function removeExecutionCorrelation(string $executionId, string $correlationId): void
    {
        $ids = array_values(array_filter(
            $this->loadExecutionCorrelationIds($executionId),
            static fn (string $id): bool => $id !== $correlationId,
        ));

        if ($ids === []) {
            $this->stateStore->delete(self::executionCorrelationsKey($executionId));

            return;
        }

        $this->stateStore->save(self::executionCorrelationsKey($executionId), ['ids' => $ids]);
    }
}
