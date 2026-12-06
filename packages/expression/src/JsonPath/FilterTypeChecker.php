<?php

declare(strict_types=1);

namespace Alama\Arazzo\Expression\JsonPath;

use Alama\Arazzo\Expression\Exceptions\JsonPathFilterSyntaxException;

/**
 * RFC 9535 §2.4 filter type-checker (`ValueType`, `NodesType`, `LogicalType`).
 *
 * Validates function arity, argument types, singular-query comparison rules,
 * and test-expression placement at parse time.
 *
 * @internal stays out of the advertised contract; consumed by FilterParser.
 */
final class FilterTypeChecker
{
    /** @var array<string, array{params: list<string>, return: string}> */
    private const array SIGNATURES = [
        'length' => ['params' => ['ValueType'], 'return' => 'ValueType'],
        'count' => ['params' => ['NodesType'], 'return' => 'ValueType'],
        'value' => ['params' => ['NodesType'], 'return' => 'ValueType'],
        'match' => ['params' => ['ValueType', 'ValueType'], 'return' => 'LogicalType'],
        'search' => ['params' => ['ValueType', 'ValueType'], 'return' => 'LogicalType'],
    ];

    public function isFunction(string $name): bool
    {
        return isset(self::SIGNATURES[$name]);
    }

    /**
     * Convert a filter atom into a valid RFC 9535 test expression.
     *
     * @param  array<array-key, mixed>  $atom
     * @return array<array-key, mixed>
     */
    public function asTestExpr(array $atom): array
    {
        if ($atom['kind'] === 'query') {
            return ['kind' => 'test-query', 'query' => $atom];
        }

        if ($atom['kind'] === 'function') {
            $name = $this->functionName($atom);
            if (self::SIGNATURES[$name]['return'] === 'LogicalType') {
                return $atom;
            }

            throw JsonPathFilterSyntaxException::valueAsTestExpr($name);
        }

        throw JsonPathFilterSyntaxException::literalAsTestExpr();
    }

    /**
     * Assert that an atom is a valid RFC 9535 comparison operand (`comparable`).
     *
     * @param  array<array-key, mixed>  $atom
     */
    public function assertComparable(array $atom): void
    {
        if ($atom['kind'] === 'query' && $atom['singular'] !== true) {
            throw JsonPathFilterSyntaxException::nonSingularComparison();
        }

        if ($atom['kind'] === 'function') {
            $name = $this->functionName($atom);
            if (self::SIGNATURES[$name]['return'] !== 'ValueType') {
                throw JsonPathFilterSyntaxException::logicalInComparison($name);
            }
        }
    }

    /**
     * Validate function arity and parameter types per RFC 9535 §2.4.2.
     *
     * @param  list<array<array-key, mixed>>  $args
     */
    public function validateCall(string $name, array $args): void
    {
        $params = self::SIGNATURES[$name]['params'];
        $expected = count($params);
        $actual = count($args);

        if ($actual !== $expected) {
            throw JsonPathFilterSyntaxException::invalidFunctionArity($name, $expected, $actual);
        }

        foreach ($params as $index => $paramType) {
            $this->validateArg($name, $index, $paramType, $args[$index]);
        }
    }

    /**
     * @param  array<array-key, mixed>  $arg
     */
    private function validateArg(string $name, int $index, string $expected, array $arg): void
    {
        if ($expected === 'NodesType') {
            if ($arg['kind'] !== 'query') {
                throw JsonPathFilterSyntaxException::invalidArgumentType($name, $index + 1, 'NodesType');
            }

            return;
        }

        if (!$this->isValueType($arg)) {
            throw JsonPathFilterSyntaxException::invalidArgumentType($name, $index + 1, 'ValueType');
        }
    }

    /**
     * @param  array<array-key, mixed>  $arg
     */
    private function isValueType(array $arg): bool
    {
        if ($arg['kind'] === 'literal') {
            return true;
        }

        if ($arg['kind'] === 'query') {
            return $arg['singular'] === true;
        }

        if ($arg['kind'] === 'function') {
            return self::SIGNATURES[$this->functionName($arg)]['return'] === 'ValueType';
        }

        return false;
    }

    /**
     * @param  array<array-key, mixed>  $atom
     */
    private function functionName(array $atom): string
    {
        $name = $atom['name'] ?? '';

        return is_string($name) ? $name : '';
    }
}
