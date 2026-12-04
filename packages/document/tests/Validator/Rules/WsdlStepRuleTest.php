<?php

declare(strict_types=1);

namespace Alama\Arazzo\Tests\Validation\Rules;

use Alama\Arazzo\Contracts\Data\KnownOperations;
use Alama\Arazzo\Contracts\Spec\Enum\SourceType;
use Alama\Arazzo\Contracts\Spec\Enum\SpecVersion;
use Alama\Arazzo\Contracts\Spec\SourceDescription;
use Alama\Arazzo\Contracts\Validation\ErrorCollector;
use Alama\Arazzo\Contracts\Validation\SymbolTable;
use Alama\Arazzo\Expression\Expression;
use Alama\Arazzo\Protocol\Soap\Plugins\ValidationRule\WsdlStepRule;
use Alama\Arazzo\Tests\Support\Fx;

it('accepts a wsdl step that names its operation on a wsdl source', function (): void {
    $document = Fx::doc(
        workflows: [Fx::wf('w', [Fx::step('s', operationName: 'GetPet')])],
        sources: [new SourceDescription('soap', '/service.wsdl', SourceType::Wsdl)],
    );
    $ec = new ErrorCollector();
    (new WsdlStepRule(Expression::create()))->check($document, SymbolTable::build($document), $ec);

    expect($ec->errors())->toBeEmpty();
});

it('rejects operationPath on a wsdl step', function (): void {
    $document = Fx::doc(
        workflows: [Fx::wf('w', [Fx::step('s', 'op', '#/paths/pets/get', null, operationName: 'GetPet')])],
        sources: [new SourceDescription('soap', '/service.wsdl', SourceType::Wsdl)],
    );
    $ec = new ErrorCollector();
    (new WsdlStepRule(Expression::create()))->check($document, SymbolTable::build($document), $ec);

    expect($ec->errors())->toHaveCount(1);
    expect($ec->errors()[0]->code)->toBe('step.wsdl_step');
});

it('requires a wsdl source when operationName is set', function (): void {
    $document = Fx::doc(
        workflows: [Fx::wf('w', [Fx::step('s', operationName: 'GetPet')])],
        sources: [new SourceDescription('http', '/api', SourceType::Openapi)],
    );
    $ec = new ErrorCollector();
    (new WsdlStepRule(Expression::create()))->check($document, SymbolTable::build($document), $ec);

    expect($ec->errors())->toHaveCount(1);
    expect($ec->errors()[0]->code)->toBe('step.wsdl_step');
});

it('ignores steps without wsdl target fields', function (): void {
    $document = Fx::doc(workflows: [Fx::wf('w', [Fx::step('s', 'op')])]);
    $ec = new ErrorCollector();
    (new WsdlStepRule(Expression::create()))->check($document, SymbolTable::build($document), $ec);

    expect($ec->errors())->toBeEmpty();
});

it('rejects operationId that references a wsdl source', function (): void {
    $document = Fx::doc(
        workflows: [Fx::wf('w', [Fx::step('s', 'op')])],
        sources: [new SourceDescription('soap', '/service.wsdl', SourceType::Wsdl)],
    );
    $ec = new ErrorCollector();
    (new WsdlStepRule(Expression::create()))->check($document, SymbolTable::build($document), $ec);

    expect($ec->errors())->toHaveCount(1)
        ->and($ec->errors()[0]->code)->toBe('step.wsdl_step')
        ->and($ec->errors()[0]->message)->toContain('operationId');
});

it('rejects a canonical operationPath that references a wsdl source', function (): void {
    $document = Fx::doc(
        workflows: [Fx::wf('w', [Fx::step('s', null, '{$sourceDescriptions.soap.url}#/paths/op')])],
        sources: [new SourceDescription('soap', '/service.wsdl', SourceType::Wsdl)],
    );
    $ec = new ErrorCollector();
    (new WsdlStepRule(Expression::create()))->check($document, SymbolTable::build($document), $ec);

    expect($ec->errors())->toHaveCount(1)
        ->and($ec->errors()[0]->message)->toContain('operationPath');
});

it('resolves a qualified operationName to the referenced wsdl source among many', function (): void {
    $document = Fx::doc(
        workflows: [Fx::wf('w', [
            Fx::step('ok', null, null, null, operationName: '$sourceDescriptions.soap.GetPet'),
            Fx::step('bad', null, null, null, operationName: '$sourceDescriptions.http.GetPet'),
        ])],
        sources: [
            new SourceDescription('http', '/api', SourceType::Openapi),
            new SourceDescription('soap', '/service.wsdl', SourceType::Wsdl),
        ],
    );
    $ec = new ErrorCollector();
    (new WsdlStepRule(Expression::create()))->check($document, SymbolTable::build($document), $ec);

    // 'bad' names an operationName against an openapi source -> rejected.
    expect($ec->errors())->toHaveCount(1)
        ->and($ec->errors()[0]->message)->toContain('http');
});

