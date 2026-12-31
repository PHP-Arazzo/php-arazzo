<?php

declare(strict_types=1);

namespace Alama\Arazzo\Protocol\AsyncApi\Execution;

use Alama\Arazzo\Contracts\Async\AsyncInboundMessage;
use Alama\Arazzo\Contracts\Data\EvaluationContext;
use Alama\Arazzo\Contracts\Exceptions\CriteriaException;
use Alama\Arazzo\Contracts\Exceptions\TransportException;
use Alama\Arazzo\Contracts\Interfaces\ExpressionInterface;
use Alama\Arazzo\Contracts\Spec\ArazzoDocument;
use Alama\Arazzo\Contracts\Spec\Expression as SpecExpression;
use Alama\Arazzo\Contracts\Spec\Selector;
use Alama\Arazzo\Contracts\Spec\Step;
use Alama\Arazzo\Contracts\Spec\StepExecutionOutcome;
use Alama\Arazzo\Contracts\State\WorkflowContext;

/**
 * Evaluates inbound AsyncAPI messages against `$message.*` success criteria
 * and extracts step outputs for blocking `action: receive` executions.
 *
 * @internal stays out of the advertised contract; not part of the public API surface
 */
final readonly class AsyncApiInboundEvaluator
{
    public function __construct(
        private ExpressionInterface $expression,
    ) {}

    public function evaluateCorrelationId(Step $step, WorkflowContext $context, ArazzoDocument $document): string
    {
        if ($step->target->correlationId === null) {
            return '';
        }

        $evaluated = $this->expression->evaluate(
            $step->target->correlationId,
            new EvaluationContext($context, $step, $document),
        );

        return is_scalar($evaluated) ? (string) $evaluated : '';
    }

    public function toOutcome(
        Step $step,
        WorkflowContext $context,
        ArazzoDocument $document,
        string $targetUrl,
        ?AsyncInboundMessage $inbound,
    ): StepExecutionOutcome {
        $requestRecord = ['method' => 'RECEIVE', 'url' => $targetUrl];

        if ($inbound === null) {
            return StepExecutionOutcome::failed(
                exception: TransportException::timeout($targetUrl, 'RECEIVE'),
                failureCategory: 'transport',
                request: $requestRecord,
            );
        }

        $messageContext = $context->withStepResult($step->stepId, [
            'statusCode' => 200,
            'response' => [
                'statusCode' => 200,
                'headers' => $inbound->headers,
                'body' => $inbound->payload,
            ],
            'rawBody' => $inbound->rawBody,
            'contentType' => $inbound->contentType,
            'messageReceived' => true,
        ]);

        if (!$this->expression->evaluateSuccessCriteria($step, $messageContext, $document)) {
            $condition = $step->io->successCriteria[0]->condition ?? 'receive criteria';

            return StepExecutionOutcome::failed(
                exception: CriteriaException::unmet($step->stepId, $condition),
                failureCategory: 'criteria',
                request: $requestRecord,
                responseHeaders: $inbound->headers,
                meta: ['rawBody' => $inbound->rawBody, 'contentType' => $inbound->contentType],
            );
        }

        $outputs = $this->extractOutputs($step, $messageContext, $document, $inbound->payload);
        $rawBody = $inbound->rawBody ?? (is_string($inbound->payload) ? $inbound->payload : null);

        return StepExecutionOutcome::resolved(
            statusCode: 200,
            outputs: $outputs,
            responseBody: self::normalizeResponseBody($inbound->payload),
            inputs: [],
            request: $requestRecord,
            responseHeaders: $inbound->headers,
            rawBody: $rawBody,
            contentType: $inbound->contentType,
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function extractOutputs(
        Step $step,
        WorkflowContext $messageContext,
        ArazzoDocument $document,
        mixed $payload,
    ): array {
        if ($step->io->outputs === []) {
            return [];
        }

        $evalContext = new EvaluationContext($messageContext, $step, $document);
        $outputs = [];

        foreach ($step->io->outputs as $name => $spec) {
            $outputs[$name] = $this->evaluateOutput($spec, $evalContext, $payload);
        }

        return $outputs;
    }

    private function evaluateOutput(mixed $spec, EvaluationContext $evalContext, mixed $payload): mixed
    {
        if ($spec instanceof Selector) {
            return $this->expression->evaluateSelector($spec, $evalContext);
        }

        if ($spec instanceof SpecExpression) {
            $raw = trim($spec->raw);
            if (str_starts_with($raw, '$.')) {
                return $this->expression->jsonPath($raw, is_array($payload) ? $payload : []);
            }

            return $this->expression->evaluate($spec, $evalContext);
        }

        return $spec;
    }

    /**
     * @return array<string, mixed>
     */
    private static function normalizeResponseBody(mixed $payload): array
    {
        if (is_array($payload)) {
            /** @var array<string, mixed> $payload */
            return $payload;
        }

        return $payload === null ? [] : ['value' => $payload];
    }
}
