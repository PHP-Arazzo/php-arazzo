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

    public static function unsupportedScheme(string $scheme): self
    {
        return new self("MqttPolicy scheme '{$scheme}' is not supported; allowed values are 'mqtt' and 'mqtts'.");
    }

    public static function emptyNormalizedHostList(string $field): self
    {
        return new self("MqttPolicy field '{$field}' must contain at least one valid host entry when specified.");
    }

    public static function nonPositiveLimit(string $field, int|float $value): self
    {
        return new self("MqttPolicy field '{$field}' must be positive, got {$value}.");
    }

    public static function nonFiniteLimit(string $field, float $value): self
    {
        return new self("MqttPolicy field '{$field}' must be finite, got {$value}.");
    }

    public static function limitTooLarge(string $field, int $value, int $max): self
    {
        return new self("MqttPolicy field '{$field}' must not exceed {$max}, got {$value}.");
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
