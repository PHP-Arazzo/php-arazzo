<?php

declare(strict_types=1);

namespace Alama\Arazzo\Tests\Protocol\Rpc\Protocol;

use Alama\Arazzo\Protocol\Rpc\Exceptions\RpcCodecException;
use Alama\Arazzo\Protocol\Rpc\Protocol\RpcMessageCodec;
use RuntimeException;

/**
 * @return list<array{name: string, type: string, number: int, repeated: bool}>
 */
function adderFields(): array
{
    return [
        ['name' => 'a', 'type' => 'int32', 'number' => 1, 'repeated' => false],
        ['name' => 'b', 'type' => 'int32', 'number' => 2, 'repeated' => false],
    ];
}

it('encodes an int32 message to the expected protobuf bytes', function (): void {
    $codec = new RpcMessageCodec();

    expect(bin2hex($codec->encodeBinary(adderFields(), ['a' => 5, 'b' => 3])))->toBe('08051003');
});

it('round-trips a scalar message through binary encode and decode', function (): void {
    $fields = [
        ['name' => 'a', 'type' => 'int32', 'number' => 1, 'repeated' => false],
        ['name' => 'b', 'type' => 'sint64', 'number' => 2, 'repeated' => false],
        ['name' => 'label', 'type' => 'string', 'number' => 3, 'repeated' => false],
        ['name' => 'ratio', 'type' => 'double', 'number' => 4, 'repeated' => false],
        ['name' => 'ok', 'type' => 'bool', 'number' => 5, 'repeated' => false],
        ['name' => 'score', 'type' => 'float', 'number' => 6, 'repeated' => false],
    ];
    $values = ['a' => -1, 'b' => -3, 'label' => 'hi', 'ratio' => 2.5, 'ok' => true, 'score' => 1.5];

    $codec = new RpcMessageCodec();
    $decoded = $codec->decodeBinary($fields, $codec->encodeBinary($fields, $values));

    expect($decoded)->toMatchArray(['a' => -1, 'b' => -3, 'label' => 'hi', 'ok' => true]);
    expect($decoded['ratio'])->toBe(2.5);
    expect($decoded['score'])->toBe(1.5);
});

it('encodes repeated numeric fields packed in proto3 and decodes both packed and unpacked lists', function (): void {
    $fields = [
        ['name' => 'ids', 'type' => 'int32', 'number' => 1, 'repeated' => true],
    ];

    $codec = new RpcMessageCodec();
    $encoded = $codec->encodeBinary($fields, ['ids' => [7, 8, 9]]);

    expect(bin2hex($encoded))->toBe('0a03070809');
    expect($codec->decodeBinary($fields, $encoded))->toBe(['ids' => [7, 8, 9]]);
    expect($codec->decodeBinary($fields, (string) hex2bin('080708080809')))->toBe(['ids' => [7, 8, 9]]);
    expect($codec->encodeBinary($fields, ['ids' => []]))->toBe('');
});

it('encodes repeated string fields as keyed repetitions and decodes them into lists', function (): void {
    $fields = [
        ['name' => 'tags', 'type' => 'string', 'number' => 1, 'repeated' => true],
    ];

    $codec = new RpcMessageCodec();
    $encoded = $codec->encodeBinary($fields, ['tags' => ['a', 'b']]);

    expect(bin2hex($encoded))->toBe('0a01610a0162');
    expect($codec->decodeBinary($fields, $encoded))->toBe(['tags' => ['a', 'b']]);
});

it('skips unknown fields and unknown wire types are tolerated via skip', function (): void {
    $fields = [['name' => 'a', 'type' => 'int32', 'number' => 1, 'repeated' => false]];

    // Field 99 (len-delimited) interleaved, plus -1 as int32 → only `a` materialises.
    $bytes = "\x08\x05\x9a\x06\x03abc\x10\x03";

    $codec = new RpcMessageCodec();

    expect($codec->decodeBinary($fields, $bytes))->toBe(['a' => 5]);
});

