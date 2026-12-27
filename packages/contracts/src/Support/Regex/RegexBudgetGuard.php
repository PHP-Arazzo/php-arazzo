<?php

declare(strict_types=1);

namespace Alama\Arazzo\Contracts\Support\Regex;

use Alama\Arazzo\Contracts\Exceptions\RegexBudgetException;

/**
 * Guards `preg_match()` calls on untrusted regex patterns and subjects with
 * length caps and scoped `pcre.backtrack_limit` / `pcre.recursion_limit`
 * settings that are always restored in `finally`.
 *
 * @internal stays out of the advertised contract; guards untrusted PCRE evaluations against ReDoS.
 */
final readonly class RegexBudgetGuard
{
    public function __construct(
        private RegexBudget $budget = new RegexBudget(),
    ) {}

    public function assertWithinBounds(string $pattern, string $subject): void
    {
        $patternLen = strlen($pattern);
        if ($patternLen > $this->budget->maxPatternLength) {
            throw RegexBudgetException::patternTooLong($patternLen, $this->budget->maxPatternLength);
        }

        $subjectLen = strlen($subject);
        if ($subjectLen > $this->budget->maxSubjectLength) {
            throw RegexBudgetException::subjectTooLong($subjectLen, $this->budget->maxSubjectLength);
        }
    }

    /**
     * Escape unescaped `/` delimiters in a raw pattern and run bounded `preg_match()`.
     */
    public function matchPattern(string $pattern, string $subject, string $modifiers = ''): int|false
    {
        $this->assertWithinBounds($pattern, $subject);
        $regex = '/'.self::escapeDelimiter($pattern).'/'.$modifiers;

        return $this->match($regex, $subject, $pattern);
    }

    /**
     * Execute `preg_match()` under scoped PCRE backtrack and recursion limits.
     *
     * Throws {@see RegexBudgetException} on length, backtrack, recursion, or JIT
     * stack budget exhaustion; returns `false` for non-budget PCRE errors such as
     * invalid pattern syntax so callers keep their own syntax-error contracts.
     */
    public function match(string $regex, string $subject, ?string $rawPattern = null): int|false
    {
        $this->assertWithinBounds($rawPattern ?? $regex, $subject);

        $prevBacktrack = ini_set('pcre.backtrack_limit', (string) $this->budget->backtrackLimit);
        $prevRecursion = ini_set('pcre.recursion_limit', (string) $this->budget->recursionLimit);
        set_error_handler(static fn (): bool => true);

        try {
            $matched = preg_match($regex, $subject);
            $error = preg_last_error();
        } finally {
            restore_error_handler();
            self::restoreIni('pcre.backtrack_limit', $prevBacktrack);
            self::restoreIni('pcre.recursion_limit', $prevRecursion);
        }

        if ($error !== PREG_NO_ERROR) {
            $this->throwIfBudgetError($error);
        }

        return $matched;
    }

    /**
     * Escape only unescaped `/` delimiters (preceded by an even number of
     * backslashes) so pre-escaped `\/` patterns are not double-escaped into `\\/`.
     */
    public static function escapeDelimiter(string $pattern): string
    {
        $escaped = preg_replace('/(?<!\\\\)((?:\\\\\\\\)*)\//', '$1\\/', $pattern);

        return $escaped ?? $pattern;
    }

    private function throwIfBudgetError(int $error): void
    {
        match ($error) {
            PREG_BACKTRACK_LIMIT_ERROR => throw RegexBudgetException::backtrackLimitExceeded($this->budget->backtrackLimit),
            PREG_RECURSION_LIMIT_ERROR => throw RegexBudgetException::recursionLimitExceeded($this->budget->recursionLimit),
            PREG_JIT_STACKLIMIT_ERROR => throw RegexBudgetException::jitStackLimitExceeded(),
            default => null,
        };
    }

    private static function restoreIni(string $option, string|false $previous): void
    {
        if ($previous !== false) {
            ini_set($option, $previous);
        }
    }
}
