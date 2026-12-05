<?php

declare(strict_types=1);

namespace Alama\Arazzo\Expression\JsonPath;

/**
 * RFC 9535 §2.3.5.2.2 value comparison semantics.
 *
 * Handles `Nothing` sentinel rules, type-strict equality, key-order-independent
 * JSON object comparison, and number/string-only ordering.
 *
 * @internal stays out of the advertised contract; consumed by PredicateEvaluator.
 */
final class JsonComparator
{
    public function compare(mixed $left, mixed $right, string $operator): bool
    {
        return match ($operator) {
            '==' => $this->equals($left, $right),
            '!=' => !$this->equals($left, $right),
            '<' => $this->lessThan($left, $right),
            '>' => $this->lessThan($right, $left),
            '<=' => $this->equals($left, $right) || $this->lessThan($left, $right),
            '>=' => $this->equals($left, $right) || $this->lessThan($right, $left),
            default => false,
        };
    }

    public function equals(mixed $left, mixed $right): bool
    {
        if ($left instanceof Nothing || $right instanceof Nothing) {
            return $left instanceof Nothing && $right instanceof Nothing;
        }

        $type = $this->jsonType($left);
        if ($type !== $this->jsonType($right)) {
            return false;
        }

        if ($type === 'number') {
            return $this->asFloat($left) === $this->asFloat($right);
        }

        if ($type === 'array' || $type === 'object') {
            return $this->containersEqual($left, $right, $type);
        }

        return $left === $right;
    }

    public function lessThan(mixed $left, mixed $right): bool
    {
        if ($left instanceof Nothing || $right instanceof Nothing) {
            return false;
        }

        $type = $this->jsonType($left);
        if ($type !== $this->jsonType($right)) {
            return false;
        }

        return ($type === 'number' || $type === 'string') && $left < $right;
    }

    private function containersEqual(mixed $left, mixed $right, string $type): bool
    {
        $leftArr = is_array($left) ? $left : (array) $left;
        $rightArr = is_array($right) ? $right : (array) $right;

        if (count($leftArr) !== count($rightArr)) {
            return false;
        }

        return $type === 'array'
            ? $this->listsEqual($leftArr, $rightArr)
            : $this->objectsEqual($leftArr, $rightArr);
    }

    /**
     * @param  array<array-key, mixed>  $left
     * @param  array<array-key, mixed>  $right
     */
    private function listsEqual(array $left, array $right): bool
    {
        foreach ($left as $index => $val) {
            if (!$this->equals($val, $right[$index])) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param  array<array-key, mixed>  $left
     * @param  array<array-key, mixed>  $right
     */
    private function objectsEqual(array $left, array $right): bool
    {
        foreach ($left as $key => $val) {
            if (!array_key_exists($key, $right) || !$this->equals($val, $right[$key])) {
                return false;
            }
        }

        return true;
    }

    private function asFloat(mixed $value): float
    {
        return is_int($value) || is_float($value) ? (float) $value : 0.0;
    }

    /**
     * @return 'null'|'boolean'|'number'|'string'|'array'|'object'
     */
    private function jsonType(mixed $value): string
    {
        if ($value === null) {
            return 'null';
        }

        if (is_bool($value)) {
            return 'boolean';
        }

        if (is_int($value) || is_float($value)) {
            return 'number';
        }

        if (is_string($value)) {
            return 'string';
        }

        if (is_array($value)) {
            return array_is_list($value) ? 'array' : 'object';
        }

        return 'object';
    }
}