it('frames and unframes messages with the grpc 5-byte prefix', function (): void {
    $codec = new RpcMessageCodec();
    $message = "\x08\x05\x10\x03";

    $framed = $codec->frame($message);
    expect(bin2hex($framed))->toBe('000000000408051003');
    expect($codec->unframe($framed))->toBe($message);
    expect($codec->unframe(''))->toBeNull();
    expect($codec->unframe("\x00\x00\x00\x00"))->toBeNull();
    // compressed frames (flag != 0) are refused
    expect($codec->unframe("\x01\x00\x00\x00\x00"))->toBeNull();
    // truncated payload length is refused
    expect($codec->unframe("\x00\x00\x00\x00\x05abc"))->toBeNull();
});

it('unframes grpc-web 0x00 data and 0x80 trailer frames while rejecting compressed or truncated frames', function (): void {
    $codec = new RpcMessageCodec();
    $message = "\x08\x05\x10\x03";
    $trailerPayload = "Grpc-Status: 7\r\nGrpc-Message: denied: scope\r\n  : skipped\r\nmalformed\r\n";
    $trailerFrame = "\x80".pack('N', strlen($trailerPayload)).$trailerPayload;

    expect($codec->unframeWithTrailers($codec->frame($message).$trailerFrame))->toBe([
        'message' => $message,
        'trailers' => [
            'grpc-status' => '7',
            'grpc-message' => 'denied: scope',
        ],
    ]);

    // Trailers-only response produces null message and parsed trailer map.
    expect($codec->unframeWithTrailers($trailerFrame))->toBe([
        'message' => null,
        'trailers' => [
            'grpc-status' => '7',
            'grpc-message' => 'denied: scope',
        ],
    ]);
    expect($codec->unframe($trailerFrame))->toBeNull();

    // Compressed trailer (0x81), unknown flag (0x02), empty, and truncated trailer frames are refused.
    expect($codec->unframeWithTrailers(''))->toBeNull();
    expect($codec->unframeWithTrailers("\x81\x00\x00\x00\x00"))->toBeNull();
    expect($codec->unframeWithTrailers("\x02\x00\x00\x00\x00"))->toBeNull();
    expect($codec->unframeWithTrailers($codec->frame($message)."\x80\x00\x00"))->toBeNull();
});

it('throws when encoding an unsupported field type', function (): void {
    $fields = [
        ['name' => 'nested', 'type' => 'AddRequest', 'number' => 1, 'repeated' => false],
    ];

    (new RpcMessageCodec())->encodeBinary($fields, ['nested' => 'x']);
})->throws(RuntimeException::class, 'AddRequest');

it('rejects overlong and truncated varints', function (string $payload, string $expectedCode): void {
    $codec = new RpcMessageCodec();

    try {
        $codec->decodeBinary(adderFields(), $payload);
        test()->fail('Expected RpcCodecException to be thrown.');
    } catch (RpcCodecException $e) {
        expect($e->codeId)->toBe($expectedCode);
    }
})->with([
    'overlong 12-byte varint (S1)' => ["\x08".str_repeat("\x80", 12), 'rpc.overlong_varint'],
    'overlong 11-byte terminated varint' => ["\x08".str_repeat("\x80", 10)."\x00", 'rpc.overlong_varint'],
    '10-byte varint overflowing 64-bit int' => ["\x08".str_repeat("\x80", 9)."\x02", 'rpc.overlong_varint'],
    'truncated tag varint' => ["\x80", 'rpc.truncated_varint'],
    'EOF immediately after tag' => ["\x08", 'rpc.truncated_varint'],
    'truncated multi-byte value varint' => ["\x08\x80\x80", 'rpc.truncated_varint'],
]);

it('decodes valid 10-byte negative varints and empty length-delimited fields', function (): void {
    $fields = [
        ['name' => 'a', 'type' => 'int32', 'number' => 1, 'repeated' => false],
        ['name' => 'label', 'type' => 'string', 'number' => 3, 'repeated' => false],
    ];
    $codec = new RpcMessageCodec();

    // Field 1 = -1 (10-byte negative varint), Field 3 = "" (zero-length at EOF)
    $bytes = "\x08\xff\xff\xff\xff\xff\xff\xff\xff\xff\x01\x1a\x00";

    expect($codec->decodeBinary($fields, $bytes))->toBe(['a' => -1, 'label' => '']);
});

