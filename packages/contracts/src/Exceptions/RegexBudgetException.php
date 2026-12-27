<?php

declare(strict_types=1);

namespace Alama\Arazzo\Contracts\Exceptions;

use Alama\Arazzo\Contracts\Support\Exceptions\ArazzoException;

final class RegexBudgetException extends ArazzoException
{
    public static function patternTooLong(int $length, int $limit): self
    {
        return new self(
            "Regular expression pattern length ({$length} bytes) exceeds maximum allowed ({$limit} bytes).",
            '',
            'regex.pattern_too_long',
        );
    }

    public static function subjectTooLong(int $length, int $limit): self
    {
        return new self(
            "Regular expression subject length ({$length} bytes) exceeds maximum allowed ({$limit} bytes).",
            '',
            'regex.subject_too_long',
        );
    }

    public static function backtrackLimitExceeded(int $limit): self
    {
        return new self(
            "Regular expression evaluation exceeded pcre.backtrack_limit ({$limit}).",
            '',
            'regex.backtrack_limit',
        );
    }

    public static function recursionLimitExceeded(int $limit): self
    {
        return new self(
            "Regular expression evaluation exceeded pcre.recursion_limit ({$limit}).",
            '',
            'regex.recursion_limit',
        );
    }

    public static function jitStackLimitExceeded(): self
    {
        return new self(
            'Regular expression evaluation exceeded PCRE JIT stack limit.',
            '',
            'regex.jit_stack_limit',
        );
    }
}
