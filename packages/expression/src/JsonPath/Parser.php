<?php

declare(strict_types=1);

namespace Alama\Arazzo\Expression\JsonPath;

use Alama\Arazzo\Expression\Exceptions\JsonPathSyntaxException;

/**
 * Recursive-descent parser for RFC 9535 JSONPath expressions.
 *
 * @internal stays out of the advertised contract; consumed by Rfc9535Engine.
 */
final class Parser
{
    private const float MIN_SAFE_INTEGER = -9007199254740991.0;

    private const float MAX_SAFE_INTEGER = 9007199254740991.0;

    private readonly TokenCursor $cursor;

    private readonly FilterParser $filters;

    public function __construct(array $tokens)
    {
        /** @var list<array{string, mixed}> $tokens */
        $this->cursor = new TokenCursor($tokens);
        $this->filters = new FilterParser($this->cursor, $this);
    }

    /**
     * @return array{kind: string, steps: list<array<array-key, mixed>>}
     */
    public function parse(): array
    {
        $this->cursor->expect('ROOT', '$');

        $steps = $this->parseSegments();

        if ($this->cursor->hasMore()) {
            throw JsonPathSyntaxException::unexpectedTrailingTokens();
        }

        return ['kind' => 'selector', 'steps' => $steps];
    }

    /**
     * Parse zero or more JSONPath segments (`.name`, `[...]`, `..name`, `..[...]`).
     *
     * Shared with {@see FilterParser} for relative (`@`) and absolute (`$`) filter queries.
     *
     * @return list<array<array-key, mixed>>
     */
    public function parseSegments(): array
    {
        $steps = [];

        while ($this->cursor->hasMore()) {
            $type = $this->cursor->current()[0];

            if ($type === 'DOT') {
                $this->cursor->advance();
                $steps[] = $this->parseSelectorTail();
            } elseif ($type === 'LBRACKET') {
                $steps[] = $this->parseBracket();
            } elseif ($type === 'RECURSIVE_DESCENT') {
                $this->cursor->advance();
                $steps[] = $this->parseRecursiveDescentTail();
            } else {
                break;
            }
        }

        return $steps;
    }

    /**
     * @return array{kind: string, name?: string, child?: array<array-key, mixed>|null}
     */
    private function parseSelectorTail(): array
    {
        $token = $this->cursor->current();
        $value = is_scalar($token[1]) ? (string) $token[1] : '';

        if ($token[0] === 'WORD') {
            $this->cursor->advance();

            return ['kind' => 'child', 'name' => $value];
        }

        if ($value === '*') {
            $this->cursor->advance();

            return ['kind' => 'wildcard', 'child' => null];
        }

        throw JsonPathSyntaxException::expectedMemberAfterDot();
    }

    /**
     * @return array{kind: string, child: array<array-key, mixed>}
     */
    private function parseRecursiveDescentTail(): array
    {
        $token = $this->cursor->current();
        $value = $token[1];

        if ($value === '*') {
            $this->cursor->advance();

            return ['kind' => 'recursive-descent', 'child' => ['kind' => 'wildcard', 'child' => null]];
        }

        if ($token[0] === 'WORD') {
            $this->cursor->advance();

            return ['kind' => 'recursive-descent', 'child' => ['kind' => 'child', 'name' => $value]];
        }

        if ($token[0] === 'LBRACKET') {
            $this->cursor->advance();
            $inner = $this->parseBracketContent();
            $this->cursor->expect('RBRACKET', ']');

            return ['kind' => 'recursive-descent', 'child' => $inner];
        }

        throw JsonPathSyntaxException::expectedMemberAfterDescent();
    }

    /**
     * @return array<array-key, mixed>
     */
    private function parseBracket(): array
    {
        $this->cursor->advance(); // consume '['
        $content = $this->parseBracketContent();
        $this->cursor->expect('RBRACKET', ']');

        return $content;
    }

    /**
     * @return array<array-key, mixed>
     */
    private function parseBracketContent(): array
    {
        $first = $this->parseSelectorPart();

        if ($this->cursor->isType('COMMA')) {
            return $this->parseUnion($first);
        }

        return $first;
    }

    /**
     * @return array<array-key, mixed>
     */
    private function parseSelectorPart(): array
    {
        [$type, $value] = $this->cursor->current();

        if ($value === '?') {
            $this->cursor->advance();

            return ['kind' => 'filter', 'predicate' => $this->filters->parseExpression()];
        }

        if ($value === '*') {
            $this->cursor->advance();

            return ['kind' => 'wildcard', 'child' => null];
        }

        if ($type === 'STRING') {
            $this->cursor->advance();

            return ['kind' => 'child', 'name' => is_scalar($value) ? (string) $value : ''];
        }

        if ($type === 'COLON') {
            return $this->parseSlice(null);
        }

        if ($type === 'INT') {
            $this->cursor->advance();
            $start = $this->parseSafeInt($value);

            return $this->cursor->isType('COLON')
                ? $this->parseSlice($start)
                : ['kind' => 'index', 'index' => $start];
        }

        throw JsonPathSyntaxException::unsupportedBracketSelector();
    }

    /**
     * @return array{kind: string, start: int|null, end: int|null, step: int}
     */
    private function parseSlice(?int $start): array
    {
        $this->cursor->advance(); // consume ':'

        $end = $this->parseOptionalSliceInt();
        $step = 1;

        if ($this->cursor->isType('COLON')) {
            $this->cursor->advance(); // consume second ':'
            $step = $this->parseOptionalSliceInt() ?? 1;
        }

        return ['kind' => 'slice', 'start' => $start, 'end' => $end, 'step' => $step];
    }

    private function parseOptionalSliceInt(): ?int
    {
        $token = $this->cursor->current();
        if ($token[0] !== 'INT') {
            return null;
        }

        $this->cursor->advance();

        return $this->parseSafeInt($token[1]);
    }

    private function parseSafeInt(mixed $value): int
    {
        if (!is_numeric($value)) {
            throw JsonPathSyntaxException::unsupportedBracketSelector();
        }

        $numeric = (float) $value;
        if (
            !is_finite($numeric)
            || floor($numeric) !== $numeric
            || $numeric < self::MIN_SAFE_INTEGER
            || $numeric > self::MAX_SAFE_INTEGER
        ) {
            throw JsonPathSyntaxException::unsupportedBracketSelector(
                'integer out of RFC 9535 safe range [-(2^53)+1, (2^53)-1]: '.var_export($value, true),
            );
        }

        return (int) $numeric;
    }

    /**
     * @param  array<array-key, mixed>  $first
     * @return array{kind: string, parts: list<array<array-key, mixed>>}
     */
    private function parseUnion(array $first): array
    {
        $parts = [$first];

        while ($this->cursor->isType('COMMA')) {
            $this->cursor->advance(); // consume ','
            $parts[] = $this->parseSelectorPart();
        }

        return ['kind' => 'union', 'parts' => $parts];
    }
}
