<?php

declare(strict_types=1);

namespace Alama\Arazzo\Protocol\AsyncApi\Plugins\Protocol;

use Alama\Arazzo\Contracts\Attributes\AsProtocolPlugin;
use Alama\Arazzo\Contracts\Composition\ProtocolBindings;
use Alama\Arazzo\Contracts\Composition\ProtocolContext;
use Alama\Arazzo\Contracts\Composition\ProtocolExtensionInterface;
use Alama\Arazzo\Contracts\Spec\Enum\OperationProtocol;
use Alama\Arazzo\Protocol\AsyncApi\AsyncApiProtocol;
use Alama\Arazzo\Protocol\AsyncApi\Policy\AsyncApiPolicy;
use Alama\Arazzo\Protocol\AsyncApi\Registries\AsyncTransportRegistry;

/**
 * Registers the multi-transport AsyncAPI operation executor and discovers all
 * installed `#[AsAsyncTransportPlugin]` wire transports.
 */
#[AsProtocolPlugin(OperationProtocol::AsyncApi)]
final readonly class AsyncApiProtocolExtension implements ProtocolExtensionInterface
{
    public function __construct(
        private ?AsyncApiPolicy $policy = null,
        private ?AsyncTransportRegistry $transports = null,
    ) {}

    public function withPolicy(AsyncApiPolicy $policy): self
    {
        return new self($policy, $this->transports);
    }

    public function withTransports(AsyncTransportRegistry $transports): self
    {
        return new self($this->policy, $transports);
    }

    public function register(ProtocolContext $context, ProtocolBindings $bindings): ProtocolBindings
    {
        $services = $this->collectServices($context);
        $transports = $this->transports ?? AsyncTransportRegistry::make($services);

        $protocol = AsyncApiProtocol::make(
            sources: $context->sources->resolver,
            expression: $context->expression,
            transports: $transports,
            policy: $context->policy(AsyncApiPolicy::class) ?? $this->policy,
        )->withCorrelations($context->transport->correlations);

        return $bindings->withExecutor($protocol->executor());
    }

    /**
     * @return list<object>
     */
    private function collectServices(ProtocolContext $context): array
    {
        $services = [
            $context,
            $context->transport,
            $context->transport->httpClient,
            $context->transport->requestFactory,
            $context->transport->streamFactory,
            $context->transport->uriFactory,
            $context->observability,
            ...$context->policies->all(),
        ];

        if ($context->observability->logger !== null) {
            $services[] = $context->observability->logger;
        }

        if ($context->observability->tracer !== null) {
            $services[] = $context->observability->tracer;
        }

        return $services;
    }
}