it('rejects negative and truncated length-delimited fields', function (string $payload, string $expectedCode): void {
    $fields = [
        ['name' => 'label', 'type' => 'string', 'number' => 1, 'repeated' => false],
    ];
    $codec = new RpcMessageCodec();

    try {
        $codec->decodeBinary($fields, $payload);
        test()->fail('Expected RpcCodecException to be thrown.');
    } catch (RpcCodecException $e) {
        expect($e->codeId)->toBe($expectedCode);
    }
})->with([
    'negative length -2 (S2)' => ["\x0a\xfe\xff\xff\xff\xff\xff\xff\xff\xff\x01", 'rpc.negative_length'],
    'negative length -11 (offset reset infinite loop)' => ["\x0a\xf5\xff\xff\xff\xff\xff\xff\xff\xff\x01", 'rpc.negative_length'],
    'negative length PHP_INT_MIN' => ["\x0a\x80\x80\x80\x80\x80\x80\x80\x80\x80\x01", 'rpc.negative_length'],
    'truncated length-delimited payload' => ["\x0a\x05abc", 'rpc.truncated_payload'],
    'huge positive length PHP_INT_MAX' => ["\x0a\xff\xff\xff\xff\xff\xff\xff\xff\x7f", 'rpc.truncated_payload'],
]);

it('rejects truncated fixed-width 64-bit and 32-bit fields', function (string $payload): void {
    $fields = [
        ['name' => 'ratio', 'type' => 'double', 'number' => 4, 'repeated' => false],
        ['name' => 'score', 'type' => 'float', 'number' => 6, 'repeated' => false],
    ];
    $codec = new RpcMessageCodec();

    try {
        $codec->decodeBinary($fields, $payload);
        test()->fail('Expected RpcCodecException to be thrown.');
    } catch (RpcCodecException $e) {
        expect($e->codeId)->toBe('rpc.truncated_fixed_width');
    }
})->with([
    'truncated 64-bit double (3 of 8 bytes)' => ["\x21\x01\x02\x03"],
    'EOF before 64-bit double' => ["\x21"],
    'truncated 32-bit float (2 of 4 bytes)' => ["\x35\x01\x02"],
    'EOF before 32-bit float' => ["\x35"],
]);

it('handles every truncated prefix of a valid multi-field message safely without warnings', function (): void {
    $fields = [
        ['name' => 'a', 'type' => 'int32', 'number' => 1, 'repeated' => false],
        ['name' => 'b', 'type' => 'sint64', 'number' => 2, 'repeated' => false],
        ['name' => 'label', 'type' => 'string', 'number' => 3, 'repeated' => false],
        ['name' => 'ratio', 'type' => 'double', 'number' => 4, 'repeated' => false],
        ['name' => 'score', 'type' => 'float', 'number' => 6, 'repeated' => false],
    ];
    $codec = new RpcMessageCodec();
    $valid = $codec->encodeBinary($fields, [
        'a' => -1,
        'b' => -300,
        'label' => 'hello world',
        'ratio' => 3.14159,
        'score' => 2.5,
    ]);

    $rejected = 0;
    for ($len = 1; $len < strlen($valid); $len++) {
        $prefix = substr($valid, 0, $len);

        try {
            $decoded = $codec->decodeBinary($fields, $prefix);
            expect($decoded)->toBeArray();
        } catch (RpcCodecException) {
            $rejected++;
        }
    }

    expect($rejected)->toBeGreaterThan(0);
});

