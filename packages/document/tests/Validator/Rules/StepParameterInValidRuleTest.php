<?php

declare(strict_types=1);

use Alama\Arazzo\Contracts\Spec\ArazzoDocument;
use Alama\Arazzo\Contracts\Spec\Components;
use Alama\Arazzo\Contracts\Spec\Enum\ParameterIn;
use Alama\Arazzo\Contracts\Spec\Enum\SpecVersion;
use Alama\Arazzo\Contracts\Spec\Info;
use Alama\Arazzo\Contracts\Spec\Parameter;
use Alama\Arazzo\Contracts\Spec\Reusable;
use Alama\Arazzo\Contracts\Spec\StepFactory;
use Alama\Arazzo\Contracts\Spec\StepFlow;
use Alama\Arazzo\Contracts\Spec\StepIo;
use Alama\Arazzo\Contracts\Spec\Workflow;
use Alama\Arazzo\Contracts\Validation\ErrorCollector;
use Alama\Arazzo\Contracts\Validation\SymbolTable;
use Alama\Arazzo\Document\Plugins\ValidationRule\StepParameterInValidRule;

function docWithParams(array $params, SpecVersion $sv = SpecVersion::V1_1): ArazzoDocument
{
    $arazzo = $sv === SpecVersion::V1_1 ? '1.1.0' : '1.0.0';

    return new ArazzoDocument(
        arazzo: $arazzo,
        info: new Info('t', null, null, '1'),
        sourceDescriptions: [],
        workflows: [new Workflow('w', null, null, null, [], [
            StepFactory::http('s', null, new StepFlow(), new StepIo(parameters: $params), operationId: 'op'),
        ], [], [], [], [])],
        components: new Components([], [], [], []),
        specificationExtensions: [],
        specVersion: $sv,
    );
}

it('accepts querystring on 1.1 docs', function () {
    $errors = new ErrorCollector();
    $doc = docWithParams([new Parameter('p', ParameterIn::Querystring, 'x')]);
    (new StepParameterInValidRule())->check(
        $doc,
        SymbolTable::build($doc),
        $errors,
    );
    expect($errors->errors())->toBe([]);
});

it('rejects querystring on 1.0 docs', function () {
    $errors = new ErrorCollector();
    $doc = docWithParams([new Parameter('p', ParameterIn::Querystring, 'x')], SpecVersion::V1_0);
    (new StepParameterInValidRule())->check(
        $doc,
        SymbolTable::build($doc),
        $errors,
    );
    $errs = $errors->errors();
    expect($errs)->toHaveCount(1)
        ->and($errs[0]->message)->toBe("Parameter 'in' value 'querystring' requires Arazzo 1.1.0.");
});

it('rejects in values outside the 1.0 enum on 1.0 docs', function () {
    $errors = new ErrorCollector();
    $doc = docWithParams([new Parameter('p', ParameterIn::Body, 'x')], SpecVersion::V1_0);
    (new StepParameterInValidRule())->check(
        $doc,
        SymbolTable::build($doc),
        $errors,
    );
    $errs = $errors->errors();
    expect($errs)->toHaveCount(1)
        ->and($errs[0]->code)->toBe('step.parameter_in_valid');
});

it('accepts 1.1-only in values on 1.1 docs', function () {
    $errors = new ErrorCollector();
    $doc = docWithParams([
        new Parameter('body', ParameterIn::Body, 'x'),
        new Parameter('meta', ParameterIn::Metadata, 'x'),
        new Parameter('var', ParameterIn::Variable, 'x'),
        new Parameter('qs', ParameterIn::Querystring, 'x'),
    ]);
    (new StepParameterInValidRule())->check(
        $doc,
        SymbolTable::build($doc),
        $errors,
    );
    expect($errors->errors())->toBe([]);
});

it('rejects querystring in component parameters on 1.0 docs', function () {
    $errors = new ErrorCollector();
    $doc = new ArazzoDocument(
        arazzo: '1.0.0',
        info: new Info('t', null, null, '1'),
        sourceDescriptions: [],
        workflows: [],
        components: new Components(
            [],
            ['myParam' => new Parameter('p', ParameterIn::Querystring, 'x')],
            [],
            [],
        ),
        specificationExtensions: [],
        specVersion: SpecVersion::V1_0,
    );
    (new StepParameterInValidRule())->check(
        $doc,
        SymbolTable::build($doc),
        $errors,
    );
    $errs = $errors->errors();
    expect($errs)->toHaveCount(1)
        ->and($errs[0]->message)->toBe("Parameter 'in' value 'querystring' requires Arazzo 1.1.0.")
        ->and($errs[0]->path)->toBe('/components/parameters/myParam/in');
});

