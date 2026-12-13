<?php

declare(strict_types=1);

namespace Alama\Arazzo\Tests\Sources\Resolver;

use Alama\Arazzo\Contracts\Spec\Enum\SourceType;
use Alama\Arazzo\Contracts\Spec\SourceDocument;
use Alama\Arazzo\Sources\Resolver\RawSourceFormat;

it('detects raw source types from URL extensions and ignores JSON/YAML extensions', function (): void {
    expect(RawSourceFormat::detectFromUrl('./service.wsdl'))->toBe(SourceType::Wsdl)
        ->and(RawSourceFormat::detectFromUrl('https://api.example.com/v1/calc.WSDL?v=1'))->toBe(SourceType::Wsdl)
        ->and(RawSourceFormat::detectFromUrl('./greeter.proto'))->toBe(SourceType::Protobuf)
        ->and(RawSourceFormat::detectFromUrl('./schema.graphql'))->toBe(SourceType::Graphql)
        ->and(RawSourceFormat::detectFromUrl('./schema.gql'))->toBe(SourceType::Graphql)
        ->and(RawSourceFormat::detectFromUrl('./openapi.yaml'))->toBeNull()
        ->and(RawSourceFormat::detectFromUrl(''))->toBeNull();
});

it('detects WSDL and Protobuf payloads from raw content without false positives on YAML or JSON', function (): void {
    expect(RawSourceFormat::detectFromContent(''))->toBeNull()
        ->and(RawSourceFormat::detectFromContent("   \n\t "))->toBeNull()
        ->and(RawSourceFormat::detectFromContent('{"openapi": "3.0.3"}'))->toBeNull()
        ->and(RawSourceFormat::detectFromContent("openapi: 3.1.0\ninfo:\n  title: Test\n"))->toBeNull()
        ->and(RawSourceFormat::detectFromContent('<<<corrupt proto>>>'))->toBeNull()
        ->and(RawSourceFormat::detectFromContent("\xEF\xBB\xBF<definitions xmlns=\"http://schemas.xmlsoap.org/wsdl/\"/>"))->toBe(SourceType::Wsdl)
        ->and(RawSourceFormat::detectFromContent('<description xmlns="http://www.w3.org/ns/wsdl"/>'))->toBe(SourceType::Wsdl)
        ->and(RawSourceFormat::detectFromContent('<wsdl:definitions name="Calc"/>'))->toBe(SourceType::Wsdl)
        ->and(RawSourceFormat::detectFromContent('syntax = "proto3"; message Ping {}'))->toBe(SourceType::Protobuf)
        ->and(RawSourceFormat::detectFromContent('edition = "2023"; message Ping {}'))->toBe(SourceType::Protobuf)
        ->and(RawSourceFormat::detectFromContent("service Billing {\n  rpc Charge (Req) returns (Res);\n}\n"))->toBe(SourceType::Protobuf);
});

it('respects explicit declared types and extracts raw payloads from raw SourceDocuments only', function (): void {
    expect(RawSourceFormat::detect(SourceType::Openapi, './calculator.wsdl', '<definitions/>'))->toBeNull()
        ->and(RawSourceFormat::detect(SourceType::Wsdl, './no-ext'))->toBe(SourceType::Wsdl)
        ->and(RawSourceFormat::detect(null, './no-ext', null))->toBeNull();

    $rawDoc = new SourceDocument('soap', SourceType::Wsdl, 'file:///calc.wsdl', ['raw' => '<definitions/>']);
    $jsonDoc = new SourceDocument('api', SourceType::Openapi, 'file:///api.yaml', ['raw' => 'ignored', 'openapi' => '3.0.3']);
    $malformedRaw = new SourceDocument('bad', SourceType::Wsdl, 'file:///bad.wsdl', ['raw' => 123]);

    expect(RawSourceFormat::extractRawContent($rawDoc))->toBe('<definitions/>')
        ->and(RawSourceFormat::extractRawContent($jsonDoc))->toBeNull()
        ->and(RawSourceFormat::extractRawContent($malformedRaw))->toBeNull();
});
