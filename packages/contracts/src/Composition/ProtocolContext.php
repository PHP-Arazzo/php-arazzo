<?php

declare(strict_types=1);

namespace Alama\Arazzo\Contracts\Composition;

use Alama\Arazzo\Contracts\Interfaces\ExpressionInterface;

/**
 * Strongly typed composition context passed to {@see ProtocolExtensionInterface}
 * implementations when registering executors and operation resolvers.
 */
final readonly class ProtocolContext
{
    public function __construct(
        public ExpressionInterface $expression,
        public SourceContext $sources,
        public TransportContext $transport,
        public ObservabilityContext $observability,
        public ProtocolPolicies $policies = new ProtocolPolicies(),
    ) {}

    public function withPolicies(ProtocolPolicies $policies): self
    {
        return new self(
            expression: $this->expression,
            sources: $this->sources,
            transport: $this->transport,
            observability: $this->observability,
            policies: $policies,
        );
    }

    /**
     * @template T of object
     *
     * @param  class-string<T>  $policyClass
     * @return T|null
     */
    public function policy(string $policyClass): ?object
    {
        return $this->policies->get($policyClass);
    }
}