it('resolves an operationPath source with the document spec version', function (): void {
    $document = static fn (SpecVersion $version) => Fx::doc(
        workflows: [Fx::wf('w', [Fx::step('s', null, '${sourceDescriptions.soap.url}#/paths/op')])],
        sources: [
            new SourceDescription('http', '/api', SourceType::Openapi),
            new SourceDescription('soap', '/service.wsdl', SourceType::Wsdl),
        ],
        specVersion: $version,
    );
    $rule = new WsdlStepRule(Expression::create());

    // 1.0.x recognises the legacy ${...} spelling, so the wsdl source resolves.
    $v10 = $document(SpecVersion::V1_0);
    $ec10 = new ErrorCollector();
    $rule->check($v10, SymbolTable::build($v10), $ec10);
    expect($ec10->errors())->toHaveCount(1)
        ->and($ec10->errors()[0]->message)->toContain('operationPath');

    // 1.1.x treats ${...} as literal text, so no source is named; with two
    // candidate sources the rule stays silent.
    $v11 = $document(SpecVersion::V1_1);
    $ec11 = new ErrorCollector();
    $rule->check($v11, SymbolTable::build($v11), $ec11);
    expect($ec11->errors())->toBeEmpty();
});

it('does not throw on a malformed operationPath expression', function (): void {
    $document = Fx::doc(
        workflows: [Fx::wf('w', [Fx::step('s', null, '{$sourceDescriptions.soap.url#/paths/op')])],
        sources: [
            new SourceDescription('http', '/api', SourceType::Openapi),
            new SourceDescription('soap', '/service.wsdl', SourceType::Wsdl),
        ],
    );
    $ec = new ErrorCollector();
    (new WsdlStepRule(Expression::create()))->check($document, SymbolTable::build($document), $ec);

    expect($ec->errors())->toBeEmpty();
});

it('skips step that is not source-bound', function (): void {
    $document = Fx::doc(
        workflows: [Fx::wf('w', [Fx::step('s', null, null)])],
    );
    $ec = new ErrorCollector();
    (new WsdlStepRule(Expression::create()))->check($document, SymbolTable::build($document), $ec);

    expect($ec->errors())->toBeEmpty();
});

it('skips wsdl source via operationName without operationId/operationPath', function (): void {
    $document = Fx::doc(
        workflows: [Fx::wf('w', [Fx::step('s', operationName: 'MyOp')])],
        sources: [new SourceDescription('soap', '/service.wsdl', SourceType::Wsdl)],
    );
    $ec = new ErrorCollector();
    (new WsdlStepRule(Expression::create()))->check($document, SymbolTable::build($document), $ec);

    expect($ec->errors())->toBeEmpty();
});

it('returns null from findSource for unknown qualified source name', function (): void {
    $document = Fx::doc(
        workflows: [Fx::wf('w', [Fx::step('s', '$sourceDescriptions.unknown.foo')])],
        sources: [new SourceDescription('soap', '/service.wsdl', SourceType::Wsdl)],
    );
    $ec = new ErrorCollector();
    (new WsdlStepRule(Expression::create()))->check($document, SymbolTable::build($document), $ec);

    expect($ec->errors())->toBeEmpty();
});

it('rejects unresolved operationName when knownOperations covers the wsdl source', function (): void {
    $document = Fx::doc(
        workflows: [Fx::wf('w', [
            Fx::step('ok', operationName: '$sourceDescriptions.soap.Add'),
            Fx::step('bad', operationName: '$sourceDescriptions.soap.MissingOp'),
        ])],
        sources: [new SourceDescription('soap', '/service.wsdl', SourceType::Wsdl)],
    );
    $known = KnownOperations::none()
        ->withSource('soap', ['Add', '$sourceDescriptions.soap.Add']);
    $ec = new ErrorCollector();
    (new WsdlStepRule(Expression::create()))->check($document, SymbolTable::build($document, $known), $ec);

    expect($ec->errors())->toHaveCount(1)
        ->and($ec->errors()[0]->code)->toBe('step.wsdl_step')
        ->and($ec->errors()[0]->path)->toBe('/workflows/0/steps/1/operationName')
        ->and($ec->errors()[0]->message)->toContain('MissingOp');
});
