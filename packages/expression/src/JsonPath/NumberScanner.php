<?php

declare(strict_types=1);

namespace Alama\Arazzo\Expression\JsonPath;

use Alama\Arazzo\Expression\Exceptions\JsonPathLexicalException;

/**
 * Scans RFC 9535 §2.3.5.1 integer and floating-point number literals.
 *
 * Distinguishes strict RFC 9535 `int` tokens (`INT`, valid in bracket index/slice
 * selectors) from general `number` tokens (`NUMBER`: decimals, exponents, `-0`).
 *
 * @internal stays out of the advertised contract; consumed by Tokenizer.
 */
final class NumberScanner
{
    /**
     * Attempt to scan a number starting at `$start`.
     *
     * @return array{0: string, 1: float, 2: int}|null [tokenType, numericValue, nextOffset]
     */
    public function scan(string $expr, int $start, int $len): ?array
    {
        $digitPos = $expr[$start] === '-' ? $start + 1 : $start;
        if ($digitPos >= $len || !$this->isDigit($expr[$digitPos])) {
            return null;
        }

        $i = $this->scanInt($expr, $start, $digitPos, $len);
        [$i, $hasFrac] = $this->scanFrac($expr, $start, $i, $len);
        [$i, $hasExp] = $this->scanExp($expr, $start, $i, $len);

        $raw = substr($expr, $start, $i - $start);
        $type = (!$hasFrac && !$hasExp && $raw !== '-0') ? 'INT' : 'NUMBER';

        return [$type, (float) $raw, $i];
    }

    private function scanInt(string $expr, int $start, int $i, int $len): int
    {
        if ($expr[$i] === '0') {
            $i++;
            if ($i < $len && $this->isDigit($expr[$i])) {
                throw JsonPathLexicalException::invalidNumber(substr($expr, $start, $i - $start + 1));
            }

            return $i;
        }

        return $this->consumeDigits($expr, $i, $len);
    }

    /**
     * @return array{0: int, 1: bool}
     */
    private function scanFrac(string $expr, int $start, int $i, int $len): array
    {
        if ($i >= $len || $expr[$i] !== '.') {
            return [$i, false];
        }

        $next = $i + 1;
        if ($next >= $len || !$this->isDigit($expr[$next])) {
            throw JsonPathLexicalException::invalidNumber(substr($expr, $start, $next - $start));
        }

        return [$this->consumeDigits($expr, $next, $len), true];
    }

    /**
     * @return array{0: int, 1: bool}
     */
    private function scanExp(string $expr, int $start, int $i, int $len): array
    {
        if ($i >= $len || ($expr[$i] !== 'e' && $expr[$i] !== 'E')) {
            return [$i, false];
        }

        $next = $this->skipSign($expr, $i + 1, $len);
        if ($next >= $len || !$this->isDigit($expr[$next])) {
            throw JsonPathLexicalException::invalidNumber(substr($expr, $start, $next - $start));
        }

        return [$this->consumeDigits($expr, $next, $len), true];
    }

    private function skipSign(string $expr, int $i, int $len): int
    {
        if ($i < $len && ($expr[$i] === '+' || $expr[$i] === '-')) {
            return $i + 1;
        }

        return $i;
    }

    private function consumeDigits(string $expr, int $i, int $len): int
    {
        while ($i < $len && $this->isDigit($expr[$i])) {
            $i++;
        }

        return $i;
    }

    private function isDigit(string $ch): bool
    {
        return $ch >= '0' && $ch <= '9';
    }
}
