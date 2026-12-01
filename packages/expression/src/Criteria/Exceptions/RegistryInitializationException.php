<?php

declare(strict_types=1);

namespace Alama\Arazzo\Expression\Criteria\Exceptions;

use InvalidArgumentException;

final class RegistryInitializationException extends InvalidArgumentException
{
    public static function missingExpression(string $registryName): self
    {
        return new self("ExpressionInterface is required to initialize {$registryName}.");
    }
}
