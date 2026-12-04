<?php

declare(strict_types=1);

namespace Alama\Arazzo\Protocol\Http\Execution;

use Alama\Arazzo\Contracts\Interfaces\ExpressionInterface;
use Alama\Arazzo\Contracts\Interfaces\OperationExecutorPluginInterface;
use Alama\Arazzo\Contracts\Interfaces\OutputExtractorInterface;
use Alama\Arazzo\Contracts\Interfaces\RequestValidatorInterface;
use Alama\Arazzo\Contracts\Interfaces\ResponseValidatorInterface;
use Alama\Arazzo\Contracts\Spec\ArazzoDocument;
use Alama\Arazzo\Contracts\Spec\Enum\OperationProtocol;
use Alama\Arazzo\Contracts\Spec\Step;
use Alama\Arazzo\Contracts\Spec\StepExecutionOutcome;
use Alama\Arazzo\Contracts\State\WorkflowContext;
use Alama\Arazzo\Engine\Execution\IdempotencyKeyInjector;
use Alama\Arazzo\Protocol\Http\Execution\Interfaces\OpenApiExecutorInterface;
use Alama\Arazzo\Protocol\Http\Resolver\OpenApiOperationResolver;

/**
 * @internal stays out of the advertised contract; not part of the public API surface
 */
final class HttpStepExecutor implements OperationExecutorPluginInterface
{
    private HttpStepPipeline $pipeline;

    public function __construct(
        private OpenApiExecutorInterface $openApiExecutor,
        private OpenApiOperationResolver $operationResolver,
        private ExpressionInterface $expression,
        private OutputExtractorInterface $outputExtractor,
        private ResponseValidatorInterface $schemaValidator,
        private bool $strictDefault = true,
        private ?IdempotencyKeyInjector $injector = null,
        private ?RequestValidatorInterface $requestValidator = null,
    ) {
        $this->pipeline = new HttpStepPipeline($this->expression);
    }

    public function protocol(): string
    {
        return OperationProtocol::Http->value;
    }

    public function isFallback(): bool
    {
        return true;
    }

    public function withPipeline(HttpStepPipeline $pipeline): self
    {
        $copy = clone $this;
        $copy->pipeline = $pipeline;

        return $copy;
    }

    public function supports(Step $step, ArazzoDocument $document): bool
    {
        return !$step->hasAction()
            && !$step->target->isWsdl()
            && !$step->target->isRpc()
            && !$step->target->isGraphql()
            && !$step->target->isInteraction();
    }

    public function preflight(Step $step, ArazzoDocument $document): void
    {
        if ($step->target->isHttp()) {
            $this->operationResolver->resolve($step, $document);
        }
    }

    public function execute(Step $step, WorkflowContext $context, ArazzoDocument $document, string $executionId): StepExecutionOutcome
    {
        ['payload' => $payload, 'resolvedInputs' => $resolvedInputs] = $this->pipeline->compile($step, $document, $context);

        $resolved = $this->operationResolver->resolve($step, $document);
        $sourceName = $resolved->source->name;
        $sourcePolicy = $context->getActiveSourcePolicy();
        $timeoutSeconds = $step->flow->timeoutSeconds() ?? $sourcePolicy?->timeoutSeconds();
        $strict = $this->pipeline->shouldValidateSchema($step, $sourceName, $sourcePolicy?->strictValidation(), $this->strictDefault);

        if ($this->requestValidator !== null && $strict) {
            $this->requestValidator->validateRequest($step, $resolved, $payload, $document);
        }

        $dispatched = $this->pipeline->dispatch(
            fn (callable $interceptor) => $this->openApiExecutor->execute(
                $resolved,
                $payload,
                $interceptor,
                $timeoutSeconds,
                $sourcePolicy,
            ),
            $step,
            $context,
            $sourceName,
            $this->injector,
        );

        if ($dispatched instanceof StepExecutionOutcome) {
            return $dispatched;
        }

        $decoded = $this->pipeline->compiler->decodeResponse($dispatched['response']);

        if ($strict) {
            $this->schemaValidator->validateResponseSchema(
                $step,
                $decoded['statusCode'],
                $decoded['contentType'],
                $decoded['body'],
                $document,
            );
        }

        $requestRecord = $this->pipeline->compiler->requestRecord($dispatched['request'], $payload);

        $contextWithResponse = $context
            ->withStepRequest($step->stepId, $requestRecord)
            ->withStepResponse($step->stepId, [
                'statusCode' => $decoded['statusCode'],
                'headers' => $decoded['headers'],
                'body' => $decoded['body'],
            ]);

        $outputs = $this->outputExtractor->extractOutputs($step, $contextWithResponse, $document);

        return StepExecutionOutcome::resolved(
            $decoded['statusCode'],
            $outputs,
            $decoded['body'],
            $resolvedInputs,
            $requestRecord,
            $decoded['headers'],
            rawBody: $decoded['rawBody'],
            contentType: $decoded['contentType'],
        );
    }
}
