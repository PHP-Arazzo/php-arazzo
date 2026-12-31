<?php

declare(strict_types=1);

namespace Alama\Arazzo\Protocol\Mqtt\Exceptions;

use Alama\Arazzo\Engine\Exceptions\ExecutionException;
use Throwable;

/**
 * Thrown when an MQTT 3.1.1 broker rejects a handshake/subscription or sends a
 * malformed wire frame.
 */
final class MqttProtocolException extends ExecutionException
{
    public const string CODE_CONNECTION_REFUSED = 'mqtt.connection_refused';

    public const string CODE_MALFORMED_PACKET = 'mqtt.malformed_packet';

    public const string CODE_UNEXPECTED_PACKET = 'mqtt.unexpected_packet';

    public const string CODE_SUBSCRIPTION_REJECTED = 'mqtt.subscription_rejected';

    public const string CODE_INVALID_MESSAGE = 'mqtt.invalid_message';

    public static function connectionRefused(int $returnCode): self
    {
        $reason = match ($returnCode) {
            0x01 => 'unacceptable protocol version',
            0x02 => 'identifier rejected',
            0x03 => 'server unavailable',
            0x04 => 'bad user name or password',
            0x05 => 'not authorized',
            default => "unknown return code 0x{$returnCode}",
        };

        return new self(
            sprintf('MQTT broker refused connection (CONNACK code 0x%02X: %s).', $returnCode, $reason),
            '/',
            self::CODE_CONNECTION_REFUSED,
        );
    }

    public static function malformedPacket(string $reason): self
    {
        return new self(
            "Malformed MQTT 3.1.1 wire packet: {$reason}.",
            '/',
            self::CODE_MALFORMED_PACKET,
        );
    }

    public static function truncatedPacket(int $expected, int $actual): self
    {
        return new self(
            "Truncated MQTT 3.1.1 packet: expected {$expected} bytes, received {$actual}.",
            '/',
            self::CODE_MALFORMED_PACKET,
        );
    }

    public static function unexpectedPacket(string $expected, int $actualType): self
    {
        return new self(
            "Expected MQTT {$expected} packet, received packet type {$actualType}.",
            '/',
            self::CODE_UNEXPECTED_PACKET,
        );
    }

    public static function subscriptionRejected(string $topicFilter): self
    {
        return new self(
            "MQTT broker rejected subscription for topic filter '{$topicFilter}' (SUBACK 0x80).",
            '/',
            self::CODE_SUBSCRIPTION_REJECTED,
        );
    }

    public static function invalidMessage(string $reason, ?Throwable $previous = null): self
    {
        return new self(
            "Invalid MQTT message configuration: {$reason}.",
            '/',
            self::CODE_INVALID_MESSAGE,
            $previous,
        );
    }

    public function getErrorCode(): string
    {
        return $this->codeId;
    }
}
