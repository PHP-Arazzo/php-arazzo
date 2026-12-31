<?php

declare(strict_types=1);

namespace Alama\Arazzo\Protocol\Http\Execution;

use Alama\Arazzo\Contracts\Interfaces\ExpressionInterface;
use Alama\Arazzo\Contracts\Interfaces\OperationExecutorPluginInterface;
use Alama\Arazzo\Contracts\Interfaces\PendingCorrelationRegistryInterface;
use Alama\Arazzo\Contracts\Spec\ArazzoDocument;
use Alama\Arazzo\Contracts\Spec\Step;
use Alama\Arazzo\Contracts\Spec\StepExecutionOutcome;
use Alama\Arazzo\Contracts\State\WorkflowContext;
use Alama\Arazzo\Protocol\AsyncApi\Exceptions\AsyncApiResolutionException as BaseResolutionException;
use Alama\Arazzo\Protocol\AsyncApi\Exceptions\AsyncApiStepException as BaseStepException;
use Alama\Arazzo\Protocol\AsyncApi\Execution\AsyncApiChannelResolver;
use Alama\Arazzo\Protocol\AsyncApi\Execution\AsyncApiStepExecutor as BaseExecutor;
use Alama\Arazzo\Protocol\AsyncApi\Registries\AsyncTransportRegistry;
use Alama\Arazzo\Protocol\Http\Exceptions\AsyncApiResolutionException;
use Alama\Arazzo\Protocol\Http\Exceptions\AsyncApiStepException;
use Alama\Arazzo\Protocol\Http\Plugins\AsyncTransport\HttpAsyncTransport;
use Alama\Arazzo\Protocol\Http\Policy\HttpPolicy;
use Alama\Arazzo\Protocol\Http\Resolver\AsyncApiOperationResolver;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Psr\Http\Message\UriFactoryInterface;

/**
 * Backward-compatible HTTP AsyncAPI executor shim delegating to
 * {@see BaseExecutor} with {@see HttpAsyncTransport}.
 *
 * @internal stays out of the advertised contract; not part of the public API surface
 */
final class AsyncApiStepExecutor implements OperationExecutorPluginInterface
{
    private HttpAsyncTransport $transport;

    private BaseExecutor $delegate;

    public function __construct(
        ?PendingCorrelationRegistryInterface $pendingCorrelations,
        ExpressionInterface $expression,
        ClientInterface $httpClient,
        ?RequestFactoryInterface $requestFactory = null,
        ?StreamFactoryInterface $streamFactory = null,
        ?UriFactoryInterface $uriFactory = null,
        ?AsyncApiOperationResolver $operationResolver = null,
    ) {
        $builder = new HttpAsyncRequestBuilder($requestFactory, $streamFactory, $uriFactory);
        $this->transport = new HttpAsyncTransport(new HttpAsyncDispatcher($httpClient, $builder));
        $this->delegate = new BaseExecutor(
            transports: AsyncTransportRegistry::empty()->withTransport($this->transport),
            expression: $expression,
            channels: $operationResolver !== null ? new AsyncApiChannelResolver($operationResolver) : null,
            pendingCorrelations: $pendingCorrelations,
        );
    }

    public function withPolicy(HttpPolicy $policy): self
    {
        $copy = clone $this;
        $copy->transport = $this->transport->withPolicy($policy);
        $copy->delegate = $this->delegate->withTransports(
            AsyncTransportRegistry::empty()->withTransport($copy->transport),
        );

        return $copy;
    }

    public function withRateLimiter(OutboundRateLimiter $rateLimiter): self
    {
        $copy = clone $this;
        $copy->transport = $this->transport->withRateLimiter($rateLimiter);
        $copy->delegate = $this->delegate->withTransports(
            AsyncTransportRegistry::empty()->withTransport($copy->transport),
        );

        return $copy;
    }

    public function withHostResolver(HostResolver $hostResolver): self
    {
        $copy = clone $this;
        $copy->transport = $this->transport->withHostResolver($hostResolver);
        $copy->delegate = $this->delegate->withTransports(
            AsyncTransportRegistry::empty()->withTransport($copy->transport),
        );

        return $copy;
    }

    public function protocol(): string
    {
        return $this->delegate->protocol();
    }

    public function isFallback(): bool
    {
        return $this->delegate->isFallback();
    }

    public function supports(Step $step, ArazzoDocument $document): bool
    {
        return $this->delegate->supports($step, $document);
    }

    public function preflight(Step $step, ArazzoDocument $document): void
    {
        try {
            $this->delegate->preflight($step, $document);
        } catch (BaseResolutionException $e) {
            throw AsyncApiResolutionException::fromBase($e);
        } catch (BaseStepException $e) {
            throw AsyncApiStepException::fromBase($e);
        }
    }

    public function execute(Step $step, WorkflowContext $context, ArazzoDocument $document, string $executionId): StepExecutionOutcome
    {
        try {
            return $this->delegate->execute($step, $context, $document, $executionId);
        } catch (BaseResolutionException $e) {
            throw AsyncApiResolutionException::fromBase($e);
        } catch (BaseStepException $e) {
            throw AsyncApiStepException::fromBase($e);
        }
    }
}
