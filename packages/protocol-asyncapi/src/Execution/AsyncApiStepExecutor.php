<?php

declare(strict_types=1);

namespace Alama\Arazzo\Protocol\AsyncApi\Execution;

use Alama\Arazzo\Contracts\Interfaces\AsyncTransportPluginInterface;
use Alama\Arazzo\Contracts\Interfaces\ExpressionInterface;
use Alama\Arazzo\Contracts\Interfaces\OperationExecutorPluginInterface;
use Alama\Arazzo\Contracts\Interfaces\PendingCorrelationRegistryInterface;
use Alama\Arazzo\Contracts\Spec\ArazzoDocument;
use Alama\Arazzo\Contracts\Spec\Enum\OperationProtocol;
use Alama\Arazzo\Contracts\Spec\Step;
use Alama\Arazzo\Contracts\Spec\StepExecutionOutcome;
use Alama\Arazzo\Contracts\State\WorkflowContext;
use Alama\Arazzo\Protocol\AsyncApi\Exceptions\AsyncApiStepException;
use Alama\Arazzo\Protocol\AsyncApi\Policy\AsyncApiPolicy;
use Alama\Arazzo\Protocol\AsyncApi\Registries\AsyncTransportRegistry;

/**
 * Executes AsyncAPI `send` and dual-mode `receive` steps across any registered
 * {@see AsyncTransportPluginInterface}.
 *
 * @internal stays out of the advertised contract; not part of the public API surface
 */
final class AsyncApiStepExecutor implements OperationExecutorPluginInterface
{
    private AsyncApiPolicy $policy;

    private AsyncApiChannelResolver $channels;

    private AsyncApiStepDispatcher $dispatcher;

    public function __construct(
        private AsyncTransportRegistry $transports,
        private ExpressionInterface $expression,
        ?AsyncApiChannelResolver $channels = null,
        private ?PendingCorrelationRegistryInterface $pendingCorrelations = null,
        ?AsyncApiPolicy $policy = null,
    ) {
        $this->policy = $policy ?? AsyncApiPolicy::default();
        $this->channels = $channels ?? new AsyncApiChannelResolver();
        $this->dispatcher = new AsyncApiStepDispatcher($this->transports, $this->expression);
    }

    public function withPolicy(AsyncApiPolicy $policy): self
    {
        $copy = clone $this;
        $copy->policy = $policy;

        return $copy;
    }

    public function withCorrelations(?PendingCorrelationRegistryInterface $correlations): self
    {
        $copy = clone $this;
        $copy->pendingCorrelations = $correlations;

        return $copy;
    }

    public function withTransports(AsyncTransportRegistry $transports): self
    {
        $copy = clone $this;
        $copy->transports = $transports;
        $copy->dispatcher = new AsyncApiStepDispatcher($transports, $this->expression);

        return $copy;
    }

    public function protocol(): string
    {
        return OperationProtocol::AsyncApi->value;
    }

    public function isFallback(): bool
    {
        return false;
    }

    public function supports(Step $step, ArazzoDocument $document): bool
    {
        return $step->isAsyncAction();
    }

    public function preflight(Step $step, ArazzoDocument $document): void
    {
        $this->channels->assertSpecVersion($step, $document);
        $resolved = $this->channels->preflight($step, $document);

        if ($step->isReceiveAction() && $step->target->correlationId === null) {
            $protocol = $this->channels->extractProtocolFromResolved($resolved, $step);
            if ($this->dispatcher->hasRegisteredTransport($protocol) && !$this->dispatcher->supportsBlocking($protocol)) {
                throw AsyncApiStepException::missingCorrelationId($step->stepId);
            }
        }
    }

    public function execute(Step $step, WorkflowContext $context, ArazzoDocument $document, string $executionId): StepExecutionOutcome
    {
        $this->channels->assertSpecVersion($step, $document);

        if ($step->target->isSend()) {
            $target = $this->channels->resolve($step, $context, $document, $context->getActiveSourcePolicy());

            return $this->dispatcher->dispatchSend($step, $context, $document, $target);
        }

        if (!$step->isReceiveAction()) {
            throw AsyncApiStepException::unsupportedAction($step->target->action, $step->stepId);
        }

        return $this->executeReceive($step, $context, $document, $executionId);
    }

    private function executeReceive(
        Step $step,
        WorkflowContext $context,
        ArazzoDocument $document,
        string $executionId,
    ): StepExecutionOutcome {
        $target = $this->channels->resolve($step, $context, $document, $context->getActiveSourcePolicy());

        if ($target->protocol !== '' && !$this->dispatcher->hasRegisteredTransport($target->protocol)) {
            throw AsyncApiStepException::unsupportedProtocol($target->protocol, $step->stepId);
        }

        $supportsBlocking = $this->dispatcher->supportsBlocking($target->protocol);
        $shouldSuspend = $this->pendingCorrelations !== null
            && ($step->target->correlationId !== null || !$supportsBlocking);

        if ($shouldSuspend) {
            return $this->suspendForCorrelation($step, $context, $document, $executionId, $target->targetUrl);
        }

        return $this->dispatcher->dispatchReceive($step, $context, $document, $target, $this->policy);
    }

    private function suspendForCorrelation(
        Step $step,
        WorkflowContext $context,
        ArazzoDocument $document,
        string $executionId,
        string $targetUrl,
    ): StepExecutionOutcome {
        if ($step->target->correlationId === null) {
            throw AsyncApiStepException::missingCorrelationId($step->stepId);
        }

        $correlationId = $this->dispatcher->evaluateCorrelationId($step, $context, $document);
        $this->pendingCorrelations?->create(
            $correlationId,
            $executionId,
            $step->stepId,
            $targetUrl,
            $step->flow->timeout,
        );

        return StepExecutionOutcome::suspended();
    }
}
