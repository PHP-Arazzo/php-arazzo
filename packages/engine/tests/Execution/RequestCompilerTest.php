<?php

declare(strict_types=1);

namespace Alama\Arazzo\Tests\Engine\Execution;

use Alama\Arazzo\Contracts\Data\EvaluationContext;
use Alama\Arazzo\Contracts\Spec\ArazzoDocument;
use Alama\Arazzo\Contracts\Spec\Components;
use Alama\Arazzo\Contracts\Spec\Enum\ParameterIn;
use Alama\Arazzo\Contracts\Spec\Expression as SpecExpression;
use Alama\Arazzo\Contracts\Spec\Info;
use Alama\Arazzo\Contracts\Spec\Parameter;
use Alama\Arazzo\Contracts\Spec\PayloadReplacement;
use Alama\Arazzo\Contracts\Spec\RequestBody;
use Alama\Arazzo\Contracts\Spec\Reusable;
use Alama\Arazzo\Contracts\Spec\Step;
use Alama\Arazzo\Contracts\Spec\StepFactory;
use Alama\Arazzo\Contracts\Spec\StepFlow;
use Alama\Arazzo\Contracts\Spec\StepIo;
use Alama\Arazzo\Contracts\State\WorkflowContext;
use Alama\Arazzo\Engine\Execution\RequestCompiler;
use Alama\Arazzo\Expression\Expression;
use stdClass;

/**
 * @param  array<string, Parameter>  $componentParams
 */
function engineCompilerDocument(array $componentParams = []): ArazzoDocument
{
    return new ArazzoDocument(
        arazzo: '1.1.0',
        info: new Info('RequestCompiler Test', null, null, '1.0.0'),
        sourceDescriptions: [],
        workflows: [],
        components: new Components(
            inputs: [],
            parameters: $componentParams,
            successActions: [],
            failureActions: [],
        ),
        specificationExtensions: [],
    );
}

/**
 * @param  list<Parameter|Reusable>  $parameters
 */
function engineCompilerStep(array $parameters = [], ?RequestBody $requestBody = null): Step
{
    return StepFactory::http(
        stepId: 'compile-step',
        description: null,
        flow: new StepFlow(),
        io: new StepIo(parameters: $parameters, requestBody: $requestBody),
        operationId: 'test.op',
    );
}

test('it_preserves_scalar_and_empty_request_body_payloads', function (): void {
    $compiler = new RequestCompiler(Expression::make());
    $document = engineCompilerDocument();
    $context = new WorkflowContext(
        definitionId: 'def-535',
        inputs: [
            'rawXml' => '<order id="42"/>',
            'name' => 'Alice',
            'templateBody' => ['status' => 'draft', 'count' => 1],
        ],
    );

    // Raw literal string payload
    $stringCompiled = $compiler->compile(new EvaluationContext(
        $context,
        engineCompilerStep(requestBody: new RequestBody(contentType: 'text/plain', payload: 'hello')),
        $document,
    ));
    expect($stringCompiled['payload']->body)->toBe('hello')
        ->and($stringCompiled['payload']->bodyMediaType)->toBe('text/plain');

    // Empty string payload is preserved (not coerced to null)
    $emptyStringCompiled = $compiler->compile(new EvaluationContext(
        $context,
        engineCompilerStep(requestBody: new RequestBody(contentType: 'text/plain', payload: '')),
        $document,
    ));
    expect($emptyStringCompiled['payload']->body)->toBe('');

    // Runtime expression string payload ($inputs.rawXml) and SpecExpression / template interpolation
    $exprStringCompiled = $compiler->compile(new EvaluationContext(
        $context,
        engineCompilerStep(requestBody: new RequestBody(contentType: 'application/xml', payload: '$inputs.rawXml')),
        $document,
    ));
    expect($exprStringCompiled['payload']->body)->toBe('<order id="42"/>');

    $specExprCompiled = $compiler->compile(new EvaluationContext(
        $context,
        engineCompilerStep(requestBody: new RequestBody(contentType: 'application/xml', payload: new SpecExpression('{$inputs.rawXml}'))),
        $document,
    ));
    expect($specExprCompiled['payload']->body)->toBe('<order id="42"/>');

    $templateCompiled = $compiler->compile(new EvaluationContext(
        $context,
        engineCompilerStep(requestBody: new RequestBody(contentType: 'text/plain', payload: 'Hello {$inputs.name}')),
        $document,
    ));
    expect($templateCompiled['payload']->body)->toBe('Hello Alice');

    // Non-string scalar payloads (int, float, bool including falsy values 0, 0.0, false)
    foreach ([42, 0, 3.14, 0.0, true, false] as $scalar) {
        $scalarCompiled = $compiler->compile(new EvaluationContext(
            $context,
            engineCompilerStep(requestBody: new RequestBody(contentType: 'application/json', payload: $scalar)),
            $document,
        ));
        expect($scalarCompiled['payload']->body)->toBe($scalar);
    }

    // Explicit empty array [] (YAML/JSON `{}`) and stdClass `{}` are preserved instead of null
    $emptyArrayCompiled = $compiler->compile(new EvaluationContext(
        $context,
        engineCompilerStep(requestBody: new RequestBody(contentType: 'application/json', payload: [])),
        $document,
    ));
    expect($emptyArrayCompiled['payload']->body)->toBe([]);

    $emptyObj = new stdClass();
    $emptyObjCompiled = $compiler->compile(new EvaluationContext(
        $context,
        engineCompilerStep(requestBody: new RequestBody(contentType: 'application/json', payload: $emptyObj)),
        $document,
    ));
    expect($emptyObjCompiled['payload']->body)->toBe($emptyObj);

    // Expression resolving to an array still runs payload replacements
    $exprArrayCompiled = $compiler->compile(new EvaluationContext(
        $context,
        engineCompilerStep(requestBody: new RequestBody(
            contentType: 'application/json',
            payload: '$inputs.templateBody',
            replacements: [new PayloadReplacement(target: '/status', value: 'confirmed')],
        )),
        $document,
    ));
    expect($exprArrayCompiled['payload']->body)->toBe(['status' => 'confirmed', 'count' => 1]);

    // Explicit null payload or absent requestBody remains null
    $nullPayloadCompiled = $compiler->compile(new EvaluationContext(
        $context,
        engineCompilerStep(requestBody: new RequestBody(contentType: 'application/json', payload: null)),
        $document,
    ));
    expect($nullPayloadCompiled['payload']->body)->toBeNull();

    $noBodyCompiled = $compiler->compile(new EvaluationContext(
        $context,
        engineCompilerStep(),
        $document,
    ));
    expect($noBodyCompiled['payload']->body)->toBeNull();
});

