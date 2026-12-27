<?php

declare(strict_types=1);

namespace Alama\Arazzo\Expression\JsonPath;

use Alama\Arazzo\Contracts\Support\Regex\RegexBudgetGuard;

/**
 * Pragmatic RFC 9485 I-Regexp to PCRE translator for RFC 9535 `match()` / `search()`.
 *
 * Escapes the PCRE delimiter, rewrites unescaped `.` outside character classes
 * to `[^\n\r]`, enables Unicode `/u` mode, and returns `false` with zero PHP
 * warnings on invalid patterns.
 *
 * @internal stays out of the advertised contract; consumed by JsonPathFunctions.
 */
final class IRegexpTranslator
{
    public function __construct(
        private readonly RegexBudgetGuard $regexGuard = new RegexBudgetGuard(),
    ) {}

    public function match(string $subject, string $pattern): bool
    {
        $this->regexGuard->assertWithinBounds($pattern, $subject);

        $translated = $this->translate($pattern);
        if ($translated === null) {
            return false;
        }

        return $this->runPcre('/\A(?:'.$translated.')\z/u', $subject, $pattern);
    }

    public function search(string $subject, string $pattern): bool
    {
        $this->regexGuard->assertWithinBounds($pattern, $subject);

        $translated = $this->translate($pattern);
        if ($translated === null) {
            return false;
        }

        return $this->runPcre('/'.$translated.'/u', $subject, $pattern);
    }

    private function translate(string $pattern): ?string
    {
        $len = strlen($pattern);
        $out = '';
        $inClass = false;
        $classPos = 0;
        $escaped = false;

        for ($i = 0; $i < $len; $i++) {
            $ch = $pattern[$i];

            if ($escaped) {
                $out .= '\\'.$ch;
                $escaped = false;

                continue;
            }

            if ($ch === '\\') {
                $escaped = true;

                continue;
            }

            [$piece, $inClass, $classPos] = $this->translateChar($ch, $inClass, $classPos);
            $out .= $piece;
        }

        return $escaped ? null : $out;
    }

    /**
     * @return array{0: string, 1: bool, 2: int}
     */
    private function translateChar(string $ch, bool $inClass, int $classPos): array
    {
        if ($inClass) {
            if ($ch === '^' && $classPos === 0) {
                return ['^', true, 1];
            }

            if ($ch === ']' && $classPos > 0) {
                return [']', false, 0];
            }

            return [$ch === '/' ? '\/' : $ch, true, $classPos + 1];
        }

        if ($ch === '[') {
            return ['[', true, 0];
        }

        if ($ch === '.') {
            return ['[^\n\r]', false, 0];
        }

        return [$ch === '/' ? '\/' : $ch, false, 0];
    }

    private function runPcre(string $regex, string $subject, ?string $rawPattern = null): bool
    {
        return $this->regexGuard->match($regex, $subject, $rawPattern) === 1;
    }
}
