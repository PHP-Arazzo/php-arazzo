<?php

declare(strict_types=1);

namespace Alama\Arazzo\Expression\JsonPath;

use Alama\Arazzo\Expression\Exceptions\JsonPathLexicalException;

/**
 * Decodes RFC 9535 §2.3.1.1 single- and double-quoted string literals.
 *
 * @internal stays out of the advertised contract; consumed by Tokenizer.
 */
final class StringUnescaper
{
    /** @var array<string, string> */
    private const array SIMPLE_ESCAPES = [
        '\\' => '\\',
        '/' => '/',
        'b' => "\x08",
        'f' => "\x0C",
        'n' => "\n",
        'r' => "\r",
        't' => "\t",
    ];

    /**
     * Scan and unescape a string literal starting at its opening quote.
     *
     * @return array{0: string, 1: int} [decoded value, next index after closing quote]
     */
    public function scan(string $expr, int $start, int $len): array
    {
        $quote = $expr[$start];
        $i = $start + 1;
        $out = '';

        while ($i < $len) {
            $ch = $expr[$i];

            if ($ch === $quote) {
                return [$out, $i + 1];
            }

            if ($ch === '\\') {
                [$decoded, $i] = $this->decodeEscape($expr, $i + 1, $len, $quote);
                $out .= $decoded;

                continue;
            }

            $ord = ord($ch);
            if ($ord < 0x20) {
                throw JsonPathLexicalException::unescapedControlChar($ord);
            }

            $out .= $ch;
            $i++;
        }

        throw JsonPathLexicalException::unterminatedString();
    }

    /**
     * @return array{0: string, 1: int}
     */
    private function decodeEscape(string $expr, int $pos, int $len, string $quote): array
    {
        if ($pos >= $len) {
            throw JsonPathLexicalException::unterminatedString();
        }

        $ch = $expr[$pos];

        if ($ch === $quote) {
            return [$quote, $pos + 1];
        }

        if (isset(self::SIMPLE_ESCAPES[$ch])) {
            return [self::SIMPLE_ESCAPES[$ch], $pos + 1];
        }

        if ($ch === 'u') {
            return $this->decodeUnicode($expr, $pos + 1, $len);
        }

        throw JsonPathLexicalException::invalidEscape($ch);
    }

    /**
     * @return array{0: string, 1: int}
     */
    private function decodeUnicode(string $expr, int $pos, int $len): array
    {
        $code = $this->readHex4($expr, $pos, $len);
        $next = $pos + 4;

        if ($code >= 0xDC00 && $code <= 0xDFFF) {
            throw JsonPathLexicalException::invalidUnicodeEscape(substr($expr, $pos, 4));
        }

        if ($code >= 0xD800 && $code <= 0xDBFF) {
            return $this->decodeSurrogatePair($expr, $code, $next, $len);
        }

        return [mb_chr($code, 'UTF-8'), $next];
    }

    /**
     * @return array{0: string, 1: int}
     */
    private function decodeSurrogatePair(string $expr, int $high, int $pos, int $len): array
    {
        if ($pos + 6 > $len || $expr[$pos] !== '\\' || $expr[$pos + 1] !== 'u') {
            throw JsonPathLexicalException::invalidUnicodeEscape(dechex($high));
        }

        $low = $this->readHex4($expr, $pos + 2, $len);
        if ($low < 0xDC00 || $low > 0xDFFF) {
            throw JsonPathLexicalException::invalidUnicodeEscape(substr($expr, $pos + 2, 4));
        }

        $codepoint = 0x10000 + (($high - 0xD800) << 10) + ($low - 0xDC00);

        return [mb_chr($codepoint, 'UTF-8'), $pos + 6];
    }

    private function readHex4(string $expr, int $pos, int $len): int
    {
        if ($pos + 4 > $len) {
            throw JsonPathLexicalException::invalidUnicodeEscape(substr($expr, $pos));
        }

        $hex = substr($expr, $pos, 4);
        if (!ctype_xdigit($hex)) {
            throw JsonPathLexicalException::invalidUnicodeEscape($hex);
        }

        return (int) hexdec($hex);
    }
}
