<?php

declare(strict_types=1);

namespace Alama\Arazzo\Protocol\Rpc\Exceptions;

use Alama\Arazzo\Engine\Exceptions\EngineException;

/**
 * @internal stays out of the advertised contract; not part of the public API surface
 */
final class RpcCodecException extends EngineException
{
    public static function unsupportedWireType(int $wire): self
    {
        return new self(
            "Unsupported protobuf wire type {$wire} while decoding an RPC response.",
            '/',
            'rpc.unsupported_wire_type',
        );
    }

    public static function nonScalarFieldValue(string $name): self
    {
        return new self(
            "Non-scalar value for field '{$name}' cannot be wire-encoded.",
            '/',
            'rpc.non_scalar_field_value',
        );
    }

    public static function unsupportedFieldTypeFor(string $type, string $name): self
    {
        return new self(
            "Unsupported protobuf field type '{$type}' for field '{$name}'.",
            '/',
            'rpc.unsupported_field_type',
        );
    }

    public static function unsupportedFieldType(string $type): self
    {
        return new self(
            "Unsupported protobuf field type '{$type}'.",
            '/',
            'rpc.unsupported_field_type',
        );
    }

    public static function truncatedVarint(int $offset): self
    {
        return new self(
            "Truncated protobuf varint at byte offset {$offset} while decoding an RPC response.",
            '/',
            'rpc.truncated_varint',
        );
    }

    public static function overlongVarint(int $maxBytes): self
    {
        return new self(
            "Protobuf varint exceeds the {$maxBytes}-byte maximum while decoding an RPC response.",
            '/',
            'rpc.overlong_varint',
        );
    }

    public static function negativeLength(int $length): self
    {
        return new self(
            "Negative length-delimited field length ({$length}) while decoding an RPC response.",
            '/',
            'rpc.negative_length',
        );
    }

    public static function truncatedPayload(int $expected, int $remaining): self
    {
        return new self(
            "Truncated length-delimited protobuf field: expected {$expected} bytes, only {$remaining} remaining.",
            '/',
            'rpc.truncated_payload',
        );
    }

    public static function truncatedFixedWidth(int $width, int $remaining): self
    {
        return new self(
            "Truncated fixed-width protobuf field: expected {$width} bytes, only {$remaining} remaining.",
            '/',
            'rpc.truncated_fixed_width',
        );
    }
}
