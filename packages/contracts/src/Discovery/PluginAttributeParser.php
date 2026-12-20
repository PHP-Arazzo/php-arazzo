<?php

declare(strict_types=1);

namespace Alama\Arazzo\Contracts\Discovery;

/**
 * Parses a PHP 8 `#[ ... ]` attribute group and reports whether any attribute
 * in the group resolves to an `As*` plugin attribute.
 *
 * @internal stays out of the advertised contract; not part of the public API surface
 */
final class PluginAttributeParser
{
    public static function hasPluginAttribute(PluginTokenCursor $cursor, PluginImportMap $imports): bool
    {
        $cursor->advance();
        $paren = 0;
        $bracket = 0;
        $expectName = true;
        $matched = false;

        while (!$cursor->isAtEnd()) {
            $token = $cursor->next();
            if ($paren === 0 && $bracket === 0) {
                if ($token === ']') {
                    return $matched;
                }

                if ($token === ',') {
                    $expectName = true;

                    continue;
                }

                $matched = self::checkCandidate($token, $imports, $expectName) || $matched;
            }

            [$paren, $bracket] = self::nextNesting($token, $paren, $bracket);
        }

        return $matched;
    }

    /**
     * @param  array{int, string, int}|string  $token
     */
    private static function checkCandidate(array|string $token, PluginImportMap $imports, bool &$expectName): bool
    {
        if (!$expectName || !is_array($token) || !PluginTokenCursor::isNameToken($token[0])) {
            return false;
        }

        $expectName = false;

        return $imports->isPluginAttribute($token[0], $token[1]);
    }

    /**
     * @param  array{int, string, int}|string  $token
     * @return array{int, int}
     */
    private static function nextNesting(array|string $token, int $paren, int $bracket): array
    {
        if ($token === '(') {
            return [$paren + 1, $bracket];
        }

        if ($token === ')') {
            return [max(0, $paren - 1), $bracket];
        }

        if ($token === '[' || (is_array($token) && $token[0] === T_ATTRIBUTE)) {
            return [$paren, $bracket + 1];
        }

        if ($token === ']') {
            return [$paren, max(0, $bracket - 1)];
        }

        return [$paren, $bracket];
    }
}
