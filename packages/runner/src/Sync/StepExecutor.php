<?php

declare(strict_types=1);

namespace Alama\Arazzo\Runner\Sync;

use Alama\Arazzo\Contracts\Interfaces\ExpressionInterface;
use Alama\Arazzo\Contracts\Interfaces\OperationExecutorPluginInterface;
use Alama\Arazzo\Contracts\Interfaces\OutputExtractorInterface;
use Alama\Arazzo\Contracts\Spec\ArazzoDocument;
use Alama\Arazzo\Contracts\Spec\Step;
use Alama\Arazzo\Contracts\Spec\StepExecutionOutcome;
use Alama\Arazzo\Contracts\State\WorkflowContext;
use Alama\Arazzo\Engine\Exceptions\ExecutionException;
use Alama\Arazzo\Engine\Execution\ErrorClassifier;
use Alama\Arazzo\Runner\Execution\Defaults\EvaluationOutputExtractor;
use Alama\Arazzo\Runner\Execution\SourcePolicyResolver;
use Alama\Arazzo\Runner\Policy\ExecutionPolicy;
use Alama\Arazzo\Runner\Registries\OperationExecutorRegistry;

/**
 * Executes a single workflow step synchronously through registered
 * {@see OperationExecutorPluginInterface} plugins.
 *
 * @internal stays out of the advertised contract; not part of the public API surface
 */
class StepExecutor
{
    private readonly OutputExtractorInterface $outputExtractor;

    private ?ExecutionPolicy $policy = null;

    /**
     * @param  list<OperationExecutorPluginInterface>  $localExecutors
     */
    public function __construct(
        private readonly ExpressionInterface $expression,
        private readonly ?OperationExecutorRegistry $executors = null,
        private readonly array $localExecutors = [],
        ?OutputExtractorInterface $outputExtractor = null,
        ?ExecutionPolicy $policy = null,
    ) {
        $this->outputExtractor = $outputExtractor ?? new EvaluationOutputExtractor($expression);
        $this->policy = $policy;
    }

    public function policy(): ExecutionPolicy
    {
        return $this->policy ?? ExecutionPolicy::default();
    }

    /**
     * Executes a step and returns an array with the updated WorkflowContext and a boolean success flag.
     *
     * @return array{0: WorkflowContext, 1: bool}
     */
    public function execute(Step $step, WorkflowContext $context, ArazzoDocument $document): array
    {
        $registry = $this->executors ?? OperationExecutorRegistry::make();
        $plugin = $registry->resolve($step, $document, $this->localExecutors);

        if ($plugin === null) {
            throw ExecutionException::noSupportingExecutor($step->stepId);
        }

        $sourcePolicy = (new SourcePolicyResolver())->resolveForStep($step, $document, $this->policy());
        $scopedContext = $context->withActiveSourcePolicy($sourcePolicy);

        $outcome = $plugin->execute($step, $scopedContext, $document, $context->getExecutionId());

        if ($outcome->suspended) {
            throw ExecutionException::suspendedInSyncMode($step->stepId);
        }

        // Keep source credentials strictly scoped to the single plugin call.
        $context = $context->withActiveSourcePolicy(null);
        if ($outcome->stepsSpent > 0) {
            $context = $context->withBudget($context->getStepsSpent() + $outcome->stepsSpent);
        }
        $context = $context->withStepRequest($step->stepId, $outcome->request ?? []);
        if ($outcome->inputs !== []) {
            $context = $context->withStepInputs($step->stepId, $outcome->inputs);
        }

        if ($outcome->isFailed()) {
            return $this->handleFailedOutcome($outcome, $step, $context);
        }

        return $this->handleSuccessfulOutcome($outcome, $step, $context, $document);
    }

    /**
     * @return array{0: WorkflowContext, 1: bool}
     */
    private function handleSuccessfulOutcome(
        StepExecutionOutcome $outcome,
        Step $step,
        WorkflowContext $context,
        ArazzoDocument $document,
    ): array {
        $existingRecord = $context->getStepRecord($step->stepId);
        if (is_array($existingRecord) && (array_key_exists('failureCategory', $existingRecord) || array_key_exists('exception', $existingRecord))) {
            unset($existingRecord['failureCategory'], $existingRecord['exception']);
            /** @var array<string, mixed> $existingRecord */
            $context = $context->withStepResult($step->stepId, $existingRecord);
        }

        $context = $context->withStepResponse($step->stepId, array_filter([
            'statusCode' => $outcome->statusCode,
            'headers' => $outcome->responseHeaders,
            'body' => $outcome->effectiveResponseBody(),
            'rawBody' => $outcome->rawBody,
            'contentType' => $outcome->contentType,
            'failureCategory' => $outcome->failureCategory,
        ], static fn (mixed $value): bool => $value !== null));

        if ($step->isReceiveAction()) {
            /** @var array<string, mixed> $record */
            $record = $context->getStepRecord($step->stepId) ?? [];
            $record['messageReceived'] = true;
            $context = $context->withStepResult($step->stepId, $record);
        }

        foreach ($outcome->outputs as $name => $value) {
            $context = $context->withStepOutput($step->stepId, $name, $value);
        }

        if ($step->io->outputs !== []) {
            foreach ($this->outputExtractor->extractOutputs($step, $context, $document) as $name => $value) {
                if (!array_key_exists($name, $outcome->outputs)) {
                    $context = $context->withStepOutput($step->stepId, $name, $value);
                }
            }
        }

        return [$context, $this->expression->evaluateSuccessCriteria($step, $context, $document)];
    }

    /**
     * @return array{0: WorkflowContext, 1: bool}
     */
    private function handleFailedOutcome(StepExecutionOutcome $outcome, Step $step, WorkflowContext $context): array
    {
        $classifier = new ErrorClassifier();
        $category = $classifier->classify($outcome);
        $typedException = $category === ErrorClassifier::CATEGORY_TRANSPORT
            ? $classifier->toTransportException($outcome)
            : $outcome->exception;

        $responseRecord = array_filter([
            'statusCode' => null,
            'headers' => $outcome->responseHeaders,
            'body' => $outcome->effectiveResponseBody(),
            'rawBody' => $outcome->rawBody,
            'contentType' => $outcome->contentType,
            'failureCategory' => $category,
            'exception' => $typedException,
        ], static fn (mixed $value, string $key): bool => $value !== null || $key === 'statusCode', ARRAY_FILTER_USE_BOTH);

        $context = $context->withStepResponse($step->stepId, $responseRecord);
        /** @var array<string, mixed> $record */
        $record = $context->getStepRecord($step->stepId) ?? [];
        $record['failureCategory'] = $category;
        $record['exception'] = $typedException;
        $context = $context->withStepResult($step->stepId, $record);

        return [$context, false];
    }
}
