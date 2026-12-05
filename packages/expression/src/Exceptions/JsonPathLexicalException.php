<?php

declare(strict_types=1);

namespace Alama\Arazzo\Expression\Exceptions;

final class JsonPathLexicalException extends JsonPathSyntaxException
{
    public static function unterminatedString(): self
    {
        return new self('Unterminated string literal in JSONPath expression', '', 'jsonpath.syntax');
    }

    public static function invalidEscape(string $sequence): self
    {
        return new self("Invalid escape sequence '\\{$sequence}' in JSONPath string literal", '', 'jsonpath.syntax');
    }

    public static function invalidUnicodeEscape(string $sequence): self
    {
        return new self("Invalid unicode escape sequence '\\u{$sequence}' in JSONPath string literal", '', 'jsonpath.syntax');
    }

    public static function unescapedControlChar(int $codepoint): self
    {
        $hex = strtoupper(str_pad(dechex($codepoint), 4, '0', STR_PAD_LEFT));

        return new self("Unescaped control character U+{$hex} in JSONPath string literal", '', 'jsonpath.syntax');
    }

    public static function invalidNumber(string $raw): self
    {
        return new self("Invalid number literal '{$raw}' in JSONPath expression", '', 'jsonpath.syntax');
    }
}
