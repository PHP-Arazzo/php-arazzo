<?php

declare(strict_types=1);

namespace Alama\Arazzo\Tests\Contracts\Spec\Enum;

use Alama\Arazzo\Contracts\Spec\Enum\RpcProtocol;
use Alama\Arazzo\Contracts\Spec\Enum\SourceType;
use Alama\Arazzo\Contracts\Spec\StepTarget;

it('exposes the six standard source types with their wire values', function (): void {
    expect(array_column(SourceType::cases(), 'value'))->toBe([
        'openapi',
        'arazzo',
        'asyncapi',
        'wsdl',
        'protobuf',
        'graphql',
    ]);
});

it('backs each protocol reference source type with its enum value', function (): void {
    expect(SourceType::Wsdl->value)->toBe('wsdl');
    expect(SourceType::Protobuf->value)->toBe('protobuf');
    expect(SourceType::Graphql->value)->toBe('graphql');
});

it('classifies JSON/YAML vs raw-text source types and StepTarget::hasTarget()', function (): void {
    expect(SourceType::Openapi->isJsonOrYaml())->toBeTrue()
        ->and(SourceType::Arazzo->isJsonOrYaml())->toBeTrue()
        ->and(SourceType::Asyncapi->isJsonOrYaml())->toBeTrue()
        ->and(SourceType::Wsdl->isJsonOrYaml())->toBeFalse()
        ->and(SourceType::Protobuf->isJsonOrYaml())->toBeFalse()
        ->and(SourceType::Graphql->isJsonOrYaml())->toBeFalse()
        ->and((new StepTarget())->hasTarget())->toBeFalse()
        ->and(StepTarget::http(operationId: 'ping')->hasTarget())->toBeTrue()
        ->and(StepTarget::wsdl('Add')->hasTarget())->toBeTrue()
        ->and(StepTarget::rpc('$sourceDescriptions.s.Svc/M', RpcProtocol::Twirp)->hasTarget())->toBeTrue()
        ->and(StepTarget::workflow('child')->hasTarget())->toBeTrue()
        ->and(StepTarget::async('send', 'https://broker.test/ch')->hasTarget())->toBeTrue();
});
