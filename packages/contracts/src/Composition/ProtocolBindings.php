<?php

declare(strict_types=1);

namespace Alama\Arazzo\Contracts\Composition;

use Alama\Arazzo\Contracts\Interfaces\OperationExecutorPluginInterface;
use Alama\Arazzo\Contracts\Interfaces\OperationResolverInterface;

/**
 * Immutable collection of protocol executors and operation resolvers
 * contributed by protocol extensions and consumed by runners.
 */
final readonly class ProtocolBindings
{
    /**
     * @param  list<OperationExecutorPluginInterface>  $executors
     * @param  list<OperationResolverInterface>  $resolvers
     */
    public function __construct(
        public array $executors = [],
        public array $resolvers = [],
    ) {}

    public function withExecutor(OperationExecutorPluginInterface $executor): self
    {
        return new self([...$this->executors, $executor], $this->resolvers);
    }

    public function withResolver(OperationResolverInterface $resolver): self
    {
        return new self($this->executors, [...$this->resolvers, $resolver]);
    }
}