it('decodes proto3 packed repeated numeric fields', function (): void {
    $fields = [
        ['name' => 'ids', 'type' => 'int32', 'number' => 1, 'repeated' => true],
        ['name' => 'flags', 'type' => 'bool', 'number' => 2, 'repeated' => true],
        ['name' => 'deltas', 'type' => 'sint64', 'number' => 3, 'repeated' => true],
        ['name' => 'f32', 'type' => 'fixed32', 'number' => 4, 'repeated' => true],
        ['name' => 'sf32', 'type' => 'sfixed32', 'number' => 5, 'repeated' => true],
        ['name' => 'f64', 'type' => 'fixed64', 'number' => 6, 'repeated' => true],
        ['name' => 'sf64', 'type' => 'sfixed64', 'number' => 7, 'repeated' => true],
        ['name' => 'floats', 'type' => 'float', 'number' => 8, 'repeated' => true],
        ['name' => 'doubles', 'type' => 'double', 'number' => 9, 'repeated' => true],
    ];
    $codec = new RpcMessageCodec();

    // S1: wire-type-2 packed repeated int32 [10, 20, 30]
    $packedInt32 = "\x0a\x03\x0a\x14\x1e";
    expect($codec->decodeBinary($fields, $packedInt32))->toBe(['ids' => [10, 20, 30]]);

    // Mixed packed + unpacked + second packed chunk must concatenate in wire order
    $mixed = "\x0a\x02\x0a\x14"."\x08\x1e"."\x0a\x01\x28";
    expect($codec->decodeBinary($fields, $mixed))->toBe(['ids' => [10, 20, 30, 40]]);

    // Empty packed repeated field (zero-length payload) must not corrupt to [0]
    expect($codec->decodeBinary($fields, "\x0a\x00"))->toBe([]);

    // Full packed round-trip across all packable numeric/bool types
    $values = [
        'ids' => [10, 20, -1],
        'flags' => [true, false, true],
        'deltas' => [0, -1, 4611686018427387904, PHP_INT_MIN, PHP_INT_MAX],
        'f32' => [0, 42, 4294967295],
        'sf32' => [-2147483648, -1, 0, 2147483647],
        'f64' => [0, 123456789012345, PHP_INT_MAX],
        'sf64' => [PHP_INT_MIN, -1, 0, PHP_INT_MAX],
        'floats' => [1.5, -2.5],
        'doubles' => [3.25, -4.75],
    ];
    $encoded = $codec->encodeBinary($fields, $values);
    expect($codec->decodeBinary($fields, $encoded))->toBe($values);
});

it('rejects malformed or truncated packed repeated payloads', function (array $fields, string $payload, string $expectedCode): void {
    $codec = new RpcMessageCodec();

    try {
        $codec->decodeBinary($fields, $payload);
        test()->fail('Expected RpcCodecException to be thrown.');
    } catch (RpcCodecException $e) {
        expect($e->codeId)->toBe($expectedCode);
    }
})->with([
    'truncated varint inside packed int32' => [
        [['name' => 'ids', 'type' => 'int32', 'number' => 1, 'repeated' => true]],
        "\x0a\x02\x0a\x80",
        'rpc.truncated_varint',
    ],
    'overlong varint inside packed int32' => [
        [['name' => 'ids', 'type' => 'int32', 'number' => 1, 'repeated' => true]],
        "\x0a\x0b".str_repeat("\x80", 10)."\x00",
        'rpc.overlong_varint',
    ],
    'truncated element inside packed fixed32' => [
        [['name' => 'vals', 'type' => 'fixed32', 'number' => 1, 'repeated' => true]],
        "\x0a\x03\x01\x02\x03",
        'rpc.truncated_fixed_width',
    ],
    'truncated element inside packed fixed64' => [
        [['name' => 'vals', 'type' => 'fixed64', 'number' => 1, 'repeated' => true]],
        "\x0a\x05\x01\x02\x03\x04\x05",
        'rpc.truncated_fixed_width',
    ],
]);

