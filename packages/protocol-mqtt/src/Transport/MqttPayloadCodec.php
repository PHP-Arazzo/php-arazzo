<?php

declare(strict_types=1);

namespace Alama\Arazzo\Protocol\Mqtt\Transport;

use Alama\Arazzo\Protocol\Mqtt\Exceptions\MqttProtocolException;
use JsonException;

/**
 * Pure MQTT payload encoding/decoding and binding extraction helpers.
 *
 * @internal stays out of the advertised contract; not part of the public API surface
 */
final readonly class MqttPayloadCodec
{
    /**
     * @param  array<string, mixed>  $bindings
     * @return array<string, mixed>
     */
    public static function extractMqttBindings(array $bindings): array
    {
        $mqtt = $bindings['mqtt'] ?? [];
        if (!is_array($mqtt)) {
            return [];
        }

        /** @var array<string, mixed> $mqtt */
        return $mqtt;
    }

    /**
     * @param  array<string, mixed>  $mqttBindings
     */
    public static function resolveQos(array $mqttBindings, int $defaultQos): int
    {
        $raw = $mqttBindings['qos'] ?? $defaultQos;
        $qos = is_int($raw) ? $raw : (is_numeric($raw) ? (int) $raw : -1);

        if ($qos !== 0 && $qos !== 1) {
            throw MqttProtocolException::invalidMessage("unsupported QoS {$qos}; expected 0 or 1");
        }

        return $qos;
    }

    public static function encodePayload(mixed $payload): string
    {
        if (is_array($payload)) {
            try {
                return json_encode($payload, JSON_THROW_ON_ERROR);
            } catch (JsonException $e) {
                throw MqttProtocolException::invalidMessage('failed to JSON-encode outbound payload', $e);
            }
        }

        return match (true) {
            is_string($payload) => $payload,
            is_bool($payload) => $payload ? 'true' : 'false',
            is_scalar($payload) => (string) $payload,
            default => '',
        };
    }

    /**
     * @return array{0: mixed, 1: string}
     */
    public static function decodePayload(string $rawPayload): array
    {
        $trimmed = ltrim($rawPayload);
        if ($trimmed !== '' && ($trimmed[0] === '{' || $trimmed[0] === '[')) {
            try {
                $decoded = json_decode($rawPayload, true, 512, JSON_THROW_ON_ERROR);
                if (is_array($decoded)) {
                    return [$decoded, 'application/json'];
                }
            } catch (JsonException) {
                // Fall back to plain string when payload is not valid JSON.
            }
        }

        return [$rawPayload, 'text/plain'];
    }
}
