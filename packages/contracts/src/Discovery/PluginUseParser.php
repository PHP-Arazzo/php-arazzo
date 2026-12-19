<?php

declare(strict_types=1);

namespace Alama\Arazzo\Contracts\Discovery;

/**
 * Parses PHP `use` import statements (simple, aliased, comma-separated, and
 * group imports) into a {@see PluginImportMap}.
 *
 * @internal stays out of the advertised contract; not part of the public API surface
 */
final class PluginUseParser
{
    public static function parse(PluginTokenCursor $cursor, PluginImportMap $imports): void
    {
        $cursor->advance();
        $cursor->skipTrivia();

        if ($cursor->isAtEnd() || $cursor->current() === '(') {
            return;
        }

        if ($cursor->isTokenId(T_FUNCTION) || $cursor->isTokenId(T_CONST)) {
            $cursor->skipUntil(';');

            return;
        }

        self::readClauses($cursor, $imports);
    }

    private static function readClauses(PluginTokenCursor $cursor, PluginImportMap $imports): void
    {
        while (!$cursor->isAtEnd()) {
            $cursor->skipTrivia();
            if ($cursor->isAtEnd()) {
                return;
            }

            if ($cursor->current() === ';') {
                $cursor->advance();

                return;
            }

            $name = $cursor->consumeName();
            if ($name === null) {
                $cursor->skipUntil(';');

                return;
            }

            $cursor->skipTrivia();
            if ($cursor->isTokenId(T_NS_SEPARATOR)) {
                self::readGroup($cursor, $imports, $name);
                $cursor->skipUntil(';');

                return;
            }

            $imports->addImport($name, $cursor->consumeAlias());
            $cursor->skipTrivia();
            if (!$cursor->isAtEnd() && $cursor->current() === ',') {
                $cursor->advance();
            }
        }
    }

    private static function readGroup(PluginTokenCursor $cursor, PluginImportMap $imports, string $prefix): void
    {
        $cursor->advance();
        $cursor->skipTrivia();
        if ($cursor->isAtEnd() || $cursor->current() !== '{') {
            return;
        }

        $cursor->advance();
        while (!$cursor->isAtEnd()) {
            $cursor->skipTrivia();
            if ($cursor->isAtEnd() || $cursor->current() === '}') {
                $cursor->advance();

                return;
            }

            if ($cursor->current() === ',') {
                $cursor->advance();

                continue;
            }

            self::readGroupItem($cursor, $imports, $prefix);
        }
    }

    private static function readGroupItem(PluginTokenCursor $cursor, PluginImportMap $imports, string $prefix): void
    {
        if ($cursor->isTokenId(T_FUNCTION) || $cursor->isTokenId(T_CONST)) {
            self::skipGroupItem($cursor);

            return;
        }

        $item = $cursor->consumeName();
        if ($item === null) {
            self::skipGroupItem($cursor);

            return;
        }

        $imports->addImport($prefix.'\\'.$item, $cursor->consumeAlias());
    }

    private static function skipGroupItem(PluginTokenCursor $cursor): void
    {
        while (!$cursor->isAtEnd()) {
            $token = $cursor->current();
            if ($token === ',' || $token === '}') {
                return;
            }
            $cursor->advance();
        }
    }
}