it('round-trips large sint64 values without sign corruption', function (): void {
    $fields = [
        ['name' => 'v', 'type' => 'sint64', 'number' => 1, 'repeated' => false],
    ];
    $codec = new RpcMessageCodec();

    // S2: wire value PHP_INT_MIN (0x8000000000000000) represents sint64 +4611686018427387904 (2^62)
    $wirePhpIntMin = "\x08\x80\x80\x80\x80\x80\x80\x80\x80\x80\x01";
    expect($codec->decodeBinary($fields, $wirePhpIntMin))->toBe(['v' => 4611686018427387904]);

    $boundaries = [
        0,
        1,
        -1,
        2,
        -2,
        4611686018427387903,   // 2^62 - 1
        4611686018427387904,   // 2^62
        -4611686018427387904,  // -2^62
        -4611686018427387905,  // -2^62 - 1
        PHP_INT_MAX,           // 2^63 - 1
        PHP_INT_MIN,           // -2^63
    ];

    foreach ($boundaries as $value) {
        $encoded = $codec->encodeBinary($fields, ['v' => $value]);
        expect($codec->decodeBinary($fields, $encoded))->toBe(['v' => $value]);
    }

    // Also verify sint32 boundaries
    $sint32Fields = [['name' => 'v', 'type' => 'sint32', 'number' => 1, 'repeated' => false]];
    foreach ([0, 1, -1, 2147483647, -2147483648] as $value) {
        $encoded = $codec->encodeBinary($sint32Fields, ['v' => $value]);
        expect($codec->decodeBinary($sint32Fields, $encoded))->toBe(['v' => $value]);
    }
});

it('enforces last-one-wins and supports fixed scalar types', function (): void {
    $fields = [
        ['name' => 'a', 'type' => 'int32', 'number' => 1, 'repeated' => false],
        ['name' => 'label', 'type' => 'string', 'number' => 2, 'repeated' => false],
        ['name' => 'flag', 'type' => 'bool', 'number' => 3, 'repeated' => false],
        ['name' => 'f32', 'type' => 'fixed32', 'number' => 4, 'repeated' => false],
        ['name' => 'sf32', 'type' => 'sfixed32', 'number' => 5, 'repeated' => false],
        ['name' => 'f64', 'type' => 'fixed64', 'number' => 6, 'repeated' => false],
        ['name' => 'sf64', 'type' => 'sfixed64', 'number' => 7, 'repeated' => false],
    ];
    $codec = new RpcMessageCodec();

    // Duplicate scalars: last value on the wire must win (including falsy overwrite)
    $duplicates = "\x08\x01\x08\x2a"           // a = 1, then a = 42
        ."\x12\x05first\x12\x06second"         // label = "first", then label = "second"
        ."\x18\x01\x18\x00";                   // flag = true, then flag = false

    expect($codec->decodeBinary($fields, $duplicates))->toBe([
        'a' => 42,
        'label' => 'second',
        'flag' => false,
    ]);

    // Fixed32 / sfixed32 / fixed64 / sfixed64 exact wire bytes and lossless round-trip
    $fixedValues = [
        'f32' => 4294967295,     // 0xFFFFFFFF (unsigned 32-bit max)
        'sf32' => -2147483648,   // -2^31 (signed 32-bit min)
        'f64' => PHP_INT_MAX,    // 2^63 - 1 (exact 64-bit int, no float precision loss)
        'sf64' => PHP_INT_MIN,   // -2^63 (signed 64-bit min)
    ];

    $encoded = $codec->encodeBinary($fields, $fixedValues);
    $expectedHex = '25ffffffff'                 // field 4, wire 5 (0x25), fixed32 0xFFFFFFFF
        .'2d00000080'                           // field 5, wire 5 (0x2d), sfixed32 -2147483648
        .'31ffffffffffffff7f'                   // field 6, wire 1 (0x31), fixed64 PHP_INT_MAX
        .'390000000000000080';                  // field 7, wire 1 (0x39), sfixed64 PHP_INT_MIN

    expect(bin2hex($encoded))->toBe($expectedHex);
    expect($codec->decodeBinary($fields, $encoded))->toBe($fixedValues);

    // Additional fixed boundary values (including -1 and 0)
    $moreFixed = ['f32' => 0, 'sf32' => -1, 'f64' => -1, 'sf64' => -1];
    expect($codec->decodeBinary($fields, $codec->encodeBinary($fields, $moreFixed)))->toBe($moreFixed);

    // Truncated fixed32 / sfixed32 / fixed64 / sfixed64 reject with rpc.truncated_fixed_width
    foreach (["\x25\x01\x02", "\x2d\x01", "\x31\x01\x02\x03", "\x39\x01\x02\x03\x04\x05\x06\x07"] as $truncated) {
        try {
            $codec->decodeBinary($fields, $truncated);
            test()->fail('Expected RpcCodecException to be thrown.');
        } catch (RpcCodecException $e) {
            expect($e->codeId)->toBe('rpc.truncated_fixed_width');
        }
    }
});

