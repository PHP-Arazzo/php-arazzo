<?php

declare(strict_types=1);

namespace Alama\Arazzo\Protocol\Http\Execution;

use Alama\Arazzo\Contracts\Data\EvaluationContext;
use Alama\Arazzo\Contracts\Interfaces\ExpressionInterface;
use Alama\Arazzo\Contracts\Spec\ArazzoDocument;
use Alama\Arazzo\Contracts\Spec\OpenApiPayload;
use Alama\Arazzo\Contracts\Spec\Step;
use Alama\Arazzo\Contracts\Spec\StepExecutionOutcome;
use Alama\Arazzo\Contracts\State\WorkflowContext;
use Alama\Arazzo\Engine\Execution\IdempotencyKeyInjector;
use Alama\Arazzo\Engine\Execution\RequestCompiler;
use Alama\Arazzo\Protocol\Http\Policy\HttpPolicy;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Throwable;

/**
 * Internal step request/response compilation and per-source {@see HttpPolicy}
 * resolution collaborator for {@see HttpStepExecutor}.
 *
 * @internal stays out of the advertised contract; not part of the public API surface
 */
final readonly class HttpStepPipeline
{
    public RequestCompiler $compiler;

    public function __construct(
        ExpressionInterface $expression,
        private ?HttpPolicy $policy = null,
    ) {
        $this->compiler = new RequestCompiler($expression);
    }

    /**
     * @return array{payload: OpenApiPayload, resolvedInputs: array<string, mixed>}
     */
    public function compile(Step $step, ArazzoDocument $document, WorkflowContext $context): array
    {
        return $this->compiler->compile(new EvaluationContext($context, $step, $document));
    }

    public function shouldValidateSchema(
        Step $step,
        string $sourceName,
        ?bool $sourceStrict,
        bool $fallbackStrict,
    ): bool {
        $policyStrict = $this->policy?->forSource($sourceName)->strictValidation;

        return $step->flow->strictValidation
            ?? $sourceStrict
            ?? $policyStrict
            ?? $fallbackStrict;
    }

    public function resolveIdempotencyInjector(
        string $sourceName,
        ?IdempotencyKeyInjector $explicitInjector,
    ): ?IdempotencyKeyInjector {
        if ($explicitInjector !== null) {
            return $explicitInjector;
        }

        $effective = $this->policy?->forSource($sourceName);
        if ($effective !== null && $effective->idempotency->enabled) {
            return new IdempotencyKeyInjector(true, $effective->idempotency->headerName);
        }

        return null;
    }

    /**
     * @param  callable(callable(RequestInterface): RequestInterface): ResponseInterface  $sender
     * @return array{response: ResponseInterface, request: ?RequestInterface}|StepExecutionOutcome
     */
    public function dispatch(
        callable $sender,
        Step $step,
        WorkflowContext $context,
        string $sourceName,
        ?IdempotencyKeyInjector $explicitInjector,
    ): array|StepExecutionOutcome {
        /** @var RequestInterface|null $capturedRequest */
        $capturedRequest = null;
        $activeInjector = $this->resolveIdempotencyInjector($sourceName, $explicitInjector);

        try {
            $response = $sender(
                static function (RequestInterface $request) use ($context, $step, &$capturedRequest, $activeInjector): RequestInterface {
                    $capturedRequest = $request;

                    if ($activeInjector !== null) {
                        return $activeInjector->inject($request, $step, $context)->request;
                    }

                    return $request;
                },
            );
        } catch (Throwable $exception) {
            return StepExecutionOutcome::failed(
                exception: $exception,
                failureCategory: 'transport',
                request: $capturedRequest !== null ? [
                    'method' => $capturedRequest->getMethod(),
                    'url' => (string) $capturedRequest->getUri(),
                    'headers' => $capturedRequest->getHeaders(),
                ] : null,
            );
        }

        return [
            'response' => $response,
            'request' => $capturedRequest,
        ];
    }
}
