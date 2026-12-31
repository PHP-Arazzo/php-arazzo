<?php

declare(strict_types=1);

namespace Alama\Arazzo\Protocol\Mqtt\Exceptions;

use Alama\Arazzo\Protocol\Mqtt\Policy\MqttPolicy;
use InvalidArgumentException;

/**
 * Thrown when an {@see MqttPolicy} is constructed with invalid configuration values.
 */
final class InvalidMqttPolicyException extends InvalidArgumentException
{
    public static function emptyAllowedSchemes(): self
    {
        return new self('MqttPolicy requires at least one allowed URI scheme.');
    }

    public static function nonPositiveLimit(string $field, int|float $value): self
    {
        return new self("MqttPolicy field '{$field}' must be positive, got {$value}.");
    }

    public static function invalidQos(int $qos): self
    {
        return new self("MqttPolicy defaultQos must be 0 or 1, got {$qos}.");
    }

    public static function invalidKeepAlive(int $seconds): self
    {
        return new self("MqttPolicy keepAliveSeconds must be between 0 and 65535, got {$seconds}.");
    }
}
