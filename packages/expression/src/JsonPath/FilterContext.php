<?php

declare(strict_types=1);

namespace Alama\Arazzo\Expression\JsonPath;

/**
 * Shared filter evaluation context carrying the query root and mutable budget counters.
 *
 * @internal stays out of the advertised contract; consumed by PredicateEvaluator and JsonPathFunctions.
 */
final class FilterContext
{
    public function __construct(
        public readonly mixed $root,
        public int $visited,
        public readonly int $depth,
    ) {}
}
