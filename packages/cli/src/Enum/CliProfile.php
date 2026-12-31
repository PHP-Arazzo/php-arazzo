<?php

declare(strict_types=1);

namespace Alama\Arazzo\Cli\Enum;

use Alama\Arazzo\Cli\Exceptions\CliConfigException;

/**
 * Built-in CLI policy preset profiles (ADR-023).
 */
enum CliProfile: string
{
    case Strict = 'strict';
    case Local = 'local';
    case Ci = 'ci';

    public static function parse(string $value): self
    {
        $normalized = strtolower(trim($value));

        return self::tryFrom($normalized) ?? throw CliConfigException::invalidProfile($value);
    }
}
