<?php

declare(strict_types=1);

namespace Alama\Arazzo\Protocol\Soap\Exceptions;

use Alama\Arazzo\Protocol\Soap\Policy\SoapPolicy;
use InvalidArgumentException;

/**
 * Thrown when a {@see SoapPolicy} is
 * constructed with invalid configuration values.
 */
final class InvalidSoapPolicyException extends InvalidArgumentException
{
    public static function emptyAllowedSchemes(): self
    {
        return new self('SoapPolicy requires at least one allowed URI scheme.');
    }
}
