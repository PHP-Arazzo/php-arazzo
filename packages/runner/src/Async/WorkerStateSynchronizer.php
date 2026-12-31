<?php

declare(strict_types=1);

namespace Alama\Arazzo\Runner\Async;

use Alama\Arazzo\Contracts\Interfaces\ExpressionInterface;
use Alama\Arazzo\Contracts\Interfaces\OutputExtractorInterface;
use Alama\Arazzo\Contracts\Spec\ArazzoDocument;
use Alama\Arazzo\Contracts\Spec\Step;
use Alama\Arazzo\Contracts\Spec\StepExecutionOutcome;
use Alama\Arazzo\Contracts\Spec\Workflow;
use Alama\Arazzo\Contracts\State\ExecutionState;
use Alama\Arazzo\Contracts\State\WorkflowContext;
use Alama\Arazzo\Runner\Execution\Defaults\EvaluationOutputExtractor;
use Alama\Arazzo\Runner\ExecutionStoreInterface;
use Alama\Arazzo\Runner\Policy\ExecutionPolicy;
use Psr\Clock\ClockInterface;

/**
 * Reconciles persisted async step state into canonical {@see ExecutionState}
 * snapshots for {@see StepExecutionWorker}.
 *
 * @internal stays out of the advertised contract; not part of the public API surface
 */
final readonly class WorkerStateSynchronizer
{
    private ?OutputExtractorInterface $outputExtractor;

    private AsyncStateHydrator $hydrator;

    public function __construct(
        private ExecutionStoreInterface $store,
        ?ExpressionInterface $expression = null,
        ?OutputExtractorInterface $outputExtractor = null,
        ?ClockInterface $clock = null,
    ) {
        $this->outputExtractor = $outputExtractor
            ?? ($expression !== null ? new EvaluationOutputExtractor($expression) : null);
        $this->hydrator = new AsyncStateHydrator($this->store, $clock);
    }

    public function reconcile(WorkflowContext $context, string $executionId): WorkflowContext
    {
        $persisted = $this->store->loadState($executionId);

        return $persisted === null
            ? $context
            : WorkflowContext::reconciled($context, $persisted, $executionId);
    }

    public function recordStepOutcome(
        WorkflowContext $context,
        Step $step,
        StepExecutionOutcome $outcome,
        int $attempt,
        ?ArazzoDocument $document = null,
    ): WorkflowContext {
        if ($outcome->stepsSpent > 0) {
            $context = $context->withBudget($context->getStepsSpent() + $outcome->stepsSpent);
        }

        $record = [
            'statusCode' => $outcome->statusCode,
            'request' => $outcome->request ?? [],
            'response' => [
                'statusCode' => $outcome->statusCode,
                'headers' => $outcome->responseHeaders,
                'body' => $outcome->effectiveResponseBody(),
            ],
            'rawBody' => $outcome->rawBody,
            'contentType' => $outcome->contentType,
            'failureCategory' => $outcome->failureCategory,
            'outputs' => $outcome->outputs,
            'inputs' => $outcome->inputs,
            'attempts' => $attempt,
        ];

        if ($step->isReceiveAction()) {
            $record['messageReceived'] = true;
        }

        $recorded = $context->withStepResult($step->stepId, $record);

        if ($step->io->outputs !== [] && $this->outputExtractor !== null) {
            foreach ($this->outputExtractor->extractOutputs($step, $recorded, $document) as $name => $value) {
                if (!array_key_exists($name, $outcome->outputs)) {
                    $recorded = $recorded->withStepOutput($step->stepId, $name, $value);
                }
            }
        }

        return $recorded;
    }

    public function hydrateState(
        WorkflowContext $contextWithResult,
        Workflow $workflow,
        Step $step,
        ExecutionPolicy $policy,
    ): ExecutionState {
        return $this->hydrator->hydrate($contextWithResult, $workflow, $step, $policy);
    }
}
