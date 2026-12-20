<?php

declare(strict_types=1);

namespace Alama\Arazzo\Contracts\Discovery;

/**
 * Stateful cursor over a `token_get_all()` PHP token stream.
 *
 * @internal stays out of the advertised contract; not part of the public API surface
 */
final class PluginTokenCursor
{
    private int $count;

    private int $pos = 0;

    /**
     * @param  list<array{int, string, int}|string>  $tokens
     */
    public function __construct(private readonly array $tokens)
    {
        $this->count = count($tokens);
    }

    public function isAtEnd(): bool
    {
        return $this->pos >= $this->count;
    }

    /**
     * @return array{int, string, int}|string
     */
    public function current(): array|string
    {
        return $this->tokens[$this->pos];
    }

    /**
     * @return array{int, string, int}|string
     */
    public function next(): array|string
    {
        return $this->tokens[$this->pos++];
    }

    public function advance(): void
    {
        $this->pos++;
    }

    public function skipTrivia(): void
    {
        while ($this->pos < $this->count) {
            $token = $this->tokens[$this->pos];
            if (!is_array($token) || !self::isTrivia($token[0])) {
                return;
            }
            $this->pos++;
        }
    }

    public function skipUntil(string $delimiter): void
    {
        while ($this->pos < $this->count) {
            $token = $this->tokens[$this->pos];
            $this->pos++;
            if ($token === $delimiter) {
                return;
            }
        }
    }

    public function consumeName(): ?string
    {
        if ($this->pos >= $this->count) {
            return null;
        }

        $token = $this->tokens[$this->pos];
        if (!is_array($token) || !self::isNameToken($token[0])) {
            return null;
        }

        $this->pos++;

        return $token[1];
    }

    public function consumeAlias(): ?string
    {
        $this->skipTrivia();
        if (!$this->isTokenId(T_AS)) {
            return null;
        }

        $this->pos++;
        $this->skipTrivia();
        if (!$this->isTokenId(T_STRING)) {
            return null;
        }

        /** @var array{int, string, int} $alias */
        $alias = $this->tokens[$this->pos++];

        return $alias[1];
    }

    public function isTokenId(int $tokenId): bool
    {
        if ($this->pos >= $this->count) {
            return false;
        }

        $token = $this->tokens[$this->pos];

        return is_array($token) && $token[0] === $tokenId;
    }

    public static function isTrivia(int $id): bool
    {
        return $id === T_WHITESPACE || $id === T_COMMENT || $id === T_DOC_COMMENT;
    }

    public static function isNameToken(int $id): bool
    {
        return $id === T_STRING
            || $id === T_NAME_QUALIFIED
            || $id === T_NAME_FULLY_QUALIFIED
            || $id === T_NAME_RELATIVE;
    }
}
