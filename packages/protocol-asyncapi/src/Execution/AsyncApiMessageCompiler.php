<?php

declare(strict_types=1);

namespace Alama\Arazzo\Protocol\AsyncApi\Execution;

use Alama\Arazzo\Contracts\Async\AsyncChannelTarget;
use Alama\Arazzo\Contracts\Async\AsyncMessageEnvelope;
use Alama\Arazzo\Contracts\Async\AsyncOutboundMessage;
use Alama\Arazzo\Contracts\Data\EvaluationContext;
use Alama\Arazzo\Contracts\Interfaces\ExpressionInterface;
use Alama\Arazzo\Contracts\Spec\ArazzoDocument;
use Alama\Arazzo\Contracts\Spec\PayloadReplacement;
use Alama\Arazzo\Contracts\Spec\Step;
use Alama\Arazzo\Contracts\State\WorkflowContext;
use Alama\Arazzo\Engine\Execution\ReusableParameterResolver;
use Alama\Arazzo\Protocol\AsyncApi\Exceptions\AsyncApiStepException;
use JsonException;

/**
 * Compiles Arazzo AsyncAPI send step parameters and requestBody payloads into
 * transport-agnostic {@see AsyncOutboundMessage} instances.
 *
 * @internal stays out of the advertised contract; not part of the public API surface
 */
final readonly class AsyncApiMessageCompiler
{
    public function __construct(
        private ExpressionInterface $expression,
    ) {}

    public function compile(
        Step $step,
        WorkflowContext $context,
        ArazzoDocument $document,
        AsyncChannelTarget $target,
    ): AsyncOutboundMessage {
        $evaluationContext = new EvaluationContext($context, $step, $document);
        [$headers, $query] = $this->compileParameters($step, $document, $evaluationContext);
        $payload = $this->buildPayload($step, $evaluationContext);

        try {
            json_encode($payload, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw AsyncApiStepException::unencodablePayload($step->stepId, $e);
        }

        $sourcePolicy = $context->getActiveSourcePolicy();
        $contentType = $step->io->requestBody->contentType ?? 'application/json';
        $timeout = $step->flow->timeoutSeconds() ?? $sourcePolicy?->timeoutSeconds();

        return new AsyncOutboundMessage(
            target: $target,
            envelope: new AsyncMessageEnvelope(
                payload: $payload,
                contentType: $contentType,
                headers: $headers,
                bindings: [],
                query: $query,
            ),
            sourcePolicy: $sourcePolicy,
            timeoutSeconds: $timeout,
            stepId: $step->stepId,
        );
    }

    /**
     * @return array{0: array<string, string>, 1: array<string, mixed>}
     */
    private function compileParameters(Step $step, ArazzoDocument $document, EvaluationContext $context): array
    {
        $headers = [];
        $query = [];
        $parameters = (new ReusableParameterResolver())->resolve($step->io->parameters, $document);

        foreach ($parameters as $parameter) {
            if ($parameter->in?->value === 'path') {
                continue;
            }

            $value = $this->expression->resolveValue($parameter->value, $context);
            if ($parameter->in?->value === 'header') {
                $headers[$parameter->name] = self::stringify($value);

                continue;
            }

            $query[$parameter->name] = $value;
        }

        return [$headers, $query];
    }

    /**
     * @return array<array-key, mixed>
     */
    private function buildPayload(Step $step, EvaluationContext $context): array
    {
        $requestBody = $step->io->requestBody;
        $workflowContext = $context->workflowContext instanceof WorkflowContext
            ? $context->workflowContext
            : null;

        if ($requestBody === null || !is_array($requestBody->payload)) {
            return [];
        }

        return $this->expression->replacePayload(
            $step,
            $requestBody->payload,
            fn (PayloadReplacement $replacement) => $this->expression->resolveValue($replacement->value, $context),
            $workflowContext,
        );
    }

    private static function stringify(mixed $value): string
    {
        return match (true) {
            is_string($value) => $value,
            is_scalar($value) => (string) $value,
            default => '',
        };
    }
}
