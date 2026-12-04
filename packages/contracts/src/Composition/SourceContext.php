<?php

declare(strict_types=1);

namespace Alama\Arazzo\Contracts\Composition;

use Alama\Arazzo\Contracts\Interfaces\SourceFetcherInterface;
use Alama\Arazzo\Contracts\Interfaces\SourceResolverInterface;

/**
 * Source resolution and fetching ports carried through {@see ProtocolContext}.
 */
final readonly class SourceContext
{
    public function __construct(
        public SourceResolverInterface $resolver,
        public SourceFetcherInterface $fetcher,
    ) {}
}
