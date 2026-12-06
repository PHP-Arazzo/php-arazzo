<?php

declare(strict_types=1);

namespace Alama\Arazzo\Expression\JsonPath;

use Alama\Arazzo\Expression\Exceptions\JsonPathSyntaxException;

/**
 * Recursive-descent parser for RFC 9535 JSONPath filter predicates (`[?...]`).
 *
 * Delegates §2.4 well-typedness and singular-query checks to {@see FilterTypeChecker}.
 *
 * @internal stays out of the advertised contract; consumed by JsonPath\Parser.
 */
final readonly class FilterParser
{
    private const array COMPARATORS = ['==', '!=', '<', '>', '<=', '>='];

    private FilterTypeChecker $types;

    public function __construct(
        private TokenCursor $cursor,
        private Parser $parser,
        ?FilterTypeChecker $types = null,
    ) {
        $this->types = $types ?? new FilterTypeChecker();
    }

    /**
     * @return array<array-key, mixed>
     */
    public function parseExpression(): array
    {
        return $this->parseOr();
    }

    /**
     * @return array<array-key, mixed>
     */
    private function parseOr(): array
    {
        $left = $this->parseAnd();

        while ($this->cursor->isValue('||')) {
            $this->cursor->advance();
            $right = $this->parseAnd();
            $left = ['kind' => 'logical', 'operator' => '||', 'left' => $left, 'right' => $right];
        }

        return $left;
    }

    /**
     * @return array<array-key, mixed>
     */
    private function parseAnd(): array
    {
        $left = $this->parseBasic();

        while ($this->cursor->isValue('&&')) {
            $this->cursor->advance();
            $right = $this->parseBasic();
            $left = ['kind' => 'logical', 'operator' => '&&', 'left' => $left, 'right' => $right];
        }

        return $left;
    }

    /**
     * @return array<array-key, mixed>
     */
    private function parseBasic(): array
    {
        if ($this->cursor->isValue('!')) {
            return $this->parseNegated();
        }

        if ($this->cursor->isType('LPAREN')) {
            return $this->parseParen();
        }

        $left = $this->parseAtom();

        if ($this->cursor->hasMore() && in_array($this->cursor->current()[1], self::COMPARATORS, true)) {
            return $this->parseComparisonTail($left);
        }

        return $this->types->asTestExpr($left);
    }

    /**
     * @return array<array-key, mixed>
     */
    private function parseNegated(): array
    {
        $this->cursor->advance(); // consume '!'

        $operand = $this->cursor->isType('LPAREN')
            ? $this->parseParen()
            : $this->types->asTestExpr($this->parseAtom());

        return ['kind' => 'logical', 'operator' => '!', 'left' => $operand, 'right' => null];
    }

    /**
     * @return array<array-key, mixed>
     */
    private function parseParen(): array
    {
        $this->cursor->advance(); // consume '('
        $expr = $this->parseOr();
        $this->cursor->expect('RPAREN', ')');

        return $expr;
    }

    /**
     * @param  array<array-key, mixed>  $left
     * @return array<array-key, mixed>
     */
    private function parseComparisonTail(array $left): array
    {
        $this->types->assertComparable($left);

        /** @var string $operator */
        $operator = $this->cursor->current()[1];
        $this->cursor->advance();

        $right = $this->parseAtom();
        $this->types->assertComparable($right);

        return ['kind' => 'comparison', 'operator' => $operator, 'left' => $left, 'right' => $right];
    }

    /**
     * @return array<array-key, mixed>
     */
    private function parseAtom(): array
    {
        [$type, $value] = $this->cursor->current();

        if ($type === 'CURRENT' || $type === 'ROOT') {
            return $this->parseFilterQuery($type === 'CURRENT' ? '@' : '$');
        }

        if ($type === 'WORD') {
            return $this->parseWordAtom(is_string($value) ? $value : '');
        }

        if ($type === 'STRING') {
            $this->cursor->advance();

            return ['kind' => 'literal', 'value' => $value];
        }

        if ($type === 'INT' || $type === 'NUMBER') {
            $this->cursor->advance();

            return ['kind' => 'literal', 'value' => is_numeric($value) ? (float) $value : 0.0];
        }

        throw JsonPathSyntaxException::unexpectedFilterToken($value);
    }

    /**
     * @return array{kind: string, root: string, steps: list<array<array-key, mixed>>, singular: bool}
     */
    private function parseFilterQuery(string $root): array
    {
        $this->cursor->advance();
        $steps = $this->parser->parseSegments();

        return [
            'kind' => 'query',
            'root' => $root,
            'steps' => $steps,
            'singular' => $this->isSingular($steps),
        ];
    }

    /**
     * @param  list<array<array-key, mixed>>  $steps
     */
    private function isSingular(array $steps): bool
    {
        foreach ($steps as $step) {
            $kind = $step['kind'] ?? '';
            if ($kind !== 'child' && $kind !== 'index') {
                return false;
            }
        }

        return true;
    }

    /**
     * @return array<array-key, mixed>
     */
    private function parseWordAtom(string $word): array
    {
        if ($word === 'true' || $word === 'false' || $word === 'null') {
            $this->cursor->advance();

            return ['kind' => 'literal', 'value' => $word === 'null' ? null : ($word === 'true')];
        }

        if ($this->types->isFunction($word)) {
            return $this->parseFunction($word);
        }

        throw JsonPathSyntaxException::unexpectedFilterToken($word);
    }

    /**
     * @return array{kind: string, name: string, args: list<array<array-key, mixed>>}
     */
    private function parseFunction(string $name): array
    {
        $this->cursor->advance();
        $this->cursor->expect('LPAREN', '(');

        $args = [];
        if (!$this->cursor->isType('RPAREN')) {
            $args[] = $this->parseAtom();

            while ($this->cursor->isType('COMMA')) {
                $this->cursor->advance();
                $args[] = $this->parseAtom();
            }
        }

        $this->cursor->expect('RPAREN', ')');
        $this->types->validateCall($name, $args);

        return ['kind' => 'function', 'name' => $name, 'args' => $args];
    }
}
