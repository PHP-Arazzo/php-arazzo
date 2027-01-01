<?php

declare(strict_types=1);

namespace Alama\Arazzo\Document\Parser\Exceptions;

use InvalidArgumentException;

final class InvalidDecodePolicyException extends InvalidArgumentException
{
    public static function nonPositiveLimit(string $field, int $value): self
    {
        return new self("DecodePolicy {$field} must be >= 1, got {$value}.");
    }

    public static function negativeMaxAliases(int $value): self
    {
        return new self("YamlPolicy maxAliases must be >= 0, got {$value}.");
    }
}
