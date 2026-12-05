<?php

declare(strict_types=1);

namespace Alama\Arazzo\Expression\JsonPath;

/**
 * Tokenizes an RFC 9535 JSONPath expression.
 *
 * Delegates string literal decoding to {@see StringUnescaper} and numeric
 * literal scanning to {@see NumberScanner}.
 *
 * @internal stays out of the advertised contract; consumed by Parser.
 */
final class Tokenizer
{
    private const array SINGLE_CHARS = [
        '$' => ['ROOT', '$'],
        '@' => ['CURRENT', '@'],
        '[' => ['LBRACKET', '['],
        ']' => ['RBRACKET', ']'],
        ',' => ['COMMA', ','],
        ':' => ['COLON', ':'],
        '(' => ['LPAREN', '('],
        ')' => ['RPAREN', ')'],
    ];

    private const array TWO_CHAR_OPS = ['==', '!=', '<=', '>=', '&&', '||'];

    private readonly StringUnescaper $strings;

    private readonly NumberScanner $numbers;

    public function __construct(?StringUnescaper $strings = null, ?NumberScanner $numbers = null)
    {
        $this->strings = $strings ?? new StringUnescaper();
        $this->numbers = $numbers ?? new NumberScanner();
    }

    /**
     * @return list<array{0: string, 1: string|float|null}>
     */
    public function tokenize(string $expression): array
    {
        /** @var list<array{0: string, 1: string|float|null}> $tokens */
        $tokens = [];
        $len = strlen($expression);
        $i = 0;

        while ($i < $len) {
            if ($this->isWhitespace($expression[$i])) {
                $i++;

                continue;
            }

            $i = $this->nextToken($expression, $i, $len, $tokens);
        }

        return $tokens;
    }

    /**
     * @param  list<array{0: string, 1: string|float|null}>  $tokens
     */
    private function nextToken(string $expr, int $i, int $len, array &$tokens): int
    {
        $ch = $expr[$i];

        if (isset(self::SINGLE_CHARS[$ch])) {
            $tokens[] = self::SINGLE_CHARS[$ch];

            return $i + 1;
        }

        if ($ch === '.') {
            return $this->matchDot($expr, $i, $len, $tokens);
        }

        if ($ch === '"' || $ch === "'") {
            [$decoded, $next] = $this->strings->scan($expr, $i, $len);
            $tokens[] = ['STRING', $decoded];

            return $next;
        }

        return $this->matchComplex($expr, $i, $len, $tokens);
    }

    /**
     * @param  list<array{0: string, 1: string|float|null}>  $tokens
     */
    private function matchComplex(string $expr, int $i, int $len, array &$tokens): int
    {
        $number = $this->numbers->scan($expr, $i, $len);
        if ($number !== null) {
            $tokens[] = [$number[0], $number[1]];

            return $number[2];
        }

        $matched = $this->matchWord($expr, $i, $len, $tokens)
            ?? $this->matchOperator($expr, $i, $tokens);

        if ($matched !== null) {
            return $matched;
        }

        $tokens[] = ['OP', $expr[$i]];

        return $i + 1;
    }

    private function isWhitespace(string $ch): bool
    {
        return $ch === ' ' || $ch === "\t" || $ch === "\n" || $ch === "\r";
    }

    /**
     * @param  list<array{0: string, 1: string|float|null}>  $tokens
     */
    private function matchDot(string $expr, int $i, int $len, array &$tokens): int
    {
        if ($i + 1 < $len && $expr[$i + 1] === '.') {
            $tokens[] = ['RECURSIVE_DESCENT', '..'];

            return $i + 2;
        }

        $tokens[] = ['DOT', '.'];

        return $i + 1;
    }

    /**
     * @param  list<array{0: string, 1: string|float|null}>  $tokens
     */
    private function matchWord(string $expr, int $start, int $len, array &$tokens): ?int
    {
        if (!$this->isNameFirst($expr[$start])) {
            return null;
        }

        $i = $start + 1;
        while ($i < $len && $this->isNameChar($expr[$i])) {
            $i++;
        }

        $tokens[] = ['WORD', substr($expr, $start, $i - $start)];

        return $i;
    }

    private function isNameFirst(string $ch): bool
    {
        return ctype_alpha($ch) || $ch === '_' || ord($ch) >= 0x80;
    }

    private function isNameChar(string $ch): bool
    {
        return ctype_alnum($ch) || $ch === '_' || ord($ch) >= 0x80;
    }

    /**
     * @param  list<array{0: string, 1: string|float|null}>  $tokens
     */
    private function matchOperator(string $expr, int $i, array &$tokens): ?int
    {
        if (!isset($expr[$i + 1])) {
            return null;
        }

        $two = $expr[$i].$expr[$i + 1];
        if (in_array($two, self::TWO_CHAR_OPS, true)) {
            $tokens[] = ['OP', $two];

            return $i + 2;
        }

        return null;
    }
}
