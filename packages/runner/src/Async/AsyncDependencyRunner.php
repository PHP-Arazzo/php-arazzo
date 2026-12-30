<?php

declare(strict_types=1);

namespace Alama\Arazzo\Runner\Async;

use Alama\Arazzo\Contracts\Spec\ArazzoDocument;
use Alama\Arazzo\Contracts\Spec\Workflow;
use Alama\Arazzo\Contracts\State\WorkflowContext;
use Alama\Arazzo\Runner\Exceptions\ExecutionTimeoutException;
use Alama\Arazzo\Runner\Exceptions\UnknownWorkflowException;
use Alama\Arazzo\Runner\Execution\Data\AsyncConfig;
use Alama\Arazzo\Runner\Sync\WorkflowDependencyResolver;
use Throwable;

/**
 * Executes workflow-level `dependsOn` prerequisites in topological order
 * before an async workflow dispatches its own steps, propagating outputs,
 * step budgets, and cumulative wall-clock deadlines.
 *
 * @internal stays out of the advertised contract; not part of the public API surface
 */
final readonly class AsyncDependencyRunner
{
    public function __construct(
        private AsyncExecutionGraphAssembler $assembler,
        private AsyncConfig $config,
        private AsyncExecutionDeadline $deadline,
    ) {}

    public function runPrerequisites(
        ArazzoDocument $document,
        Workflow $workflow,
        WorkflowContext $context,
        float $startedAt,
    ): ?WorkflowContext {
        $order = (new WorkflowDependencyResolver($document->workflows))->orderFor($workflow->workflowId);
        if ($order === []) {
            return $context;
        }

        $executionId = $context->getExecutionId();
        $timeout = $this->config->options->policy->executionTimeout();

        foreach ($order as $depId) {
            $dep = $document->findWorkflow($depId) ?? throw UnknownWorkflowException::forId($depId);
            $context = $this->executeDependency($document, $workflow, $dep, $context, $startedAt);
            if ($context === null) {
                return null;
            }
        }

        $this->deadline->failIfExceeded($executionId, $workflow->workflowId, $timeout, startedAt: $startedAt);

        return $context;
    }

    private function executeDependency(
        ArazzoDocument $document,
        Workflow $target,
        Workflow $dep,
        WorkflowContext $context,
        float $startedAt,
    ): ?WorkflowContext {
        $executionId = $context->getExecutionId();
        $policy = $this->config->options->policy;
        $timeout = $policy->executionTimeout();

        $this->deadline->failIfExceeded($executionId, $target->workflowId, $timeout, startedAt: $startedAt);

        $remaining = $timeout !== null
            ? max(0.000001, $timeout - ($this->deadline->nowTimestamp() - $startedAt))
            : null;

        $depPolicy = $policy->withPreflight(false)->withExecutionTimeout($remaining);
        $depContext = new WorkflowContext(
            definitionId: $context->getDefinitionId(),
            inputs: [],
            steps: [],
            components: $context->getComponents(),
            workflowId: $dep->workflowId,
            executionId: $executionId,
            workflows: $context->getWorkflows(),
            stepsSpent: $context->getStepsSpent(),
            workflowCallStack: [$target->workflowId],
        );

        try {
            $result = $this->assembler
                ->buildDependencyExecutor($depPolicy)
                ->execute($dep, $document, ['__executionId' => $executionId], $depContext);
        } catch (ExecutionTimeoutException) {
            $this->deadline->markFailed($executionId);

            throw ExecutionTimeoutException::exceeded(
                $executionId,
                $timeout ?? 0.0,
                $this->deadline->nowTimestamp() - $startedAt,
            );
        } catch (Throwable $exception) {
            $this->deadline->markFailed($executionId);

            throw $exception;
        }

        $updated = $context
            ->withWorkflowData($dep->workflowId, ['outputs' => $result->outputs])
            ->withBudget($result->stepsSpent, [$target->workflowId]);

        if (!$result->isSucceeded()) {
            $this->deadline->failDependency($executionId, $target->workflowId, $dep->workflowId);

            return null;
        }

        return $updated;
    }
}
