<?php

declare(strict_types=1);

namespace Alama\Arazzo\Protocol\Rpc\Protocol;

use Alama\Arazzo\Protocol\Rpc\Exceptions\RpcCodecException;

/**
 * Minimal protobuf wire codec (plan F5.1): binary encode/decode of scalar
 * message fields plus the 5-byte gRPC message framing used by the
 * grpc/grpc-web variants.
 *
 * Supports proto3 scalar field types — int32/uint32/int64/uint64/sint32/sint64/
 * bool/string/bytes/double/float/fixed32/fixed64/sfixed32/sfixed64 — with
 * proto3 packed and unpacked `repeated` cardinality and last-one-wins scalar
 * merge semantics. Encoding an unsupported type throws rather than emitting
 * wrong bytes; decoding skips unknown fields, unexpected wire types, and
 * nested-message fields (standard protobuf "skip unknown" behaviour). Both
 * grpc styles use flag byte 0x00 for uncompressed data frames; gRPC-Web also
 * supports flag byte 0x80 for uncompressed trailer frames — compressed or
 * unknown flags short-circuit unframing.
 *
 * @internal stays out of the advertised contract; not part of the public API surface
 */
final class RpcMessageCodec
{
    /** @var array<string, int> */
    private const WIRE_TYPES = [
        'int32' => 0,
        'int64' => 0,
        'uint32' => 0,
        'uint64' => 0,
        'sint32' => 0,
        'sint64' => 0,
        'bool' => 0,
        'double' => 1,
        'fixed64' => 1,
        'sfixed64' => 1,
        'string' => 2,
        'bytes' => 2,
        'float' => 5,
        'fixed32' => 5,
        'sfixed32' => 5,
    ];

    /**
     * @param  list<array{name: string, type: string, number: int, repeated: bool}>  $fields
     * @param  array<string, mixed>  $values
     */
    public function encodeBinary(array $fields, array $values): string
    {
        $bytes = '';

        foreach ($fields as $field) {
            if (!array_key_exists($field['name'], $values)) {
                continue;
            }

            $bytes .= self::encodeField($field, $values[$field['name']]);
        }

        return $bytes;
    }

    /**
     * @param  list<array{name: string, type: string, number: int, repeated: bool}>  $fields
     * @return array<string, mixed>
     */
    public function decodeBinary(array $fields, string $bytes): array
    {
        $byNumber = array_column($fields, null, 'number');

        $offset = 0;
        $length = strlen($bytes);
        $values = [];
        /** @var array<string, list<mixed>> $repeated */
        $repeated = [];

        while ($offset < $length) {
            $tag = RpcWirePrimitives::readVarint($bytes, $offset);
            $wire = $tag & 7;
            $raw = self::readRawWireValue($wire, $bytes, $offset);
            $field = $byNumber[$tag >> 3] ?? null;

            if ($field === null || !isset(self::WIRE_TYPES[$field['type']])) {
                continue;
            }

            self::assignDecodedField($field, $wire, $raw, $values, $repeated);
        }

        return $values + $repeated;
    }

    /**
     * Prefixes a message with the 5-byte gRPC frame (flag 0 + big-endian length).
     */
    public function frame(string $message): string
    {
        return "\x00".pack('N', strlen($message)).$message;
    }

    /**
     * Returns the first gRPC data frame's message payload, or null when the
     * body is empty, malformed, compressed, or carries only trailer frames.
     */
    public function unframe(string $framed): ?string
    {
        return $this->unframeWithTrailers($framed)['message'] ?? null;
    }

    /**
     * Parses a sequence of 5-byte length-prefixed gRPC / gRPC-Web frames into
     * the first uncompressed data payload (flag 0x00) and merged trailer headers
     * from any 0x80 trailer frames. Returns null on empty, truncated,
     * compressed (0x01/0x81), or unknown-flag frame input.
     *
     * @return array{message: ?string, trailers: array<string, string>}|null
     */
    public function unframeWithTrailers(string $framed): ?array
    {
        $total = strlen($framed);
        if ($total === 0) {
            return null;
        }

        $offset = 0;
        $message = null;
        $trailers = [];

        while ($offset < $total) {
            $frame = self::readNextFrame($framed, $offset, $total);
            if ($frame === null) {
                return null;
            }

            if ($frame['flag'] === 0x00) {
                $message ??= $frame['payload'];

                continue;
            }

            if ($frame['flag'] !== 0x80) {
                return null;
            }

            preg_match_all('/^[ \t]*([^:\s][^:\r\n]*):(.*)$/m', $frame['payload'], $matches);
            $names = array_map(static fn (string $k): string => strtolower(trim($k)), $matches[1]);
            $trailers = array_merge($trailers, array_combine($names, array_map(trim(...), $matches[2])));
        }

        return ['message' => $message, 'trailers' => $trailers];
    }

    /**
     * Reads one 5-byte length-prefixed gRPC frame starting at `$offset`.
     *
     * @return array{flag: int, payload: string}|null
     */
    private static function readNextFrame(string $framed, int &$offset, int $total): ?array
    {
        if ($total - $offset < 5) {
            return null;
        }

        $flag = ord($framed[$offset]);
        $length = RpcWirePrimitives::unpackInt('N', substr($framed, $offset + 1, 4));
        $offset += 5;

        if ($length > $total - $offset) {
            return null;
        }

        $payload = substr($framed, $offset, $length);
        $offset += $length;

        return ['flag' => $flag, 'payload' => $payload];
    }

