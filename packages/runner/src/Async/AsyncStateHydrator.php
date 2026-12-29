<?php

declare(strict_types=1);

namespace Alama\Arazzo\Runner\Async;

use Alama\Arazzo\Contracts\Clock\SystemClock;
use Alama\Arazzo\Contracts\Spec\Enum\StepStatus;
use Alama\Arazzo\Contracts\Spec\Step;
use Alama\Arazzo\Contracts\Spec\Workflow;
use Alama\Arazzo\Contracts\State\ExecutionState;
use Alama\Arazzo\Contracts\State\WorkflowContext;
use Alama\Arazzo\Runner\ExecutionStoreInterface;
use Alama\Arazzo\Runner\Policy\ExecutionPolicy;
use Psr\Clock\ClockInterface;

/**
 * Hydrates canonical {@see ExecutionState} snapshots from either persisted
 * {@see WorkflowContext} arrays or {@see ExecutionState} arrays while enforcing
 * persisted execution timeouts.
 *
 * @internal stays out of the advertised contract; not part of the public API surface
 */
final readonly class AsyncStateHydrator
{
    private ClockInterface $clock;

    public function __construct(
        private ExecutionStoreInterface $store,
        ?ClockInterface $clock = null,
    ) {
        $this->clock = $clock
            ?? ($store instanceof AsyncRunStore ? $store->getClock() : new SystemClock());
    }

    public function hydrate(
        WorkflowContext $context,
        Workflow $workflow,
        Step $step,
        ExecutionPolicy $policy,
    ): ExecutionState {
        $executionId = $context->getExecutionId();
        $persisted = $this->store->loadState($executionId);

        (new AsyncExecutionDeadline($this->store, $this->clock))->assertWithin(
            $executionId,
            $policy->executionTimeout(),
            startedAt: AsyncExecutionDeadline::extractStartedAt($persisted),
        );

        $state = $this->baseState($persisted, $context, $workflow, $policy);

        foreach ($context->getSteps() as $stepId => $result) {
            $state = $state->withStepResult($stepId, self::stepRecord($result));
        }

        $callStack = $context->getWorkflowCallStack()
            ?: ($state->workflowCallStack ?: [$workflow->workflowId]);
        $state = $state->restoreBudget(
            max($state->stepsSpent, $context->getStepsSpent()),
            $callStack,
        );

        foreach ($this->attemptsFrom($context) as $stepId => $attempts) {
            while ($state->attemptFor($stepId) < $attempts - 1) {
                $state = $state->withStepAttempt($stepId);
            }
        }

        $record = self::stepRecord($context->getSteps()[$step->stepId] ?? null);

        return $state->withStepResult($step->stepId, $record);
    }

    /**
     * @param  array<string, mixed>|null  $persisted
     */
    private function baseState(
        ?array $persisted,
        WorkflowContext $context,
        Workflow $workflow,
        ExecutionPolicy $policy,
    ): ExecutionState {
        if ($persisted === null) {
            return $this->freshState($context, $workflow, $policy);
        }

        $hydrated = $this->isExecutionStatePayload($persisted)
            ? ExecutionState::fromArray($this->normalizePayload($persisted, $context, $workflow, $policy))
            : $this->fromPersistedContext($persisted, $context, $workflow, $policy);

        foreach ($context->getWorkflows() as $wfId => $data) {
            $hydrated = $hydrated->withWorkflowData($wfId, $data);
        }

        $skipped = array_values(array_unique([
            ...$hydrated->getSkippedSteps(),
            ...$context->getSkippedSteps(),
        ]));

        return $hydrated->withSkippedSteps($skipped);
    }

    private function freshState(
        WorkflowContext $context,
        Workflow $workflow,
        ExecutionPolicy $policy,
    ): ExecutionState {
        $state = ExecutionState::start(
            $context->getExecutionId(),
            $context->getDefinitionId(),
            $workflow->workflowId,
            $context->getInputs(),
            maxSteps: $policy->maxSteps(),
            maxWorkflowDepth: $policy->maxWorkflowDepth(),
            components: $context->getComponents(),
        )->withSkippedSteps($context->getSkippedSteps());

        foreach ($context->getWorkflows() as $wfId => $data) {
            $state = $state->withWorkflowData($wfId, $data);
        }

        return $state;
    }

    /**
     * @param  array<string, mixed>  $persisted
     */
    private function fromPersistedContext(
        array $persisted,
        WorkflowContext $context,
        Workflow $workflow,
        ExecutionPolicy $policy,
    ): ExecutionState {
        $executionId = $context->getExecutionId();
        $saved = WorkflowContext::fromPersisted($persisted, $executionId);
        $definitionId = $context->getDefinitionId() !== '' ? $context->getDefinitionId() : $saved->getDefinitionId();
        $inputs = $context->getInputs() !== [] ? $context->getInputs() : $saved->getInputs();
        $components = $context->getComponents() !== [] ? $context->getComponents() : $saved->getComponents();
        $stack = $saved->getWorkflowCallStack() ?: [$workflow->workflowId];

        $state = ExecutionState::start(
            $executionId,
            $definitionId,
            $workflow->workflowId,
            $inputs,
            maxSteps: $policy->maxSteps(),
            maxWorkflowDepth: $policy->maxWorkflowDepth(),
            components: $components,
            stepsSpent: $saved->getStepsSpent(),
            workflowCallStack: $stack,
        )->withSkippedSteps($saved->getSkippedSteps());

        foreach ($saved->getWorkflows() as $wfId => $data) {
            $state = $state->withWorkflowData($wfId, $data);
        }

        return $this->hydrateSavedSteps($state, $saved);
    }

    private function hydrateSavedSteps(ExecutionState $state, WorkflowContext $saved): ExecutionState
    {
        foreach ($saved->getSteps() as $stepId => $rawRecord) {
            if (!is_array($rawRecord)) {
                continue;
            }

            $record = self::stepRecord($rawRecord);
            $state = $state->withStepResult((string) $stepId, $record);

            $retries = self::persistedRetries($record);
            while ($state->attemptFor((string) $stepId) < $retries) {
                $state = $state->withStepAttempt((string) $stepId);
            }
        }

        return $state;
    }

    /**
     * @param  array<string, mixed>  $persisted
     */
    private function isExecutionStatePayload(array $persisted): bool
    {
        return isset($persisted['stepResults'])
            || isset($persisted['stepAttempts'])
            || isset($persisted['executionId']);
    }

    /**
     * @param  array<string, mixed>  $persisted
     * @return array<string, mixed>
     */
    private function normalizePayload(
        array $persisted,
        WorkflowContext $context,
        Workflow $workflow,
        ExecutionPolicy $policy,
    ): array {
        $persisted['executionId'] = $context->getExecutionId();
        $persisted['definitionId'] = is_string($persisted['definitionId'] ?? null) && $persisted['definitionId'] !== ''
            ? $persisted['definitionId']
            : $context->getDefinitionId();
        $persisted['workflowId'] = $workflow->workflowId;
        $persisted['maxSteps'] = $policy->maxSteps();
        $persisted['maxWorkflowDepth'] = $policy->maxWorkflowDepth();

        if (!isset($persisted['stepResults']) && isset($persisted['steps']) && is_array($persisted['steps'])) {
            $stepResults = [];
            foreach ($persisted['steps'] as $stepId => $rawRecord) {
                if (is_string($stepId) && is_array($rawRecord)) {
                    $stepResults[$stepId] = self::stepRecord($rawRecord);
                }
            }
            $persisted['stepResults'] = $stepResults;
        }

        return $persisted;
    }

    /**
     * @param  array<string, mixed>  $record
     */
    private static function persistedRetries(array $record): int
    {
        $attempt = $record['attempts'] ?? null;
        if (!is_scalar($attempt)) {
            return 0;
        }

        $count = (int) $attempt;
        if ($count <= 0) {
            return 0;
        }

        $status = $record['status'] ?? null;
        $statusValue = $status instanceof StepStatus ? $status->value : (is_string($status) ? $status : null);

        if ($statusValue === StepStatus::Failed->value || $statusValue === StepStatus::Retrying->value) {
            return $count;
        }

        return max(0, $count - 1);
    }

    /**
     * @return array<string, int>
     */
    private function attemptsFrom(WorkflowContext $context): array
    {
        $attempts = [];
        foreach ($context->getSteps() as $id => $step) {
            $attempt = self::stepRecord($step)['attempts'] ?? null;
            $attempts[$id] = is_scalar($attempt) ? (int) $attempt : 0;
        }

        return $attempts;
    }

    /**
     * @return array<string, mixed>
     */
    private static function stepRecord(mixed $record): array
    {
        if (!is_array($record)) {
            return [];
        }

        return array_filter($record, static fn (mixed $key): bool => is_string($key), ARRAY_FILTER_USE_KEY);
    }
}
