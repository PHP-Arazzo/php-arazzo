<?php

declare(strict_types=1);

namespace Alama\Arazzo\Protocol\Rpc\Exceptions;

use Alama\Arazzo\Protocol\Rpc\Policy\RpcPolicy;
use InvalidArgumentException;

/**
 * Thrown when an {@see RpcPolicy} is constructed with invalid configuration values.
 */
final class InvalidRpcPolicyException extends InvalidArgumentException
{
    public static function emptyAllowedSchemes(): self
    {
        return new self('RpcPolicy requires at least one allowed URI scheme.');
    }

    public static function nonPositiveLimit(string $field, int|float $value): self
    {
        return new self("RpcPolicy field '{$field}' must be positive, got {$value}.");
    }

    public static function timeoutBelowConnect(float $timeout, float $connectTimeout): self
    {
        return new self(
            "RpcPolicy timeoutSeconds ({$timeout}s) cannot be less than connectTimeout ({$connectTimeout}s).",
        );
    }
}
