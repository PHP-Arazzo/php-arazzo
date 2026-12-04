<?php

declare(strict_types=1);

namespace Alama\Arazzo\Expression\JsonPath;

use Alama\Arazzo\Expression\Data\JsonPathBudget;

/**
 * RFC 9535 §2.3.5 filter predicate evaluation (comparison, logical, test-query, function).
 *
 * Delegates value comparison semantics to {@see JsonComparator}.
 *
 * @internal stays out of the advertised contract; consumed by Rfc9535Engine.
 */
final class PredicateEvaluator
{
    private readonly JsonComparator $comparator;

    public function __construct(
        private readonly JsonPathBudget $budget,
        private readonly JsonPathFunctions $functions,
        ?JsonComparator $comparator = null,
    ) {
        $this->comparator = $comparator ?? new JsonComparator();
    }

    /**
     * Filter an array's elements or an object's member values per RFC 9535 §2.3.5.2.
     *
     * @param  array<array-key, mixed>  $predicate
     * @return list<array<array-key, mixed>>
     */
    public function filter(array $predicate, mixed $node, FilterContext $ctx): array
    {
        $candidates = $this->extractCandidates($node);
        if ($candidates === null) {
            return [];
        }

        $out = [];
        foreach ($candidates as $item) {
            $this->budget->touchNode($ctx->visited);

            if ($this->evaluatePredicate($predicate, $item, $ctx)) {
                $out[] = $item;
            }
        }

        /** @var list<array<array-key, mixed>> $out */
        return $out;
    }

    /**
     * @param  array<array-key, mixed>  $predicate
     */
    public function evaluatePredicate(array $predicate, mixed $item, FilterContext $ctx): bool
    {
        $kind = $predicate['kind'] ?? '';

        return match ($kind) {
            'comparison' => $this->compare($predicate, $item, $ctx),
            'logical' => $this->evaluateLogical($predicate, $item, $ctx),
            'test-query' => $this->evaluateTestQuery($predicate, $item, $ctx),
            'function' => $this->evaluateLogicalFunction($predicate, $item, $ctx),
            default => false,
        };
    }

    /**
     * @return list<mixed>|null
     */
    private function extractCandidates(mixed $node): ?array
    {
        if (is_array($node)) {
            return array_values($node);
        }

        if (is_object($node)) {
            return array_values((array) $node);
        }

        return null;
    }

    /**
     * @param  array<array-key, mixed>  $predicate
     */
    private function evaluateTestQuery(array $predicate, mixed $item, FilterContext $ctx): bool
    {
        /** @var array<array-key, mixed> $query */
        $query = $predicate['query'] ?? [];

        return $this->functions->evaluateNodes($query, $item, $ctx) !== [];
    }

    /**
     * @param  array<array-key, mixed>  $predicate
     */
    private function evaluateLogicalFunction(array $predicate, mixed $item, FilterContext $ctx): bool
    {
        /** @var string $name */
        $name = $predicate['name'] ?? '';
        /** @var list<array<array-key, mixed>> $args */
        $args = $predicate['args'] ?? [];

        return (bool) $this->functions->evaluateFunction($name, $args, $item, $ctx);
    }

    /**
     * @param  array<array-key, mixed>  $predicate
     */
    private function evaluateLogical(array $predicate, mixed $item, FilterContext $ctx): bool
    {
        /** @var array<array-key, mixed>|null $leftNode */
        $leftNode = $predicate['left'] ?? null;
        if ($leftNode === null) {
            return false;
        }

        $left = $this->evaluatePredicate($leftNode, $item, $ctx);
        /** @var string $operator */
        $operator = $predicate['operator'] ?? '';

        if ($operator === '!') {
            return !$left;
        }

        if ($operator === '&&' && !$left) {
            return false;
        }

        if ($operator === '||' && $left) {
            return true;
        }

        /** @var array<array-key, mixed>|null $rightNode */
        $rightNode = $predicate['right'] ?? null;

        return $rightNode !== null && $this->evaluatePredicate($rightNode, $item, $ctx);
    }

    /**
     * @param  array<array-key, mixed>  $predicate
     */
    private function compare(array $predicate, mixed $item, FilterContext $ctx): bool
    {
        /** @var array<array-key, mixed> $leftNode */
        $leftNode = $predicate['left'] ?? [];
        /** @var array<array-key, mixed> $rightNode */
        $rightNode = $predicate['right'] ?? [];
        /** @var string $operator */
        $operator = $predicate['operator'] ?? '';

        $left = $this->functions->resolveValue($leftNode, $item, $ctx);
        $right = $this->functions->resolveValue($rightNode, $item, $ctx);

        return $this->comparator->compare($left, $right, $operator);
    }
}
