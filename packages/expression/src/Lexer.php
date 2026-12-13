<?php

declare(strict_types=1);

namespace Alama\Arazzo\Expression;

use Alama\Arazzo\Contracts\Exceptions\ExpressionSyntaxException;
use Alama\Arazzo\Expression\Data\Token;
use Alama\Arazzo\Expression\Enum\TokenKind;

/**
 * @internal stays out of the advertised contract; consumed by the Expression facade.
 */
final class Lexer
{
    private const array KEYWORDS = [
        'inputs', 'outputs', 'steps', 'workflows', 'sourceDescriptions',
        'components', 'response', 'request', 'url', 'method', 'statusCode',
        'body', 'header', 'query', 'path', 'message', 'payload', 'self',
    ];

    /** One character of a name or pointer segment. */
    private const string WORD_CHARACTER = '/[A-Za-z0-9_\-~%@+:]/';

    /** @return list<Token> */
    public function tokenize(string $raw): array
    {
        [$inner, $base] = $this->unwrap($raw);

        if ($inner === '') {
            throw ExpressionSyntaxException::emptyExpression($raw, $base);
        }

        $tokens = [];
        $length = strlen($inner);
        $offset = 0;
        $inPointer = false;

        while ($offset < $length) {
            $character = $inner[$offset];
            $absoluteOffset = $offset + $base;

            if ($character === '#') {
                $tokens[] = new Token(TokenKind::Hash, $character, $absoluteOffset);
                $offset++;
                $inPointer = true;

                continue;
            }

            if ($inPointer) {
                [$token, $offset] = $this->scanPointerToken($inner, $offset, $length, $base, $raw);
                $tokens[] = $token;

                continue;
            }

            $kind = $this->singleCharacterKind($character);
            if ($kind !== null) {
                $tokens[] = new Token($kind, $character, $absoluteOffset);
                $offset++;

                continue;
            }

            if (preg_match(self::WORD_CHARACTER, $character) === 1) {
                [$word, $offset] = $this->scanWord($inner, $offset, $length);
                $tokens[] = new Token($this->wordKind($word), $word, $absoluteOffset);

                continue;
            }

            throw ExpressionSyntaxException::illegalCharacter($character, $absoluteOffset, $raw);
        }

        return $tokens;
    }

    /**
     * Inside a JSON pointer the lexer stops interpreting `.`, `[`, spaces or
     * UTF-8 as structural tokens: RFC 6901 lets any character except `/`, `~`
     * (outside an escape) and the ABNF-excluded `{`/`}` appear in a reference
     * token. Only `/` stays structural.
     *
     * @return array{Token, int}
     */
    private function scanPointerToken(string $inner, int $offset, int $length, int $base, string $raw): array
    {
        if ($inner[$offset] === '/') {
            return [new Token(TokenKind::Slash, '/', $offset + $base), $offset + 1];
        }

        $start = $offset;
        while ($offset < $length && $inner[$offset] !== '/') {
            $character = $inner[$offset];
            if ($character === '{' || $character === '}') {
                throw ExpressionSyntaxException::illegalCharacter($character, $offset + $base, $raw);
            }
            $offset++;
        }

        return [
            new Token(TokenKind::PointerSegment, substr($inner, $start, $offset - $start), $start + $base),
            $offset,
        ];
    }

    /**
     * Strip the expression wrapper, returning the token stream's source and the
     * byte offset its index zero maps to in the original expression.
     *
     * @return array{string, int}
     */
    private function unwrap(string $raw): array
    {
        if (str_starts_with($raw, '{$') && str_ends_with($raw, '}')) {
            return [substr($raw, 2, -1), 2];
        }

        if (str_starts_with($raw, '${') && str_ends_with($raw, '}')) {
            // `${token}` is the alternate Arazzo spelling of `{$token}`:
            // drop the wrapper braces but keep the leading `$`.
            return ['$'.substr($raw, 2, -1), 0];
        }

        if (str_starts_with($raw, '$')) {
            return [substr($raw, 1), 1];
        }

        throw ExpressionSyntaxException::missingPrefix($raw);
    }

    private function singleCharacterKind(string $character): ?TokenKind
    {
        return match ($character) {
            '$' => TokenKind::Dollar,
            '.' => TokenKind::Dot,
            '#' => TokenKind::Hash,
            '/' => TokenKind::Slash,
            '[' => TokenKind::LeftBracket,
            ']' => TokenKind::RightBracket,
            default => null,
        };
    }

    /** @return array{string, int} */
    private function scanWord(string $inner, int $start, int $length): array
    {
        $offset = $start;
        while ($offset < $length && preg_match(self::WORD_CHARACTER, $inner[$offset]) === 1) {
            $offset++;
        }

        return [substr($inner, $start, $offset - $start), $offset];
    }

    private function wordKind(string $word): TokenKind
    {
        return in_array($word, self::KEYWORDS, true) ? TokenKind::Keyword : TokenKind::Name;
    }
}
