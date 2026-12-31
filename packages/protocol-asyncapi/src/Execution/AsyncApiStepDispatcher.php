<?php

declare(strict_types=1);

namespace Alama\Arazzo\Protocol\AsyncApi\Execution;

use Alama\Arazzo\Contracts\Async\AsyncChannelTarget;
use Alama\Arazzo\Contracts\Async\AsyncReceiveRequest;
use Alama\Arazzo\Contracts\Interfaces\AsyncTransportPluginInterface;
use Alama\Arazzo\Contracts\Interfaces\ExpressionInterface;
use Alama\Arazzo\Contracts\Spec\ArazzoDocument;
use Alama\Arazzo\Contracts\Spec\Step;
use Alama\Arazzo\Contracts\Spec\StepExecutionOutcome;
use Alama\Arazzo\Contracts\State\WorkflowContext;
use Alama\Arazzo\Engine\Exceptions\ExecutionException;
use Alama\Arazzo\Protocol\AsyncApi\Exceptions\AsyncApiStepException;
use Alama\Arazzo\Protocol\AsyncApi\Policy\AsyncApiPolicy;
use Alama\Arazzo\Protocol\AsyncApi\Registries\AsyncTransportRegistry;

/**
 * Dispatches compiled AsyncAPI outbound messages and blocking receive requests
 * through the resolved {@see AsyncTransportPluginInterface}.
 *
 * @internal stays out of the advertised contract; not part of the public API surface
 */
final readonly class AsyncApiStepDispatcher
{
    private AsyncApiMessageCompiler $compiler;

    private AsyncApiInboundEvaluator $inbound;

    public function __construct(
        private AsyncTransportRegistry $transports,
        ExpressionInterface $expression,
        ?AsyncApiMessageCompiler $compiler = null,
        ?AsyncApiInboundEvaluator $inbound = null,
    ) {
        $this->compiler = $compiler ?? new AsyncApiMessageCompiler($expression);
        $this->inbound = $inbound ?? new AsyncApiInboundEvaluator($expression);
    }

    public function supportsBlocking(string $protocol): bool
    {
        $transport = $protocol !== '' ? $this->transports->resolve($protocol) : null;

        return $transport !== null && $transport->capabilities()->supportsBlockingReceive();
    }

    public function hasRegisteredTransport(string $protocol): bool
    {
        return $protocol !== '' && $this->transports->resolve($protocol) !== null;
    }

    public function evaluateCorrelationId(Step $step, WorkflowContext $context, ArazzoDocument $document): string
    {
        return $this->inbound->evaluateCorrelationId($step, $context, $document);
    }

    public function dispatchSend(
        Step $step,
        WorkflowContext $context,
        ArazzoDocument $document,
        AsyncChannelTarget $target,
    ): StepExecutionOutcome {
        if ($target->protocol === '') {
            throw ExecutionException::unresolvableChannelTarget($step->stepId, $target->targetUrl);
        }

        $transport = $this->transports->resolve($target->protocol)
            ?? throw AsyncApiStepException::unsupportedProtocol($target->protocol, $step->stepId);

        $message = $this->compiler->compile($step, $context, $document, $target);
        $receipt = $transport->send($message);
        /** @var array<string, mixed> $body */
        $body = is_array($receipt->payload) ? $receipt->payload : [];

        return StepExecutionOutcome::resolved(
            statusCode: $receipt->statusCode ?? 200,
            outputs: [],
            responseBody: $body,
            responseHeaders: $receipt->headers,
        );
    }

    public function dispatchReceive(
        Step $step,
        WorkflowContext $context,
        ArazzoDocument $document,
        AsyncChannelTarget $target,
        AsyncApiPolicy $policy,
    ): StepExecutionOutcome {
        $transport = $target->protocol !== '' ? $this->transports->resolve($target->protocol) : null;
        if ($target->protocol !== '' && $transport === null) {
            throw AsyncApiStepException::unsupportedProtocol($target->protocol, $step->stepId);
        }

        if ($transport === null || !$transport->capabilities()->supportsBlockingReceive()) {
            throw AsyncApiStepException::blockingReceiveUnsupported(
                $target->protocol !== '' ? $target->protocol : 'unknown',
                $step->stepId,
            );
        }

        if (!$policy->allowBlocking) {
            throw AsyncApiStepException::blockingReceiveDisabled($step->stepId);
        }

        $timeoutMs = $step->flow->timeout ?? $policy->receiveTimeoutMs;
        $correlationId = $step->target->correlationId !== null
            ? $this->evaluateCorrelationId($step, $context, $document)
            : null;

        $request = new AsyncReceiveRequest(
            target: $target,
            timeoutMs: $timeoutMs,
            correlationId: $correlationId,
            sourcePolicy: $context->getActiveSourcePolicy(),
        );
        $inbound = $transport->receive($request);

        return $this->inbound->toOutcome($step, $context, $document, $target->targetUrl, $inbound);
    }
}
