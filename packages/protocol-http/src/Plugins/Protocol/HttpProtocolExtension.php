<?php

declare(strict_types=1);

namespace Alama\Arazzo\Protocol\Http\Plugins\Protocol;

use Alama\Arazzo\Contracts\Attributes\AsProtocolPlugin;
use Alama\Arazzo\Contracts\Composition\ProtocolBindings;
use Alama\Arazzo\Contracts\Composition\ProtocolContext;
use Alama\Arazzo\Contracts\Composition\ProtocolExtensionInterface;
use Alama\Arazzo\Contracts\Interfaces\PendingCorrelationRegistryInterface;
use Alama\Arazzo\Contracts\Spec\Enum\OperationProtocol;
use Alama\Arazzo\Contracts\Spec\PendingCorrelation;
use Alama\Arazzo\Protocol\Http\Execution\AsyncApiStepExecutor;
use Alama\Arazzo\Protocol\Http\HttpProtocol;
use Alama\Arazzo\Protocol\Http\Policy\HttpPolicy;
use Alama\Arazzo\Protocol\Http\Resolver\AsyncApiOperationResolver;

/**
 * Registers HTTP/OpenAPI and AsyncAPI operation executors and resolvers.
 */
#[AsProtocolPlugin(OperationProtocol::Http)]
final readonly class HttpProtocolExtension implements ProtocolExtensionInterface
{
    public function __construct(
        private ?HttpPolicy $policy = null,
    ) {}

    public function withPolicy(HttpPolicy $policy): self
    {
        return new self($policy);
    }

    public function register(ProtocolContext $context, ProtocolBindings $bindings): ProtocolBindings
    {
        $protocol = HttpProtocol::create(
            httpClient: $context->transport->httpClient,
            requestFactory: $context->transport->requestFactory,
            sources: $context->sources->resolver,
            expression: $context->expression,
        );

        $policy = $context->policy(HttpPolicy::class) ?? $this->policy;
        if ($policy !== null) {
            $protocol = $protocol->withPolicy($policy);
        }

        if ($context->observability->logger !== null) {
            $protocol = $protocol->withLogger($context->observability->logger);
        }

        if ($context->observability->tracer !== null) {
            $protocol = $protocol->withTracer($context->observability->tracer);
        }

        $asyncResolver = AsyncApiOperationResolver::create($context->sources->resolver);
        $asyncExecutor = new AsyncApiStepExecutor(
            pendingCorrelations: $context->transport->correlations ?? self::nullCorrelations(),
            expression: $context->expression,
            httpClient: $context->transport->httpClient,
            requestFactory: $context->transport->requestFactory,
            streamFactory: $context->transport->streamFactory,
            uriFactory: $context->transport->uriFactory,
            operationResolver: $asyncResolver,
        );

        return $bindings
            ->withExecutor($protocol->executor())
            ->withResolver($protocol->resolver())
            ->withExecutor($asyncExecutor)
            ->withResolver($asyncResolver);
    }

    private static function nullCorrelations(): PendingCorrelationRegistryInterface
    {
        return new class() implements PendingCorrelationRegistryInterface
        {
            public function create(string $correlationId, string $executionId, string $stepId, string $channelPath, ?int $timeoutSeconds = null): void {}

            public function findByCorrelationId(string $correlationId): ?PendingCorrelation
            {
                return null;
            }

            public function consume(string $correlationId): void {}

            public function existsForExecution(string $executionId): bool
            {
                return false;
            }
        };
    }
}
