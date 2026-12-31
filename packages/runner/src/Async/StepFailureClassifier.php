<?php

declare(strict_types=1);

namespace Alama\Arazzo\Runner\Async;

use Alama\Arazzo\Contracts\Spec\Step;
use Alama\Arazzo\Contracts\Spec\StepExecutionOutcome;
use Alama\Arazzo\Contracts\State\WorkflowContext;
use Alama\Arazzo\Engine\Execution\ErrorClassifier;
use Alama\Arazzo\Runner\Exceptions\PreflightFailureException;
use Alama\Arazzo\Runner\Sync\StepExecutor;
use Throwable;

/**
 * Classifies failed async step outcomes and exceptions with the same taxonomy
 * as synchronous {@see StepExecutor}.
 *
 * @internal stays out of the advertised contract; not part of the public API surface
 */
final class StepFailureClassifier
{
    public function recordFailedOutcome(
        WorkflowContext $context,
        Step $step,
        StepExecutionOutcome $outcome,
        int $attempt,
    ): WorkflowContext {
        if ($outcome->stepsSpent > 0) {
            $context = $context->withBudget($context->getStepsSpent() + $outcome->stepsSpent);
        }

        $classifier = new ErrorClassifier();
        $category = $classifier->classify($outcome);
        $typedException = $category === ErrorClassifier::CATEGORY_TRANSPORT
            ? $classifier->toTransportException($outcome)
            : $outcome->exception;

        $response = array_filter([
            'statusCode' => null,
            'headers' => $outcome->responseHeaders,
            'body' => $outcome->effectiveResponseBody(),
            'rawBody' => $outcome->rawBody,
            'contentType' => $outcome->contentType,
            'failureCategory' => $category,
            'exception' => $typedException,
        ], static fn (mixed $value, string $key): bool => $value !== null || $key === 'statusCode', ARRAY_FILTER_USE_BOTH);

        $record = array_filter([
            'statusCode' => null,
            'request' => $outcome->request ?? [],
            'response' => $response,
            'rawBody' => $outcome->rawBody,
            'contentType' => $outcome->contentType,
            'failureCategory' => $category,
            'exception' => $typedException,
            'outputs' => [],
            'inputs' => $outcome->inputs,
            'attempts' => $attempt,
        ], static fn (mixed $value, string $key): bool => $value !== null || $key === 'statusCode', ARRAY_FILTER_USE_BOTH);

        return $context->withStepResult($step->stepId, $record);
    }

    public function classifyException(Throwable $exception): string
    {
        if ($exception instanceof PreflightFailureException) {
            return ErrorClassifier::CATEGORY_AUTHORING;
        }

        return (new ErrorClassifier())->classify($exception);
    }

    /**
     * @param  array<mixed, mixed>  $record
     */
    public function causeFromRecord(array $record): ?Throwable
    {
        return ($record['exception'] ?? null) instanceof Throwable
            ? $record['exception']
            : null;
    }

    /**
     * @param  array<mixed, mixed>  $record
     */
    public function categoryFromRecord(array $record): string
    {
        return is_string($record['failureCategory'] ?? null)
            ? $record['failureCategory']
            : ErrorClassifier::CATEGORY_CRITERIA;
    }
}