    /**
     * @param  array{name: string, type: string, number: int, repeated: bool}  $field
     */
    private static function encodeField(array $field, mixed $value): string
    {
        if (!$field['repeated']) {
            return self::encodeTaggedScalar($field['type'], $field['number'], $value, $field['name']);
        }

        $items = (array) $value;
        if ($items === []) {
            return '';
        }

        $wire = self::WIRE_TYPES[$field['type']] ?? null;
        if ($wire === null) {
            throw RpcCodecException::unsupportedFieldTypeFor($field['type'], $field['name']);
        }

        if ($wire !== 2) {
            return self::encodePacked($field['type'], $field['number'], $items, $field['name']);
        }

        $out = '';
        foreach ($items as $item) {
            $out .= self::encodeTaggedScalar($field['type'], $field['number'], $item, $field['name']);
        }

        return $out;
    }

    /**
     * @param  array<array-key, mixed>  $items
     */
    private static function encodePacked(string $type, int $number, array $items, string $name): string
    {
        $payload = '';
        foreach ($items as $item) {
            $payload .= self::encodeValue($type, $item, $name);
        }

        $tag = RpcWirePrimitives::writeVarint(($number << 3) | 2);

        return $tag.RpcWirePrimitives::writeVarint(strlen($payload)).$payload;
    }

    private static function encodeTaggedScalar(string $type, int $number, mixed $value, string $name): string
    {
        $encoded = self::encodeValue($type, $value, $name);
        $tag = RpcWirePrimitives::writeVarint(($number << 3) | self::WIRE_TYPES[$type]);

        return $tag.$encoded;
    }

    private static function encodeValue(string $type, mixed $value, string $name): string
    {
        if (!is_scalar($value)) {
            throw RpcCodecException::nonScalarFieldValue($name);
        }

        return match ($type) {
            'int32', 'int64', 'uint32', 'uint64', 'bool' => RpcWirePrimitives::writeVarint((int) $value),
            'sint32', 'sint64' => RpcWirePrimitives::writeVarint(RpcWirePrimitives::zigzagEncode((int) $value)),
            'string', 'bytes' => RpcWirePrimitives::writeVarint(strlen((string) $value)).(string) $value,
            'double' => pack('e', (float) $value),
            'float' => pack('g', (float) $value),
            'fixed32', 'sfixed32' => pack('V', (int) $value),
            'fixed64', 'sfixed64' => pack('P', (int) $value),
            default => throw RpcCodecException::unsupportedFieldTypeFor($type, $name),
        };
    }

    private static function readRawWireValue(int $wire, string $bytes, int &$offset): int|string
    {
        return match ($wire) {
            0 => RpcWirePrimitives::readVarint($bytes, $offset),
            1 => RpcWirePrimitives::readFixedBytes($bytes, $offset, 8),
            2 => RpcWirePrimitives::readLengthDelimited($bytes, $offset),
            5 => RpcWirePrimitives::readFixedBytes($bytes, $offset, 4),
            default => throw RpcCodecException::unsupportedWireType($wire),
        };
    }

    /**
     * @param  array{name: string, type: string, number: int, repeated: bool}  $field
     * @param  array<string, mixed>  $values
     * @param  array<string, list<mixed>>  $repeated
     */
    private static function assignDecodedField(
        array $field,
        int $wire,
        int|string $raw,
        array &$values,
        array &$repeated,
    ): void {
        $expectedWire = self::WIRE_TYPES[$field['type']];

        if ($field['repeated'] && $wire === 2 && $expectedWire !== 2 && is_string($raw)) {
            foreach (self::decodePackedValues($field['type'], $expectedWire, $raw) as $item) {
                $repeated[$field['name']][] = $item;
            }

            return;
        }

        if ($wire !== $expectedWire) {
            return;
        }

        $value = self::interpretScalar($field['type'], $raw);

        if ($field['repeated']) {
            $repeated[$field['name']][] = $value;

            return;
        }

        $values[$field['name']] = $value;
    }

    /**
     * @return list<int|float|bool|string>
     */
    private static function decodePackedValues(string $type, int $elemWire, string $payload): array
    {
        $items = [];
        $offset = 0;
        $length = strlen($payload);

        while ($offset < $length) {
            $raw = self::readRawWireValue($elemWire, $payload, $offset);
            $items[] = self::interpretScalar($type, $raw);
        }

        return $items;
    }

    private static function interpretScalar(string $type, int|string $raw): int|float|bool|string
    {
        return match ($type) {
            'sint32', 'sint64' => RpcWirePrimitives::zigzagDecode((int) $raw),
            'bool' => (bool) $raw,
            'string', 'bytes' => (string) $raw,
            'double' => RpcWirePrimitives::unpackFloat('e', (string) $raw),
            'float' => RpcWirePrimitives::unpackFloat('g', (string) $raw),
            'fixed32' => RpcWirePrimitives::unpackInt('V', (string) $raw),
            'sfixed32' => RpcWirePrimitives::unpackSignedInt32((string) $raw),
            'fixed64', 'sfixed64' => RpcWirePrimitives::unpackInt('P', (string) $raw),
            default => (int) $raw,
        };
    }
}
