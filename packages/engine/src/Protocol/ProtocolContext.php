<?php

declare(strict_types=1);

namespace Alama\Arazzo\Engine\Protocol;

use Alama\Arazzo\Contracts\Composition\ObservabilityContext;
use Alama\Arazzo\Contracts\Composition\TransportContext;
use Alama\Arazzo\Contracts\Interfaces\SourceFetcherInterface;
use Alama\Arazzo\Contracts\Interfaces\SourceResolverInterface;
use Alama\Arazzo\Expression\ExpressionInterface;

/**
 * Strongly typed composition context passed to {@see ProtocolExtensionInterface}
 * implementations when registering executors and operation resolvers.
 */
final readonly class ProtocolContext
{
    public function __construct(
        public ExpressionInterface $expression,
        public SourceResolverInterface $sources,
        public SourceFetcherInterface $sourceFetcher,
        public TransportContext $transport,
        public ObservabilityContext $observability,
    ) {}
}
