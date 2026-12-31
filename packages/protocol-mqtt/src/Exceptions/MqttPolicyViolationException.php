<?php

declare(strict_types=1);

namespace Alama\Arazzo\Protocol\Mqtt\Exceptions;

use Alama\Arazzo\Engine\Exceptions\ExecutionException;
use Alama\Arazzo\Protocol\Mqtt\Policy\MqttPolicy;

/**
 * Thrown when an outbound MQTT connection or wire packet violates the configured
 * {@see MqttPolicy} safety bounds.
 */
final class MqttPolicyViolationException extends ExecutionException
{
    public const string CODE_SCHEME_REFUSED = 'mqtt.scheme_refused';

    public const string CODE_DENIED_HOST = 'mqtt.denied_host';

    public const string CODE_INVALID_TARGET = 'mqtt.invalid_target';

    public const string CODE_PACKET_TOO_LARGE = 'mqtt.packet_too_large';

    public static function schemeRefused(string $url, string $scheme): self
    {
        return new self(
            "Outbound MQTT target '{$url}' uses disallowed URI scheme '{$scheme}'.",
            '/',
            self::CODE_SCHEME_REFUSED,
        );
    }

    public static function deniedHost(string $url, string $host, string $reason): self
    {
        return new self(
            "Outbound MQTT target '{$url}' (host '{$host}') was refused by network policy: {$reason}.",
            '/',
            self::CODE_DENIED_HOST,
        );
    }

    public static function unresolvableHost(string $host): self
    {
        return new self(
            "Outbound MQTT host '{$host}' could not be resolved to any IP address.",
            '/',
            self::CODE_DENIED_HOST,
        );
    }

    public static function invalidTarget(string $url, string $reason): self
    {
        return new self(
            "Outbound MQTT target '{$url}' is invalid: {$reason}.",
            '/',
            self::CODE_INVALID_TARGET,
        );
    }

    public static function packetTooLarge(string $url, int $maxBytes): self
    {
        return new self(
            "MQTT packet on '{$url}' exceeded the {$maxBytes}-byte policy limit.",
            '/',
            self::CODE_PACKET_TOO_LARGE,
        );
    }

    public function getErrorCode(): string
    {
        return $this->codeId;
    }
}
