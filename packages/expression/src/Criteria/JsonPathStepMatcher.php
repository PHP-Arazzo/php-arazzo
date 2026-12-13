<?php

declare(strict_types=1);

namespace Alama\Arazzo\Expression\Criteria;

use Alama\Arazzo\Expression\Data\JsonPathBudget;
use Alama\Arazzo\Expression\JsonPath\FilterContext;
use Alama\Arazzo\Expression\JsonPath\JsonPathFunctions;
use Alama\Arazzo\Expression\JsonPath\PredicateEvaluator;
use Alama\Arazzo\Expression\JsonPath\Rfc9535Engine;

/**
 * Evaluates individual RFC 9535 AST steps while tracking concrete array paths
 * for in-place payload mutation.
 *
 * @internal stays out of the advertised contract; consumed by JsonPathMutator.
 */
final class JsonPathStepMatcher
{
    private PredicateEvaluator $predicates;

    public function __construct(
        private JsonPathBudget $budget,
    ) {
        $engine = new Rfc9535Engine($this->budget);
        $this->predicates = new PredicateEvaluator($this->budget, new JsonPathFunctions($engine));
    }

    /**
     * @param  array<array-key, mixed>  $step
     * @param  array{node: mixed, path: list<array-key>}  $entry
     * @return list<array{node: mixed, path: list<array-key>}>
     */
    public function applyStep(array $step, array $entry, FilterContext $ctx): array
    {
        $kind = is_string($step['kind'] ?? null) ? $step['kind'] : '';

        return match ($kind) {
            'child' => self::stepChild($entry, is_string($step['name'] ?? null) ? $step['name'] : ''),
            'index' => self::stepIndex($entry, is_int($step['index'] ?? null) ? $step['index'] : 0),
            'wildcard' => $this->stepWildcard($entry, $ctx),
            'slice' => $this->stepSlice($entry, $step, $ctx),
            'filter' => $this->stepFilter($entry, is_array($step['predicate'] ?? null) ? $step['predicate'] : [], $ctx),
            'union' => $this->stepUnion($entry, is_array($step['parts'] ?? null) ? $step['parts'] : [], $ctx),
            'recursive-descent' => $this->stepDescent($entry, is_array($step['child'] ?? null) ? $step['child'] : [], $ctx),
            default => [],
        };
    }

    /**
     * @param  array{node: mixed, path: list<array-key>}  $entry
     * @return list<array{node: mixed, path: list<array-key>}>
     */
    private static function stepChild(array $entry, string $name): array
    {
        $node = $entry['node'];
        if (!is_array($node) || !array_key_exists($name, $node)) {
            return [];
        }

        return [['node' => $node[$name], 'path' => [...$entry['path'], $name]]];
    }

    /**
     * @param  array{node: mixed, path: list<array-key>}  $entry
     * @return list<array{node: mixed, path: list<array-key>}>
     */
    private static function stepIndex(array $entry, int $index): array
    {
        $node = $entry['node'];
        if (!is_array($node) || !array_is_list($node)) {
            return [];
        }

        $count = count($node);
        $resolved = $index < 0 ? $count + $index : $index;
        if ($resolved < 0 || $resolved >= $count) {
            return [];
        }

        return [['node' => $node[$resolved], 'path' => [...$entry['path'], $resolved]]];
    }

    /**
     * @param  array{node: mixed, path: list<array-key>}  $entry
     * @return list<array{node: mixed, path: list<array-key>}>
     */
    private function stepWildcard(array $entry, FilterContext $ctx): array
    {
        $node = $entry['node'];
        if (!is_array($node)) {
            return [];
        }

        $out = [];
        foreach ($node as $key => $child) {
            $this->budget->touchNode($ctx->visited);
            $out[] = ['node' => $child, 'path' => [...$entry['path'], $key]];
        }

        return $out;
    }

    /**
     * @param  array{node: mixed, path: list<array-key>}  $entry
     * @param  array<array-key, mixed>  $step
     * @return list<array{node: mixed, path: list<array-key>}>
     */
    private function stepSlice(array $entry, array $step, FilterContext $ctx): array
    {
        $node = $entry['node'];
        $stride = is_int($step['step'] ?? null) ? $step['step'] : 1;
        if (!is_array($node) || !array_is_list($node) || $stride === 0) {
            return [];
        }

        $start = is_int($step['start'] ?? null) ? $step['start'] : null;
        $end = is_int($step['end'] ?? null) ? $step['end'] : null;

        $out = [];
        foreach (self::sliceIndices(count($node), $start, $end, $stride) as $index) {
            $this->budget->touchNode($ctx->visited);
            $out[] = ['node' => $node[$index], 'path' => [...$entry['path'], $index]];
        }

        return $out;
    }

    /**
     * @return list<int>
     */
    private static function sliceIndices(int $count, ?int $start, ?int $end, int $stride): array
    {
        $out = [];

        if ($stride > 0) {
            $lower = self::clampIndex($start ?? 0, $count, 0, $count);
            $upper = self::clampIndex($end ?? $count, $count, 0, $count);
            for ($i = $lower; $i < $upper; $i += $stride) {
                $out[] = $i;
            }

            return $out;
        }

        $upper = self::clampIndex($start ?? $count - 1, $count, -1, $count - 1);
        $lower = self::clampIndex($end ?? -$count - 1, $count, -1, $count - 1);
        for ($i = $upper; $i > $lower; $i += $stride) {
            $out[] = $i;
        }

        return $out;
    }

    private static function clampIndex(int $value, int $count, int $min, int $max): int
    {
        $normalized = $value >= 0 ? $value : $count + $value;

        return min(max($normalized, $min), $max);
    }

    /**
     * @param  array{node: mixed, path: list<array-key>}  $entry
     * @param  array<array-key, mixed>  $predicate
     * @return list<array{node: mixed, path: list<array-key>}>
     */
    private function stepFilter(array $entry, array $predicate, FilterContext $ctx): array
    {
        $node = $entry['node'];
        if (!is_array($node)) {
            return [];
        }

        $out = [];
        foreach ($node as $key => $item) {
            $this->budget->touchNode($ctx->visited);
            if ($this->predicates->evaluatePredicate($predicate, $item, $ctx)) {
                $out[] = ['node' => $item, 'path' => [...$entry['path'], $key]];
            }
        }

        return $out;
    }

    /**
     * @param  array{node: mixed, path: list<array-key>}  $entry
     * @param  array<array-key, mixed>  $parts
     * @return list<array{node: mixed, path: list<array-key>}>
     */
    private function stepUnion(array $entry, array $parts, FilterContext $ctx): array
    {
        $out = [];

        foreach ($parts as $part) {
            if (is_array($part)) {
                $out = array_merge($out, $this->applyStep($part, $entry, $ctx));
            }
        }

        return $out;
    }

    /**
     * @param  array{node: mixed, path: list<array-key>}  $entry
     * @param  array<array-key, mixed>  $child
     * @return list<array{node: mixed, path: list<array-key>}>
     */
    private function stepDescent(array $entry, array $child, FilterContext $ctx): array
    {
        $out = [];
        $queue = [$entry];

        while ($queue !== []) {
            $current = array_shift($queue);
            $this->budget->touchNode($ctx->visited);
            $out = array_merge($out, $this->applyStep($child, $current, $ctx));

            if (!is_array($current['node'])) {
                continue;
            }

            foreach ($current['node'] as $key => $val) {
                if (is_array($val)) {
                    $queue[] = ['node' => $val, 'path' => [...$current['path'], $key]];
                }
            }
        }

        return $out;
    }
}
