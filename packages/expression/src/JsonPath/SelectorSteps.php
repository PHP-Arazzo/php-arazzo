<?php

declare(strict_types=1);

namespace Alama\Arazzo\Expression\JsonPath;

use Alama\Arazzo\Expression\Data\JsonPathBudget;

/**
 * Individual selector step implementations (child, wildcard, slice,
 * recursive-descent, resolveIndex).
 *
 * @internal stays out of the advertised contract; consumed by Rfc9535Engine.
 */
final class SelectorSteps
{
    public function __construct(
        private SelectorContext $select,
        private JsonPathBudget $budget,
    ) {}

    /**
     * @return list<array<array-key, mixed>>
     */
    public function child(mixed $node, string $name): array
    {
        if (is_array($node) && array_key_exists($name, $node)) {
            /** @var list<array<array-key, mixed>> $matched */
            $matched = [$node[$name]];

            return $matched;
        }

        if (is_object($node) && property_exists($node, $name)) {
            /** @var list<array<array-key, mixed>> $matched */
            $matched = [$node->$name];

            return $matched;
        }

        return [];
    }

    /**
     * RFC 9535 §2.3.3.2 index selector (JSON arrays only).
     *
     * @return list<array<array-key, mixed>>
     */
    public function index(mixed $node, int $index): array
    {
        if (!is_array($node) || !array_is_list($node)) {
            return [];
        }

        $count = count($node);
        $resolved = $index < 0 ? $count + $index : $index;

        if ($resolved < 0 || $resolved >= $count) {
            return [];
        }

        /** @var list<array<array-key, mixed>> $matched */
        $matched = [$node[$resolved]];

        return $matched;
    }

    /**
     * @return list<array<array-key, mixed>>
     */
    public function wildcard(mixed $node, int &$visited): array
    {
        $members = [];

        if (is_array($node)) {
            $members = array_values($node);
        } elseif (is_object($node)) {
            $members = array_values((array) $node);
        }

        $out = [];
        foreach ($members as $member) {
            $this->budget->touchNode($visited);
            $out[] = $member;
        }

        /** @var list<array<array-key, mixed>>  $out */
        return $out;
    }

    /**
     * RFC 9535 §2.3.4.2.2 array slice selector (JSON arrays only).
     *
     * @param  array{start?: int|float|null, end?: int|float|null, step?: int|float|null}  $step
     * @return list<array<array-key, mixed>>
     */
    public function slice(mixed $node, array $step, int &$visited): array
    {
        if (!is_array($node) || !array_is_list($node)) {
            return [];
        }

        $stepInterval = $this->optionalInt($step, 'step') ?? 1;
        if ($stepInterval === 0) {
            return [];
        }

        $start = $this->optionalInt($step, 'start');
        $end = $this->optionalInt($step, 'end');

        return $stepInterval > 0
            ? $this->sliceForward($node, $start, $end, $stepInterval, $visited)
            : $this->sliceBackward($node, $start, $end, $stepInterval, $visited);
    }

    /**
     * @param  array<array-key, mixed>  $child
     * @return list<array<array-key, mixed>>
     */
    public function recursiveDescent(mixed $node, array $child, string $path, int &$visited, int $depth): array
    {
        $out = [];
        // FIFO queue so descendants are visited in document order.
        /** @var list<mixed> $queue */
        $queue = [$node];

        while ($queue !== []) {
            $current = array_shift($queue);
            $this->budget->touchNode($visited);

            /** @var list<array<array-key, mixed>> $currentNodes */
            $currentNodes = [$current];
            $matches = $this->select->select(
                ['kind' => 'root', 'steps' => [$child]],
                $currentNodes,
                $path,
                $visited,
                $depth,
            );
            foreach ($matches as $match) {
                $out[] = $match;
            }

            $children = is_array($current) ? $current : (is_object($current) ? (array) $current : []);
            foreach ($children as $value) {
                if (is_array($value) || is_object($value)) {
                    $queue[] = $value;
                }
            }
        }

        /** @var list<array<array-key, mixed>>  $out */
        return $out;
    }

    /**
     * @param  list<mixed>  $node
     * @return list<array<array-key, mixed>>
     */
    private function sliceForward(array $node, ?int $start, ?int $end, int $stepInterval, int &$visited): array
    {
        $count = count($node);
        $lower = min(max($this->normalizeSliceIndex($start ?? 0, $count), 0), $count);
        $upper = min(max($this->normalizeSliceIndex($end ?? $count, $count), 0), $count);

        $out = [];
        for ($index = $lower; $index < $upper; $index += $stepInterval) {
            $this->budget->touchNode($visited);
            $out[] = $node[$index];

            if ($stepInterval >= $upper - $index) {
                break;
            }
        }

        /** @var list<array<array-key, mixed>>  $out */
        return $out;
    }

    /**
     * @param  list<mixed>  $node
     * @return list<array<array-key, mixed>>
     */
    private function sliceBackward(array $node, ?int $start, ?int $end, int $stepInterval, int &$visited): array
    {
        $count = count($node);
        $upper = min(max($this->normalizeSliceIndex($start ?? $count - 1, $count), -1), $count - 1);
        $lower = min(max($this->normalizeSliceIndex($end ?? -$count - 1, $count), -1), $count - 1);

        $out = [];
        for ($index = $upper; $index > $lower; $index += $stepInterval) {
            $this->budget->touchNode($visited);
            $out[] = $node[$index];

            if ($stepInterval <= $lower - $index) {
                break;
            }
        }

        /** @var list<array<array-key, mixed>>  $out */
        return $out;
    }

    /**
     * @param  array{start?: int|float|null, end?: int|float|null, step?: int|float|null}  $step
     */
    private function optionalInt(array $step, string $key): ?int
    {
        return isset($step[$key]) ? (int) $step[$key] : null;
    }

    private function normalizeSliceIndex(int $value, int $count): int
    {
        return $value >= 0 ? $value : $count + $value;
    }
}
