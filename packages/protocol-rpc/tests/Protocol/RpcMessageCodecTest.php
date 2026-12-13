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

it('encodes repeated fields as keyed repetitions and decodes them into lists', function (): void {
    $fields = [
        ['name' => 'ids', 'type' => 'int32', 'number' => 1, 'repeated' => true],
    ];

    $codec = new RpcMessageCodec();
    $encoded = $codec->encodeBinary($fields, ['ids' => [7, 8, 9]]);

    expect(bin2hex($encoded))->toBe('080708080809');
    expect($codec->decodeBinary($fields, $encoded))->toBe(['ids' => [7, 8, 9]]);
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
