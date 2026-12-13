<?php

declare(strict_types=1);

namespace Alama\Arazzo\Protocol\Rpc\Exceptions;

use Alama\Arazzo\Protocol\Rpc\Policy\RpcOutboundSafetyPolicy;
use InvalidArgumentException;

/**
 * Thrown when an {@see RpcOutboundSafetyPolicy}
 * is constructed with invalid configuration values.
 */
final class InvalidRpcPolicyException extends InvalidArgumentException
{
    public static function emptyAllowedSchemes(): self
    {
        return new self('RpcOutboundSafetyPolicy requires at least one allowed URI scheme.');
    }
}
