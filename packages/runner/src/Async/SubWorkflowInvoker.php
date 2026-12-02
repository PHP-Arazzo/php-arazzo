<?php

declare(strict_types=1);

namespace Alama\Arazzo\Runner\Async;

use Alama\Arazzo\Contracts\Data\EvaluationContext;
use Alama\Arazzo\Contracts\Interfaces\ExpressionInterface;
use Alama\Arazzo\Contracts\Spec\Action\SubWorkflowFailureAction;
use Alama\Arazzo\Contracts\Spec\Action\SubWorkflowSuccessAction;
use Alama\Arazzo\Contracts\Spec\Expression;
use Alama\Arazzo\Contracts\Spec\Selector;
use Alama\Arazzo\Contracts\State\WorkflowContext;
use Alama\Arazzo\Engine\Exceptions\ExecutionException;
use Alama\Arazzo\Runner\DefinitionStoreInterface;
use Alama\Arazzo\Runner\Execution\Data\SubWorkflowResult;
use Alama\Arazzo\Runner\Sync\WorkflowExecutor;

/**
 * @internal stays out of the advertised contract; not part of the public API surface
 */
class SubWorkflowInvoker
{
    public function __construct(
        private DefinitionStoreInterface $definitions,
        private WorkflowExecutor $executor,
        private ExpressionInterface $expression,
    ) {}

    public function invoke(
        SubWorkflowSuccessAction|SubWorkflowFailureAction $action,
        WorkflowContext $parent,
    ): SubWorkflowResult {
        $document = $this->definitions->find($parent->getDefinitionId());

        if ($document === null) {
            throw ExecutionException::subWorkflowNotFound($action->workflowId);
        }

        $target = $document->findWorkflow($action->workflowId);

        if ($target === null) {
            throw ExecutionException::subWorkflowNotFound($action->workflowId);
        }

        $evaluationContext = new EvaluationContext($parent, '__invoke__', $document);

        $bound = array_map(function ($spec) use ($evaluationContext) {
            return match (true) {
                $spec instanceof Expression => $this->expression->evaluate($spec, $evaluationContext),
                $spec instanceof Selector => $this->expression->evaluateSelector($spec, $evaluationContext),
                default => $spec,
            };
        }, $action->parameters);

        $child = WorkflowContext::forChildInvocation($parent, $target, $bound);
        $outcome = $this->executor->execute($target, $document, $bound, $child);

        return new SubWorkflowResult(
            outputs: $outcome->outputs,
            status: $outcome->status->value,
            childRunId: (string) $child->getExecutionId(),
            inputs: $bound,
            stepsSpent: $outcome->stepsSpent,
            workflowCallStack: $outcome->workflowCallStack,
        );
    }
}
