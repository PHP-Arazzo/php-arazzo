<?php

declare(strict_types=1);

namespace Alama\Arazzo\Tests\Protocol\Rpc\Normalizer;

use Alama\Arazzo\Contracts\Spec\Enum\SourceType;
use Alama\Arazzo\Contracts\Spec\ResolvedOperation;
use Alama\Arazzo\Contracts\Spec\SourceDescription;
use Alama\Arazzo\Protocol\Rpc\Normalizer\ProtoSourceNormalizer;
use InvalidArgumentException;

if (!\function_exists(__NAMESPACE__.'\\protobufSource')) {
    function protobufSource(string $name, string $url): SourceDescription
    {
        return new SourceDescription($name, $url, SourceType::Protobuf);
    }
}

if (!\function_exists(__NAMESPACE__.'\\calcProtoContent')) {
    function calcProtoContent(): string
    {
        return file_get_contents(__DIR__.'/../Fixtures/calculator.proto') ?: '';
    }
}

it('reports SourceType::Protobuf as its sourceType', function (): void {
    $normalizer = new ProtoSourceNormalizer();

    expect($normalizer->sourceType())->toBe(SourceType::Protobuf);
});

it('normalises a .proto source into an RPC operation index with qualified and unqualified keys', function (): void {
    $normalizer = new ProtoSourceNormalizer();
    $source = protobufSource('calculator', 'https://rpc.example/calculator.proto');

    $index = $normalizer->normalize($source, calcProtoContent());

    $qualified = $index['demo.calculator.CalculatorService/Add'] ?? null;
    $dottedQualified = $index['$sourceDescriptions.calculator.demo.calculator.CalculatorService/Add'] ?? null;
    $dottedUnqualified = $index['$sourceDescriptions.calculator.CalculatorService/Add'] ?? null;
    $plainUnqualified = $index['CalculatorService/Add'] ?? null;

    expect($qualified)->toBeInstanceOf(ResolvedOperation::class)
        ->and($dottedQualified)->toBe($qualified)
        ->and($dottedUnqualified)->toBe($qualified)
        ->and($plainUnqualified)->toBe($qualified)
        ->and($qualified->rpcMethod)->toBe('demo.calculator.CalculatorService/Add')
        ->and($qualified->normalized->path)->toBe('demo.calculator.CalculatorService/Add')
        ->and($qualified->normalized->method)->toBe('POST')
        ->and($qualified->normalized->resolvedServerUrl)->toBe('https://rpc.example/calculator.proto');

    $bags = $qualified->normalized->requestBodies['application/protobuf'] ?? null;
    expect($bags)->toBeArray();
    expect($bags['package'])->toBe('demo.calculator');
    expect($bags['service'])->toBe('CalculatorService');
    expect($bags['method'])->toBe('Add');
    expect($bags['requestType'])->toBe('AddRequest');
    expect($bags['responseType'])->toBe('AddResponse');
    expect($bags['requestFields'])->toHaveCount(2);
    expect($bags['requestFields'][0])->toMatchArray(['name' => 'a', 'type' => 'int32', 'number' => 1]);
    expect($bags['responseFields'][0])->toMatchArray(['name' => 'result', 'type' => 'int32', 'number' => 1]);
});

it('indexes every service method of the described source under qualified and unqualified keys', function (): void {
    $normalizer = new ProtoSourceNormalizer();
    $index = $normalizer->normalize(protobufSource('calculator', 'https://rpc.example/calculator.proto'), calcProtoContent());

    expect(array_keys($index))->toBe([
        'demo.calculator.CalculatorService/Add',
        '$sourceDescriptions.calculator.demo.calculator.CalculatorService/Add',
        'CalculatorService/Add',
        '$sourceDescriptions.calculator.CalculatorService/Add',
        'demo.calculator.CalculatorService/Divide',
        '$sourceDescriptions.calculator.demo.calculator.CalculatorService/Divide',
        'CalculatorService/Divide',
        '$sourceDescriptions.calculator.CalculatorService/Divide',
        'demo.calculator.CalculatorService/Ping',
        '$sourceDescriptions.calculator.demo.calculator.CalculatorService/Ping',
        'CalculatorService/Ping',
        '$sourceDescriptions.calculator.CalculatorService/Ping',
    ]);
});

it('indexes unqualified keys only when the .proto declares no package', function (): void {
    $proto = <<<'PROTO'
    syntax = "proto3";
    service Echo {
      rpc Send (Req) returns (Resp);
    }
    message Req { string text = 1; }
    message Resp { string text = 1; }
    PROTO;

    $normalizer = new ProtoSourceNormalizer();
    $index = $normalizer->normalize(protobufSource('echo', 'https://rpc.example/echo.proto'), $proto);

    expect(array_keys($index))->toBe([
        'Echo/Send',
        '$sourceDescriptions.echo.Echo/Send',
    ])->and($index['Echo/Send']->rpcMethod)->toBe('Echo/Send');
});

it('throws when the raw content is not a proto3 document', function (): void {
    $normalizer = new ProtoSourceNormalizer();

    $normalizer->normalize(protobufSource('broken', 'x.proto'), 'not a proto document');
})->throws(InvalidArgumentException::class);
