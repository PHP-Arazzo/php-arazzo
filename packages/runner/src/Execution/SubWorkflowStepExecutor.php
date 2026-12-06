<?php

declare(strict_types=1);

namespace Alama\Arazzo\Runner\Execution;

use Alama\Arazzo\Contracts\Data\EvaluationContext;
use Alama\Arazzo\Contracts\Interfaces\ExpressionInterface;
use Alama\Arazzo\Contracts\Interfaces\OperationExecutorPluginInterface;
use Alama\Arazzo\Contracts\Spec\ArazzoDocument;
use Alama\Arazzo\Contracts\Spec\Step;
use Alama\Arazzo\Contracts\Spec\StepExecutionOutcome;
use Alama\Arazzo\Contracts\State\WorkflowContext;
use Alama\Arazzo\Engine\Exceptions\ExecutionException;
use Alama\Arazzo\Engine\Execution\ReusableParameterResolver;
use Alama\Arazzo\Runner\Sync\WorkflowExecutor;
use Alama\Arazzo\Runner\Sync\WorkflowNavigator;

/**
 * Executes steps that target a nested workflow via workflowId. The child
 * workflow runs in its own child context; its outputs are surfaced as the
 * step's outputs so parent expressions like {$steps.s.outputs.x} resolve.
 *
 * @internal stays out of the advertised contract; not part of the public API surface
 */
final class SubWorkflowStepExecutor implements OperationExecutorPluginInterface
{
    public function __construct(
        private WorkflowExecutor $executor,
        private ExpressionInterface $expression,
    ) {}

    public function protocol(): string
    {
        return 'sub-workflow';
    }

    public function isFallback(): bool
    {
        return false;
    }

    public function supports(Step $step, ArazzoDocument $document): bool
    {
        return $step->isSubWorkflow();
    }

    public function preflight(Step $step, ArazzoDocument $document): void
    {
        $workflowId = (string) $step->target->workflowId;
        if ($workflowId === '' || $document->findWorkflow($workflowId) === null) {
            throw ExecutionException::subWorkflowNotFound($workflowId);
        }
    }

    public function execute(Step $step, WorkflowContext $context, ArazzoDocument $document, string $executionId): StepExecutionOutcome
    {
        $target = $document->findWorkflow($step->target->workflowId);

        if ($target === null) {
            throw ExecutionException::subWorkflowNotFound((string) $step->target->workflowId);
        }

        $parent = $context->withBudget($context->getStepsSpent());
        $policy = $this->executor->policy();
        WorkflowNavigator::assertWorkflowEntry($parent->getWorkflowCallStack(), $policy->maxWorkflowDepth(), $target->workflowId);
        WorkflowNavigator::assertStepBudget($parent->getStepsSpent(), $policy->maxSteps(), $executionId);

        $evaluationContext = new EvaluationContext($parent, $step, $document);

        $bound = [];
        $parameters = (new ReusableParameterResolver())->resolve($step->io->parameters, $document);

        foreach ($parameters as $parameter) {
            $bound[$parameter->name] = $this->expression->resolveValue($parameter->value, $evaluationContext);
        }

        $child = WorkflowContext::forChildInvocation($parent, $target, $bound);
        $result = $this->executor->execute($target, $document, $bound, $child);
        $succeeded = $result->isSucceeded();
        $childStepsSpent = max(0, $result->stepsSpent - $context->getStepsSpent());

        // A completed sub-workflow has no HTTP semantics; 200 marks child success
        // and 500 with failureCategory 'subworkflow' propagates child failure.
        return StepExecutionOutcome::resolved(
            statusCode: $succeeded ? 200 : 500,
            outputs: $result->outputs,
            responseBody: [],
            inputs: $bound,
            request: [
                'method' => 'WORKFLOW',
                'url' => '#workflows/'.$target->workflowId,
            ],
            failureCategory: $succeeded ? null : 'subworkflow',
        )->withStepsSpent($childStepsSpent);
    }
}