test('it_routes_cookie_parameters_to_cookie_header_never_query', function (): void {
    $compiler = new RequestCompiler(Expression::make());
    $document = engineCompilerDocument([
        'reusableSession' => new Parameter(name: 'reusable_sid', in: ParameterIn::Cookie, value: '{$inputs.reusable}'),
    ]);
    $context = new WorkflowContext(
        definitionId: 'def-535-cookie',
        inputs: ['theme' => 'dark', 'reusable' => 'r-99'],
    );

    // Single in: cookie parameter
    $singleStep = engineCompilerStep([
        new Parameter(name: 'session_id', in: ParameterIn::Cookie, value: 'abc123'),
    ]);
    $singleCompiled = $compiler->compile(new EvaluationContext($context, $singleStep, $document));

    expect($singleCompiled['payload']->cookie)->toBe(['session_id' => 'abc123'])
        ->and($singleCompiled['payload']->header)->toHaveKey('Cookie')
        ->and($singleCompiled['payload']->header['Cookie'])->toBe('session_id=abc123')
        ->and($singleCompiled['payload']->query)->not->toHaveKey('session_id')
        ->and($singleCompiled['payload']->query)->toBe([])
        ->and($singleCompiled['payload']->auto)->not->toHaveKey('session_id')
        ->and($singleCompiled['payload']->auto)->toBe([])
        ->and($singleCompiled['resolvedInputs'])->toBe(['session_id' => 'abc123']);

    // Multiple in: cookie parameters (including expression, scalar int, and reusable cookie) combine cleanly with '; '
    $multiStep = engineCompilerStep([
        new Parameter(name: 'session_id', in: ParameterIn::Cookie, value: 'abc123'),
        new Parameter(name: 'theme', in: ParameterIn::Cookie, value: '{$inputs.theme}'),
        new Parameter(name: 'ver', in: ParameterIn::Cookie, value: 2),
        new Reusable(reference: '$components.parameters.reusableSession'),
        new Parameter(name: 'page', in: ParameterIn::Query, value: '1'),
    ]);
    $multiCompiled = $compiler->compile(new EvaluationContext($context, $multiStep, $document));

    expect($multiCompiled['payload']->cookie)->toBe([
        'session_id' => 'abc123',
        'theme' => 'dark',
        'ver' => 2,
        'reusable_sid' => 'r-99',
    ])
        ->and($multiCompiled['payload']->header['Cookie'])->toBe('session_id=abc123; theme=dark; ver=2; reusable_sid=r-99')
        ->and($multiCompiled['payload']->query)->toBe(['page' => '1'])
        ->and($multiCompiled['payload']->query)->not->toHaveKey('session_id')
        ->and($multiCompiled['payload']->query)->not->toHaveKey('theme')
        ->and($multiCompiled['payload']->query)->not->toHaveKey('ver')
        ->and($multiCompiled['payload']->query)->not->toHaveKey('reusable_sid')
        ->and($multiCompiled['payload']->auto)->toBe([]);

    // Merges cleanly with an existing explicit Cookie header (case-insensitively) without duplicating header keys
    $mergedStep = engineCompilerStep([
        new Parameter(name: 'cookie', in: ParameterIn::Header, value: 'pre=1'),
        new Parameter(name: 'session_id', in: ParameterIn::Cookie, value: 'abc123'),
    ]);
    $mergedCompiled = $compiler->compile(new EvaluationContext($context, $mergedStep, $document));

    expect($mergedCompiled['payload']->header)->toBe(['Cookie' => 'pre=1; session_id=abc123'])
        ->and($mergedCompiled['payload']->cookie)->toBe(['session_id' => 'abc123'])
        ->and($mergedCompiled['payload']->query)->toBe([])
        ->and($mergedCompiled['payload']->auto)->toBe([]);
});