it('skips fields received with an unexpected wire type', function (): void {
    $fields = [
        ['name' => 'a', 'type' => 'int32', 'number' => 1, 'repeated' => false],
        ['name' => 'label', 'type' => 'string', 'number' => 2, 'repeated' => false],
    ];
    $codec = new RpcMessageCodec();

    // Field 1 sent as wire type 2 (mismatch for non-repeated int32), Field 2 sent validly
    $bytes = "\x0a\x03abc\x12\x02ok";
    expect($codec->decodeBinary($fields, $bytes))->toBe(['label' => 'ok']);
});

it('round-trips every proto3 scalar type losslessly and rejects invalid encode inputs', function (): void {
    $fields = [
        ['name' => 'i32', 'type' => 'int32', 'number' => 1, 'repeated' => false],
        ['name' => 'i64', 'type' => 'int64', 'number' => 2, 'repeated' => false],
        ['name' => 'u32', 'type' => 'uint32', 'number' => 3, 'repeated' => false],
        ['name' => 'u64', 'type' => 'uint64', 'number' => 4, 'repeated' => false],
        ['name' => 's32', 'type' => 'sint32', 'number' => 5, 'repeated' => false],
        ['name' => 's64', 'type' => 'sint64', 'number' => 6, 'repeated' => false],
        ['name' => 'b', 'type' => 'bool', 'number' => 7, 'repeated' => false],
        ['name' => 'str', 'type' => 'string', 'number' => 8, 'repeated' => false],
        ['name' => 'bin', 'type' => 'bytes', 'number' => 9, 'repeated' => false],
        ['name' => 'dbl', 'type' => 'double', 'number' => 10, 'repeated' => false],
        ['name' => 'flt', 'type' => 'float', 'number' => 11, 'repeated' => false],
        ['name' => 'f32', 'type' => 'fixed32', 'number' => 12, 'repeated' => false],
        ['name' => 'f64', 'type' => 'fixed64', 'number' => 13, 'repeated' => false],
        ['name' => 'sf32', 'type' => 'sfixed32', 'number' => 14, 'repeated' => false],
        ['name' => 'sf64', 'type' => 'sfixed64', 'number' => 15, 'repeated' => false],
    ];
    $values = [
        'i32' => -42,
        'i64' => PHP_INT_MIN,
        'u32' => 4294967295,
        'u64' => PHP_INT_MAX,
        's32' => -2147483648,
        's64' => 4611686018427387904,
        'b' => true,
        'str' => 'proto3',
        'bin' => "\x00\xff\x10\x20",
        'dbl' => -123.5,
        'flt' => 0.75,
        'f32' => 305419896,
        'f64' => 1311768467294899695,
        'sf32' => -123456,
        'sf64' => -987654321012345,
    ];

    $codec = new RpcMessageCodec();
    expect($codec->decodeBinary($fields, $codec->encodeBinary($fields, $values)))->toBe($values);

    expect(fn (): string => $codec->encodeBinary(
        [['name' => 'a', 'type' => 'int32', 'number' => 1, 'repeated' => false]],
        ['a' => ['nested']],
    ))->toThrow(RpcCodecException::class);

    expect(fn (): string => $codec->encodeBinary(
        [['name' => 'items', 'type' => 'NestedMessage', 'number' => 1, 'repeated' => true]],
        ['items' => ['x']],
    ))->toThrow(RpcCodecException::class);
});
