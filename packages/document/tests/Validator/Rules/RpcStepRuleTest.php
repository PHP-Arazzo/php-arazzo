<?php

declare(strict_types=1);

namespace Alama\Arazzo\Tests\Validation\Rules;

use Alama\Arazzo\Contracts\Data\KnownOperations;
use Alama\Arazzo\Contracts\Spec\Enum\RpcProtocol;
use Alama\Arazzo\Contracts\Spec\Enum\SourceType;
use Alama\Arazzo\Contracts\Spec\RequestBody;
use Alama\Arazzo\Contracts\Spec\SourceDescription;
use Alama\Arazzo\Contracts\Validation\ErrorCollector;
use Alama\Arazzo\Contracts\Validation\SymbolTable;
use Alama\Arazzo\Protocol\Rpc\Plugins\ValidationRule\RpcStepRule;
use Alama\Arazzo\Tests\Support\Fx;

it('accepts qualified rpcMethod with matching protocol and content type', function (): void {
    $document = Fx::doc(
        workflows: [Fx::wf('w', [
            Fx::step('g', rpcMethod: '$sourceDescriptions.proto.com.acme.PetService/GetPet', rpcProtocol: RpcProtocol::Grpc),
        ])],
        sources: [new SourceDescription('proto', '/svc.proto', SourceType::Protobuf)],
    );
    $ec = new ErrorCollector();
    (new RpcStepRule())->check($document, SymbolTable::build($document), $ec);

    expect($ec->errors())->toBeEmpty();
});

it('rejects malformed rpcMethod references', function (): void {
    $document = Fx::doc(workflows: [Fx::wf('w', [
        Fx::step('a', rpcMethod: 'GetPet', rpcProtocol: RpcProtocol::Grpc),
        Fx::step('b', rpcMethod: '$sourceDescriptions.missing.pkg/M', rpcProtocol: RpcProtocol::Grpc),
    ])]);
    $ec = new ErrorCollector();
    (new RpcStepRule())->check($document, SymbolTable::build($document), $ec);

    expect($ec->errors())->toHaveCount(2);
});

it('rejects cross-protocol request content types', function (): void {
    $document = Fx::doc(
        workflows: [Fx::wf('w', [
            Fx::step('g',
                rpcMethod: '$sourceDescriptions.proto.com.acme.PetService/GetPet',
                rpcProtocol: RpcProtocol::Twirp,
                body: new RequestBody('application/grpc', null, []),
            ),
        ])],
        sources: [new SourceDescription('proto', '/svc.proto', SourceType::Protobuf)],
    );
    $ec = new ErrorCollector();
    (new RpcStepRule())->check($document, SymbolTable::build($document), $ec);

    expect($ec->errors())->toHaveCount(1);
    expect($ec->errors()[0]->code)->toBe('step.rpc_step');
});

it('rejects rpcMethod without rpcProtocol', function (): void {
    $document = Fx::doc(
        workflows: [Fx::wf('w', [
            Fx::step('g', rpcMethod: '$sourceDescriptions.proto.com.acme.PetService/GetPet'),
        ])],
        sources: [new SourceDescription('proto', '/svc.proto', SourceType::Protobuf)],
    );
    $ec = new ErrorCollector();
    (new RpcStepRule())->check($document, SymbolTable::build($document), $ec);

    expect($ec->errors())->toHaveCount(1)
        ->and($ec->errors()[0]->code)->toBe('step.rpc_step')
        ->and($ec->errors()[0]->message)->toContain('rpcProtocol to be set');
});

it('rejects unresolved rpcMethod when knownOperations covers the protobuf source', function (): void {
    $document = Fx::doc(
        workflows: [Fx::wf('w', [
            Fx::step('ok', rpcMethod: '$sourceDescriptions.proto.PetService/GetPet', rpcProtocol: RpcProtocol::Grpc),
            Fx::step('bad', rpcMethod: '$sourceDescriptions.proto.PetService/MissingMethod', rpcProtocol: RpcProtocol::Grpc),
        ])],
        sources: [new SourceDescription('proto', '/svc.proto', SourceType::Protobuf)],
    );
    $known = KnownOperations::none()
        ->withSource('proto', ['PetService/GetPet', '$sourceDescriptions.proto.PetService/GetPet']);
    $ec = new ErrorCollector();
    (new RpcStepRule())->check($document, SymbolTable::build($document, $known), $ec);

    expect($ec->errors())->toHaveCount(1)
        ->and($ec->errors()[0]->code)->toBe('step.rpc_step')
        ->and($ec->errors()[0]->path)->toBe('/workflows/0/steps/1/rpcMethod')
        ->and($ec->errors()[0]->message)->toContain('MissingMethod');
});
