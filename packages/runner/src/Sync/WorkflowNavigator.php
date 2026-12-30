<?php

declare(strict_types=1);

namespace Alama\Arazzo\Runner\Sync;

use Alama\Arazzo\Contracts\Dependency\DependencyGraph;
use Alama\Arazzo\Contracts\Spec\Action\FailureAction;
use Alama\Arazzo\Contracts\Spec\Action\SuccessAction;
use Alama\Arazzo\Contracts\Spec\ArazzoDocument;
use Alama\Arazzo\Contracts\Spec\Enum\StepStatus;
use Alama\Arazzo\Contracts\Spec\Reusable;
use Alama\Arazzo\Contracts\Spec\Step;
use Alama\Arazzo\Contracts\Spec\Workflow;
use Alama\Arazzo\Contracts\State\ExecutionState;
use Alama\Arazzo\Runner\Exceptions\GotoTargetNotFoundException;
use Alama\Arazzo\Runner\Exceptions\StepBudgetExceededException;
use Alama\Arazzo\Runner\Exceptions\WorkflowCycleException;
use Alama\Arazzo\Runner\Exceptions\WorkflowDepthExceededException;

/**
 * Pure graph navigation, action resolution, and workflow-entry checks for
 * {@see WorkflowEngine}.
 *
 * @internal stays out of the advertised contract; not part of the public API surface
 */
final class WorkflowNavigator
{
    /**
     * @return array<SuccessAction|FailureAction>
     */
    public function resolveActions(ArazzoDocument $document, Workflow $workflow, Step $step, bool $criteriaMet): array
    {
        $type = $criteriaMet ? 'successActions' : 'failureActions';

        return array_map(
            fn (SuccessAction|FailureAction|Reusable $action): SuccessAction|FailureAction => $this->resolveAction($document, $action, $type),
            $step->effectiveActions($criteriaMet, $workflow),
        );
    }

    public function assertTargetExists(ArazzoDocument $document, string $workflowId, string $stepId): void
    {
        $workflow = $document->findWorkflow($workflowId);
        if ($workflow !== null && $workflow->findStep($stepId) !== null) {
            return;
        }

        throw GotoTargetNotFoundException::unknownStep($stepId, $workflowId);
    }

    public function assertCanEnter(ExecutionState $state, string $workflowId): void
    {
        self::assertWorkflowEntry($state->workflowCallStack, $state->maxWorkflowDepth, $workflowId);
    }

    /**
     * @param  list<string>  $callStack
     */
    public static function assertWorkflowEntry(array $callStack, int $maxDepth, string $workflowId): void
    {
        if (in_array($workflowId, $callStack, true)) {
            throw WorkflowCycleException::detected($workflowId);
        }
        if (count($callStack) >= $maxDepth) {
            throw WorkflowDepthExceededException::exceeded($maxDepth);
        }
    }

    public static function assertStepBudget(int $stepsSpent, int $maxSteps, string $executionId): void
    {
        if ($stepsSpent >= $maxSteps) {
            throw StepBudgetExceededException::exceeded($executionId, $maxSteps);
        }
    }

    /**
     * @return list<string>
     */
    public function stepsBetween(Workflow $workflow, ?string $source, ?string $target): array
    {
        if ($source === null || $target === null || $source === $target) {
            return [];
        }

        $order = (new DependencyGraph($workflow->steps->all()))->getTopologicalOrder();
        $sourceIndex = array_search($source, $order, true);
        $targetIndex = array_search($target, $order, true);

        // Only forward jumps (target after source) skip the steps in between.
        if (!is_int($sourceIndex) || !is_int($targetIndex) || $targetIndex <= $sourceIndex) {
            return [];
        }

        return array_values(array_slice($order, $sourceIndex + 1, $targetIndex - $sourceIndex - 1));
    }

    /**
     * On a backward (or self) goto within the same workflow, drops prior results,
     * retry attempts, and skipped markers for the target step and every step
     * downstream of it while preserving pre-target state and monotonic stepsSpent.
     */
    public function resetBackwardTarget(
        Workflow $workflow,
        ExecutionState $state,
        string $sourceStepId,
        string $targetStepId,
    ): ExecutionState {
        $order = (new DependencyGraph($workflow->steps->all()))->getTopologicalOrder();
        $sourceIndex = array_search($sourceStepId, $order, true);
        $targetIndex = array_search($targetStepId, $order, true);

        if (!is_int($sourceIndex) || !is_int($targetIndex) || $targetIndex > $sourceIndex) {
            return $state;
        }

        $resetIds = array_slice($order, $targetIndex);
        $stepResults = $state->stepResults;
        $stepAttempts = $state->stepAttempts;

        foreach ($resetIds as $stepId) {
            unset($stepResults[$stepId], $stepAttempts[$stepId]);
        }

        $skipped = array_values(array_filter(
            $state->skippedSteps,
            static fn (string $stepId): bool => !in_array($stepId, $resetIds, true),
        ));

        return ExecutionState::fromArray([
            ...$state->toArray(),
            'stepResults' => $stepResults,
            'stepAttempts' => $stepAttempts,
            'skippedSteps' => $skipped,
        ]);
    }

    public function nextRunnable(Workflow $workflow, ExecutionState $state, string $completed): ?string
    {
        $graph = new DependencyGraph($workflow->steps->all());

        foreach ($graph->getTopologicalOrder() as $candidateId) {
            if ($candidateId === $completed || $this->hasCompletedResult($state, $candidateId)) {
                continue;
            }
            if (in_array($candidateId, $state->getSkippedSteps(), true)) {
                continue;
            }
            if ($this->dependenciesSatisfied($graph, $candidateId, $state)) {
                return $candidateId;
            }
        }

        return null;
    }

    private function dependenciesSatisfied(DependencyGraph $graph, string $candidateId, ExecutionState $state): bool
    {
        foreach ($graph->getEffectiveDependencies($candidateId) as $dependency) {
            if (!$this->hasCompletedResult($state, $dependency)) {
                return false;
            }
        }

        return true;
    }

    private function hasCompletedResult(ExecutionState $state, string $stepId): bool
    {
        if (!isset($state->stepResults[$stepId])) {
            return false;
        }

        $record = $state->stepResults[$stepId];
        $status = is_array($record) ? ($record['status'] ?? null) : null;

        return $status !== StepStatus::Pending && $status !== StepStatus::Pending->value;
    }

    private function resolveAction(
        ArazzoDocument $document,
        SuccessAction|FailureAction|Reusable $action,
        string $type,
    ): SuccessAction|FailureAction {
        if (!$action instanceof Reusable) {
            return $action;
        }

        $prefix = "\$components.{$type}.";
        if (!str_starts_with($action->reference, $prefix)) {
            throw GotoTargetNotFoundException::wrongReusableTarget($action->reference, $type);
        }

        $name = substr($action->reference, strlen($prefix));
        $resolved = $type === 'successActions'
            ? $document->components->findSuccessAction($name)
            : $document->components->findFailureAction($name);

        if ($resolved === null) {
            throw GotoTargetNotFoundException::unresolvableReusable($action->reference);
        }

        return $resolved;
    }
}
