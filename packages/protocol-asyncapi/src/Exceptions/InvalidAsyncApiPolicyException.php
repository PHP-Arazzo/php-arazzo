<?php

declare(strict_types=1);

namespace Alama\Arazzo\Protocol\AsyncApi\Exceptions;

use InvalidArgumentException;

/**
 * Typed exception raised for invalid AsyncApiPolicy configuration values.
 */
final class InvalidAsyncApiPolicyException extends InvalidArgumentException
{
    public static function nonPositiveTimeout(int $timeoutMs): self
    {
        return new self("AsyncApiPolicy receiveTimeoutMs must be >= 1 ms, got {$timeoutMs}.");
    }
}
