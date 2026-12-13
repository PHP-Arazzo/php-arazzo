<?php

declare(strict_types=1);

namespace Alama\Arazzo\Protocol\Rpc\Protocol;

use Alama\Arazzo\Protocol\Rpc\Exceptions\RpcCodecException;

/**
 * Low-level protobuf binary wire primitives with strict varint and
 * remaining-byte bounds checks.
 *
 * @internal stays out of the advertised contract; not part of the public API surface
 */
final class RpcWirePrimitives
{
    private const MAX_VARINT_BYTES = 10;

    private const MAX_VARINT_SHIFT = 63;

    public static function zigzagEncode(int $value): int
    {
        return ($value << 1) ^ ($value >> 63);
    }

    public static function zigzagDecode(int $value): int
    {
        return self::unsignedShiftRight($value, 1) ^ -($value & 1);
    }

    public static function writeVarint(int $value): string
    {
        $bytes = '';

        if ($value < 0) {
            // Negative values are encoded as the 64-bit two's complement low
            // 10 bytes (protobuf int32/int64 grammar).
            for ($i = 0; $i < 9; $i++) {
                $bytes .= chr(($value & 0x7F) | 0x80);
                $value = self::unsignedShiftRight($value, 7);
            }

            return $bytes.chr($value & 0x7F);
        }

        do {
            $byte = $value & 0x7F;
            $value >>= 7;
            $bytes .= chr($value === 0 ? $byte : $byte | 0x80);
        } while ($value !== 0);

        return $bytes;
    }

    public static function readVarint(string $bytes, int &$offset): int
    {
        $totalLength = strlen($bytes);
        $result = 0;
        $shift = 0;

        while (true) {
            if ($offset >= $totalLength) {
                throw RpcCodecException::truncatedVarint($offset);
            }

            $byte = ord($bytes[$offset++]);
            if ($shift >= self::MAX_VARINT_SHIFT && $byte > 0x01) {
                throw RpcCodecException::overlongVarint(self::MAX_VARINT_BYTES);
            }

            $result |= ($byte & 0x7F) << $shift;
            if (($byte & 0x80) === 0) {
                return $result;
            }
            $shift += 7;
        }
    }

    /**
     * Reads a wire-type-2 length-delimited payload (string/bytes/packed/message).
     */
    public static function readLengthDelimited(string $bytes, int &$offset): string
    {
        $length = self::readVarint($bytes, $offset);
        if ($length < 0) {
            throw RpcCodecException::negativeLength($length);
        }

        $remaining = strlen($bytes) - $offset;
        if ($length > $remaining) {
            throw RpcCodecException::truncatedPayload($length, $remaining);
        }

        $value = substr($bytes, $offset, $length);
        $offset += $length;

        return $value;
    }

    /**
     * Reads an exact fixed-width byte slice (4 or 8 bytes) and advances past it.
     */
    public static function readFixedBytes(string $bytes, int &$offset, int $width): string
    {
        $remaining = strlen($bytes) - $offset;
        if ($width > $remaining) {
            throw RpcCodecException::truncatedFixedWidth($width, $remaining);
        }

        $slice = substr($bytes, $offset, $width);
        $offset += $width;

        return $slice;
    }

    public static function unpackFloat(string $format, string $bytes): float
    {
        $unpacked = unpack($format, $bytes);
        if ($unpacked === false || (!is_int($unpacked[1]) && !is_float($unpacked[1]))) {
            throw RpcCodecException::truncatedFixedWidth(strlen($bytes), strlen($bytes));
        }

        return (float) $unpacked[1];
    }

    public static function unpackInt(string $format, string $bytes): int
    {
        $unpacked = unpack($format, $bytes);
        if ($unpacked === false || !is_int($unpacked[1])) {
            throw RpcCodecException::truncatedFixedWidth(strlen($bytes), strlen($bytes));
        }

        return $unpacked[1];
    }

    public static function unpackSignedInt32(string $bytes): int
    {
        return (self::unpackInt('V', $bytes) << 32) >> 32;
    }

    /**
     * Unsigned 64-bit right shift of a two's-complement int.
     */
    private static function unsignedShiftRight(int $value, int $shift): int
    {
        if ($value >= 0) {
            return $value >> $shift;
        }

        return ($value >> $shift) & (PHP_INT_MAX >> ($shift - 1));
    }
}
