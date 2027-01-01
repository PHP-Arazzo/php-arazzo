<?php

declare(strict_types=1);

namespace Alama\Arazzo\Protocol\Mqtt\Wire;

use Alama\Arazzo\Protocol\Mqtt\Exceptions\MqttProtocolException;

/**
 * Pure MQTT 3.1.1 UTF-8 length-prefixed string and variable-length remaining
 * length (§2.2.3) wire helpers.
 *
 * @internal stays out of the advertised contract; not part of the public API surface
 */
final readonly class MqttWireString
{
    public const int MAX_REMAINING_LENGTH = 268_435_455;

    public const int MAX_STRING_BYTES = 65_535;

    public static function encodeString(string $value): string
    {
        if (str_contains($value, "\0")) {
            throw MqttProtocolException::malformedPacket('UTF-8 string must not contain null bytes');
        }

        if (preg_match('//u', $value) !== 1) {
            throw MqttProtocolException::malformedPacket('string is not valid UTF-8');
        }

        return self::encodeBinary($value);
    }

    public static function encodeBinary(string $value): string
    {
        $length = strlen($value);
        if ($length > self::MAX_STRING_BYTES) {
            throw MqttProtocolException::malformedPacket("length-prefixed field exceeds 65535 bytes ({$length})");
        }

        return pack('n', $length).$value;
    }

    /**
     * @return array{0: string, 1: int} [decodedString, nextOffset]
     */
    public static function decodeString(string $buffer, int $offset, int $totalLen): array
    {
        if ($offset + 2 > $totalLen) {
            throw MqttProtocolException::truncatedPacket($offset + 2, $totalLen);
        }

        $length = self::unpackUint16(substr($buffer, $offset, 2));
        $nextOffset = $offset + 2 + $length;

        if ($nextOffset > $totalLen) {
            throw MqttProtocolException::truncatedPacket($nextOffset, $totalLen);
        }

        $value = substr($buffer, $offset + 2, $length);
        if (str_contains($value, "\0") || preg_match('//u', $value) !== 1) {
            throw MqttProtocolException::malformedPacket('decoded MQTT UTF-8 string is invalid or contains null bytes');
        }

        return [$value, $nextOffset];
    }

    public static function encodeRemainingLength(int $length): string
    {
        if ($length < 0 || $length > self::MAX_REMAINING_LENGTH) {
            throw MqttProtocolException::malformedPacket("remaining length {$length} is out of MQTT 3.1.1 bounds");
        }

        $encoded = '';
        do {
            $digit = $length % 128;
            $length = intdiv($length, 128);
            if ($length > 0) {
                $digit |= 0x80;
            }
            $encoded .= chr($digit);
        } while ($length > 0);

        return $encoded;
    }

    /**
     * @return array{0: int, 1: int} [remainingLength, headerBytesConsumed]
     */
    public static function decodeRemainingLength(string $bytes, int $offset = 0): array
    {
        $total = strlen($bytes);
        $multiplier = 1;
        $value = 0;

        for ($i = 0; $i < 4; $i++) {
            $pos = $offset + $i;
            if ($pos >= $total) {
                throw MqttProtocolException::truncatedPacket($pos + 1, $total);
            }

            $byte = ord($bytes[$pos]);
            $value += ($byte & 0x7F) * $multiplier;

            if (($byte & 0x80) === 0) {
                return [$value, $i + 1];
            }

            $multiplier *= 128;
        }

        throw MqttProtocolException::malformedPacket('remaining length exceeds 4 bytes');
    }

    public static function unpackUint16(string $bytes): int
    {
        $unpacked = unpack('n', $bytes);
        $value = is_array($unpacked) ? ($unpacked[1] ?? 0) : 0;

        return is_int($value) ? $value : 0;
    }
}
