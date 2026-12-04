<?php

declare(strict_types=1);

namespace Alama\Arazzo\Runner\Sync;

use Alama\Arazzo\Contracts\Interfaces\DocumentInterface;
use Alama\Arazzo\Contracts\Interfaces\ExpressionInterface;
use Alama\Arazzo\Runner\Execution\Data\RunnerOptions;
use Alama\Arazzo\Runner\Execution\SubWorkflowStepExecutor;
use Alama\Arazzo\Runner\Preflight\Preflight;
use Alama\Arazzo\Runner\Registries\OperationExecutorRegistry;

/**
 * Assembles the synchronous runner execution graph.
 *
 * @internal stays out of the advertised contract; not part of the public API surface
 */
final class ExecutionGraphFactory
{
    public function __construct(
        private readonly DocumentInterface $document,
        private readonly ExpressionInterface $expression,
        private readonly RunnerOptions $options = new RunnerOptions(),
    ) {}

    public function createExecutorRegistry(?OperationExecutorRegistry $executors = null): OperationExecutorRegistry
    {
        return $this->assemble($executors)['registry'];
    }

    public function createWorkflowExecutor(?OperationExecutorRegistry $executors = null): WorkflowExecutor
    {
        return $this->assemble($executors)['executor'];
    }

    /**
     * @return array{executor: WorkflowExecutor, registry: OperationExecutorRegistry}
     */
    private function assemble(?OperationExecutorRegistry $executors): array
    {
        $base = $executors ?? OperationExecutorRegistry::create();
        $graphRegistry = $base->snapshot($this->options->executors);

        $stepExecutor = new StepExecutor(
            expression: $this->expression,
            executors: $graphRegistry,
            policy: $this->options->policy,
        );

        $preflight = $this->options->policy->preflight && $this->options->executors !== []
            ? new Preflight($graphRegistry)
            : null;

        $workflowEngine = new WorkflowEngine(
            $this->expression,
            maxRetryAttempts: $this->options->policy->retryPolicy,
        );

        $workflowExecutor = new WorkflowExecutor(
            stepExecutor: $stepExecutor,
            workflowEngine: $workflowEngine,
            events: $this->options->observability,
            preflight: $preflight,
            document: $this->options->policy->preflight ? $this->document : null,
        );

        // Attach the runner-intrinsic SubWorkflowStepExecutor so nested workflow
        // steps are always handled first without being shadowed by external plugins.
        $graphRegistry->setSubWorkflow(new SubWorkflowStepExecutor($workflowExecutor, $this->expression));

        return [
            'executor' => $workflowExecutor,
            'registry' => $graphRegistry,
        ];
    }
}
