<?php

declare(strict_types=1);

namespace Alama\Arazzo\Protocol\AsyncApi;

use Alama\Arazzo\Contracts\Interfaces\AsyncTransportPluginInterface;
use Alama\Arazzo\Contracts\Interfaces\ExpressionInterface;
use Alama\Arazzo\Contracts\Interfaces\OperationExecutorPluginInterface;
use Alama\Arazzo\Contracts\Interfaces\PendingCorrelationRegistryInterface;
use Alama\Arazzo\Contracts\Interfaces\SourceResolverInterface;
use Alama\Arazzo\Expression\Expression;
use Alama\Arazzo\Protocol\AsyncApi\Execution\AsyncApiChannelResolver;
use Alama\Arazzo\Protocol\AsyncApi\Execution\AsyncApiStepExecutor;
use Alama\Arazzo\Protocol\AsyncApi\Policy\AsyncApiPolicy;
use Alama\Arazzo\Protocol\AsyncApi\Registries\AsyncTransportRegistry;
use Alama\Arazzo\Protocol\AsyncApi\Resolver\AsyncApiOperationResolver;
use Alama\Arazzo\Protocol\AsyncApi\Resolver\AsyncApiPathInterpolator;
use Alama\Arazzo\Sources\Sources;

/**
 * Public entry point for wiring multi-transport AsyncAPI step execution and
 * channel resolution into a protocol-agnostic workflow runner.
 */
final readonly class AsyncApiProtocol
{
    private function __construct(
        private SourceResolverInterface $sources,
        private ExpressionInterface $expression,
        private AsyncTransportRegistry $transports,
        private AsyncApiPolicy $policy,
        private ?PendingCorrelationRegistryInterface $correlations = null,
    ) {}

    public static function make(
        ?SourceResolverInterface $sources = null,
        ?ExpressionInterface $expression = null,
        ?AsyncTransportRegistry $transports = null,
        ?AsyncApiPolicy $policy = null,
    ): self {
        return new self(
            sources: $sources ?? Sources::make(),
            expression: $expression ?? Expression::make(),
            transports: $transports ?? AsyncTransportRegistry::make(),
            policy: $policy ?? AsyncApiPolicy::default(),
        );
    }

    public function withPolicy(AsyncApiPolicy $policy): self
    {
        return $this->with(policy: $policy);
    }

    public function withTransport(AsyncTransportPluginInterface $transport): self
    {
        return $this->with(transports: $this->transports->withTransport($transport));
    }

    public function withTransports(AsyncTransportRegistry $transports): self
    {
        return $this->with(transports: $transports);
    }

    public function withCorrelations(?PendingCorrelationRegistryInterface $correlations): self
    {
        return $this->with(correlations: $correlations);
    }

    private function with(
        ?AsyncTransportRegistry $transports = null,
        ?AsyncApiPolicy $policy = null,
        PendingCorrelationRegistryInterface|false|null $correlations = false,
    ): self {
        return new self(
            sources: $this->sources,
            expression: $this->expression,
            transports: $transports ?? $this->transports,
            policy: $policy ?? $this->policy,
            correlations: $correlations === false ? $this->correlations : $correlations,
        );
    }

    public function resolver(string $basePath = ''): AsyncApiOperationResolver
    {
        return new AsyncApiOperationResolver(
            sources: $this->sources,
            interpolator: new AsyncApiPathInterpolator($this->expression),
            basePath: $basePath,
        );
    }

    public function executor(
        ?PendingCorrelationRegistryInterface $correlations = null,
        string $basePath = '',
    ): OperationExecutorPluginInterface {
        return new AsyncApiStepExecutor(
            transports: $this->transports,
            expression: $this->expression,
            channels: new AsyncApiChannelResolver($this->resolver($basePath)),
            pendingCorrelations: $correlations ?? $this->correlations,
            policy: $this->policy,
        );
    }
}
