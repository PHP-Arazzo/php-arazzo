<?php

declare(strict_types=1);

namespace Alama\Arazzo\Contracts\Support\Regex;

/**
 * Resource budget for bounded PCRE execution on untrusted patterns and subjects.
 *
 * @internal stays out of the advertised contract; consumed by bounded PCRE guards.
 */
final readonly class RegexBudget
{
    public const int DEFAULT_MAX_PATTERN_LENGTH = 4_096;

    public const int DEFAULT_MAX_SUBJECT_LENGTH = 1_048_576;

    public const int DEFAULT_BACKTRACK_LIMIT = 10_000;

    public const int DEFAULT_RECURSION_LIMIT = 1_000;

    public function __construct(
        public int $maxPatternLength = self::DEFAULT_MAX_PATTERN_LENGTH,
        public int $maxSubjectLength = self::DEFAULT_MAX_SUBJECT_LENGTH,
        public int $backtrackLimit = self::DEFAULT_BACKTRACK_LIMIT,
        public int $recursionLimit = self::DEFAULT_RECURSION_LIMIT,
    ) {}

    public static function defaults(): self
    {
        return new self();
    }

    public function withMaxPatternLength(int $maxPatternLength): self
    {
        return $this->with(maxPatternLength: $maxPatternLength);
    }

    public function withMaxSubjectLength(int $maxSubjectLength): self
    {
        return $this->with(maxSubjectLength: $maxSubjectLength);
    }

    public function withBacktrackLimit(int $backtrackLimit): self
    {
        return $this->with(backtrackLimit: $backtrackLimit);
    }

    public function withRecursionLimit(int $recursionLimit): self
    {
        return $this->with(recursionLimit: $recursionLimit);
    }

    private function with(
        ?int $maxPatternLength = null,
        ?int $maxSubjectLength = null,
        ?int $backtrackLimit = null,
        ?int $recursionLimit = null,
    ): self {
        return new self(
            maxPatternLength: $maxPatternLength ?? $this->maxPatternLength,
            maxSubjectLength: $maxSubjectLength ?? $this->maxSubjectLength,
            backtrackLimit: $backtrackLimit ?? $this->backtrackLimit,
            recursionLimit: $recursionLimit ?? $this->recursionLimit,
        );
    }
}
