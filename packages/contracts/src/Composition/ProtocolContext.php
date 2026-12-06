<?php

declare(strict_types=1);

namespace Alama\Arazzo\Contracts\Composition;

use Alama\Arazzo\Contracts\Interfaces\ExpressionInterface;
use Alama\Arazzo\Contracts\Interfaces\SourceFetcherInterface;
use Alama\Arazzo\Contracts\Interfaces\SourceResolverInterface;

/**
 * Strongly typed composition context passed to {@see ProtocolExtensionInterface}
 * implementations when registering executors and source normalizers.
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

    /**
     * @param  array<class-string, object>  $policies
     */
    public static function from(
        ExpressionInterface $expression,
        SourceResolverInterface&SourceFetcherInterface $sources,
        TransportContext $transport,
        ObservabilityContext $observability,
        array $policies = [],
    ): self {
        return new self(
            expression: $expression,
            sources: new SourceContext(
                resolver: $sources,
                fetcher: $sources,
            ),
            transport: $transport,
            observability: $observability,
            policies: new ProtocolPolicies($policies),
        );
    }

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