it('skips reusable parameters', function () {
    $errors = new ErrorCollector();
    $step = StepFactory::http(
        's', null,
        new StepFlow(),
        new StepIo(parameters: [new Reusable('$components.parameters.p')]),
        operationId: 'op',
    );
    $doc = new ArazzoDocument(
        arazzo: '1.1.0', info: new Info('t', null, null, '1'),
        sourceDescriptions: [],
        workflows: [new Workflow('w', null, null, null, [], [$step], [], [], [], [])],
        components: new Components([], [], [], []),
        specificationExtensions: [], specVersion: SpecVersion::V1_1,
    );
    (new StepParameterInValidRule())->check(
        $doc,
        SymbolTable::build($doc), $errors,
    );
    expect($errors->errors())->toBe([]);
});

it('rejects beyond-spec in values on 1.1 docs when conformance mode is enabled', function () {
    $errors = new ErrorCollector();
    $doc = docWithParams([
        new Parameter('body', ParameterIn::Body, 'x', null, 'x-body'),
        new Parameter('meta', ParameterIn::Metadata, 'x'),
    ]);
    (new StepParameterInValidRule(conformance: true))->check(
        $doc,
        SymbolTable::build($doc),
        $errors,
    );
    $errs = $errors->errors();
    expect($errs)->toHaveCount(2)
        ->and($errs[0]->code)->toBe('step.parameter_in_valid')
        ->and($errs[0]->message)->toContain('non-spec extension')
        ->and($errs[1]->code)->toBe('step.parameter_in_valid');
});

it('allows querystring in arazzo 1.1 strict conformance', function () {
    $doc11 = docWithParams([
        new Parameter('p', ParameterIn::Path, '1', null, 'path'),
        new Parameter('q', ParameterIn::Query, '2', null, 'query'),
        new Parameter('h', ParameterIn::Header, '3', null, 'header'),
        new Parameter('c', ParameterIn::Cookie, '4', null, 'cookie'),
        new Parameter('qs', ParameterIn::Querystring, 'a=1&b=2', null, 'querystring'),
    ], SpecVersion::V1_1);

    $errors11 = new ErrorCollector();
    (new StepParameterInValidRule(conformance: true))->check(
        $doc11,
        SymbolTable::build($doc11),
        $errors11,
    );
    expect($errors11->errors())->toBe([]);

    // Also passes when conformance is enabled via SymbolTable
    $errorsViaSymbols = new ErrorCollector();
    (new StepParameterInValidRule())->check(
        $doc11,
        SymbolTable::build($doc11, conformance: true),
        $errorsViaSymbols,
    );
    expect($errorsViaSymbols->errors())->toBe([]);

    // Arazzo 1.0 strict conformance allows only path, query, header, cookie and rejects querystring
    $doc10Valid = docWithParams([
        new Parameter('p', ParameterIn::Path, '1', null, 'path'),
        new Parameter('q', ParameterIn::Query, '2', null, 'query'),
        new Parameter('h', ParameterIn::Header, '3', null, 'header'),
        new Parameter('c', ParameterIn::Cookie, '4', null, 'cookie'),
    ], SpecVersion::V1_0);
    $errors10Valid = new ErrorCollector();
    (new StepParameterInValidRule(conformance: true))->check(
        $doc10Valid,
        SymbolTable::build($doc10Valid),
        $errors10Valid,
    );
    expect($errors10Valid->errors())->toBe([]);

    $doc10Qs = docWithParams([
        new Parameter('qs', ParameterIn::Querystring, 'a=1', null, 'querystring'),
    ], SpecVersion::V1_0);
    $errors10Qs = new ErrorCollector();
    (new StepParameterInValidRule(conformance: true))->check(
        $doc10Qs,
        SymbolTable::build($doc10Qs),
        $errors10Qs,
    );
    expect($errors10Qs->errors())->toHaveCount(1)
        ->and($errors10Qs->errors()[0]->code)->toBe('step.parameter_in_valid');

    // Non-spec x-querystring spelling is still rejected in 1.1 strict conformance
    $doc11XQs = docWithParams([
        new Parameter('qs', ParameterIn::Querystring, 'a=1', null, 'x-querystring'),
    ], SpecVersion::V1_1);
    $errors11XQs = new ErrorCollector();
    (new StepParameterInValidRule(conformance: true))->check(
        $doc11XQs,
        SymbolTable::build($doc11XQs),
        $errors11XQs,
    );
    expect($errors11XQs->errors())->toHaveCount(1)
        ->and($errors11XQs->errors()[0]->code)->toBe('step.parameter_in_valid')
        ->and($errors11XQs->errors()[0]->message)->toContain('non-spec extension');
});
