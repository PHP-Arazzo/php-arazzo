<?php

declare(strict_types=1);

namespace Alama\Arazzo\Contracts\Composition;

use Alama\Arazzo\Contracts\Interfaces\OperationExecutorPluginInterface;
use Alama\Arazzo\Contracts\Interfaces\SourceNormalizerInterface;

/**
 * Immutable collection of protocol executors and source normalizers
 * contributed by protocol extensions and consumed by runners and sources.
 */
final readonly class ProtocolBindings
{
    /**
     * @param  list<OperationExecutorPluginInterface>  $executors
     * @param  list<SourceNormalizerInterface>  $normalizers
     */
    public function __construct(
        public array $executors = [],
        public array $normalizers = [],
    ) {}

    public function withExecutor(OperationExecutorPluginInterface $executor): self
    {
        return new self([...$this->executors, $executor], $this->normalizers);
    }

    public function withSourceNormalizer(SourceNormalizerInterface $normalizer): self
    {
        return new self($this->executors, [...$this->normalizers, $normalizer]);
    }
}
