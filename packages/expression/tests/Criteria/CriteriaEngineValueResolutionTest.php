<?php

declare(strict_types=1);

namespace Alama\Arazzo\Tests\Expression\Criteria;

use Alama\Arazzo\Contracts\Data\EvaluationContext;
use Alama\Arazzo\Contracts\Exceptions\ExpressionSyntaxException;
use Alama\Arazzo\Contracts\Spec\ArazzoDocument;
use Alama\Arazzo\Contracts\Spec\Components;
use Alama\Arazzo\Contracts\Spec\Enum\ExpressionType;
use Alama\Arazzo\Contracts\Spec\Enum\SourceType;
use Alama\Arazzo\Contracts\Spec\Enum\SpecVersion;
use Alama\Arazzo\Contracts\Spec\Expression as SpecExpression;
use Alama\Arazzo\Contracts\Spec\Info;
use Alama\Arazzo\Contracts\Spec\Selector;
use Alama\Arazzo\Contracts\Spec\SourceDescription;
use Alama\Arazzo\Contracts\State\WorkflowContext;
use Alama\Arazzo\Expression\Expression;

function valueContext(?string $stepId = null): EvaluationContext
{
    return new EvaluationContext(
        new WorkflowContext('def-1', [], [], [], 'wf-1', 'exec-1'),
        $stepId,
    );
}

function valueEngine(): Expression
{
    return Expression::make();
}

it('passes non-string, non-expression values straight through', function (): void {
    expect(valueEngine()->resolveValue(42, valueContext()))->toBe(42)
        ->and(valueEngine()->resolveValue(null, valueContext()))->toBeNull()
        ->and(valueEngine()->resolveValue(['a'], valueContext()))->toBe(['a'])
        ->and(valueEngine()->resolveValue(true, valueContext()))->toBeTrue();
});

it('returns a plain string with no runtime expression untouched', function (): void {
    expect(valueEngine()->resolveValue('plain text', valueContext()))->toBe('plain text');
});

it('interpolates a string carrying the {$...} template form', function (): void {
    $context = new EvaluationContext(new WorkflowContext('def-1', ['name' => 'Ada'], [], [], 'wf-1', 'exec-1'), 'step-a');

    expect(valueEngine()->resolveValue('{$inputs.name}', $context))->toBe('Ada');
});

it('normalises the bare $inputs.x spelling into the template form', function (): void {
    $context = new EvaluationContext(new WorkflowContext('def-1', ['name' => 'Ada'], [], [], 'wf-1', 'exec-1'), 'step-a');

    expect(valueEngine()->resolveValue('$inputs.name', $context))->toBe('Ada');
});

it('preserves native types when resolving bare runtime expressions', function (): void {
    $context = new EvaluationContext(
        new WorkflowContext('def-1', ['count' => 15, 'enabled' => true, 'tags' => ['a', 'b']], [], [], 'wf-1', 'exec-1'),
        'step-a',
    );

    expect(valueEngine()->resolveValue('$inputs.count', $context))->toBe(15)
        ->and(valueEngine()->resolveValue('$inputs.enabled', $context))->toBeTrue()
        ->and(valueEngine()->resolveValue('$inputs.tags', $context))->toBe(['a', 'b'])
        ->and(valueEngine()->resolveValue('$inputs.missing', $context))->toBeNull();
});

it('forwards the ${inputs.x} spelling to the interpolator', function (): void {
    $context = new EvaluationContext(new WorkflowContext('def-1', ['name' => 'Ada'], [], [], 'wf-1', 'exec-1'), 'step-a');

    expect(valueEngine()->resolveValue('${inputs.name}', $context))->toBe('Ada');
});

it('forwards an embedded ${inputs.x} spelling to the interpolator', function (): void {
    $context = new EvaluationContext(new WorkflowContext('def-1', ['name' => 'Ada'], [], [], 'wf-1', 'exec-1'), 'step-a');

    expect(valueEngine()->resolveValue('user-${inputs.name}', $context))->toBe('user-Ada');
});

it('resolves every Arazzo runtime-expression spelling end to end', function (): void {
    $engine = valueEngine();
    $workflowContext = new WorkflowContext('def-1', ['name' => 'Ada'], [], [], 'wf-1', 'exec-1');
    $context = new EvaluationContext($workflowContext, 'step-a');

    expect($engine->resolveValue('{$inputs.name}', $context))->toBe('Ada')
        ->and($engine->resolveValue('${inputs.name}', $context))->toBe('Ada')
        ->and($engine->resolveValue('$inputs.name', $context))->toBe('Ada')
        ->and($engine->resolveValue('user-{$inputs.name}', $context))->toBe('user-Ada')
        ->and($engine->resolveValue('user-${inputs.name}', $context))->toBe('user-Ada')
        ->and($engine->resolveValue('${inputs.name}', new EvaluationContext($workflowContext)))->toBe('Ada');
});

it('leaves a dollar string alone when the character after it is not a letter', function (): void {
    expect(valueEngine()->resolveValue('$5 and $6', valueContext('step-a')))->toBe('$5 and $6');
});

it('preserves native types for bare runtime expressions (#539 S1)', function (): void {
    $context = new EvaluationContext(
        new WorkflowContext('def-1', ['count' => 42, 'flag' => false, 'tags' => ['a', 'b'], 'ratio' => 1.5, 'none' => null], [], [], 'wf-1', 'exec-1'),
        'step-a',
    );

    expect(valueEngine()->resolveValue('$inputs.count', $context))->toBe(42)
        ->and(valueEngine()->resolveValue('$inputs.flag', $context))->toBeFalse()
        ->and(valueEngine()->resolveValue('$inputs.tags', $context))->toBe(['a', 'b'])
        ->and(valueEngine()->resolveValue('$inputs.ratio', $context))->toBe(1.5)
        ->and(valueEngine()->resolveValue('$inputs.none', $context))->toBeNull();
});

it('preserves native types across all recognised bare Arazzo runtime expression roots (#539 R1)', function (): void {
    $document = new ArazzoDocument(
        arazzo: '1.1.0',
        info: new Info(title: 'Test', summary: null, description: null, version: '1.0.0'),
        sourceDescriptions: [
            new SourceDescription(name: 'petstore', url: 'https://petstore.example.com/openapi.yaml', type: SourceType::Openapi),
        ],
        workflows: [],
        components: new Components(inputs: [], parameters: [], successActions: [], failureActions: []),
        specificationExtensions: [],
        specVersion: SpecVersion::V1_1,
        self: 'https://example.com/workflows/pets.arazzo.yaml',
    );

    $workflowContext = new WorkflowContext(
        definitionId: 'def-1',
        inputs: ['count' => 42],
        steps: [
            'step-a' => [
                'request' => [
                    'url' => 'https://api.example.com/items',
                    'method' => 'POST',
                    'headers' => ['X-Trace' => 'trace-1'],
                ],
                'response' => [
                    'statusCode' => 201,
                    'body' => ['active' => false, 'score' => 9.5, 'items' => [1, 2], 'retries' => 3],
                ],
                'outputs' => ['total' => 7],
            ],
        ],
        components: ['parameters' => ['limit' => 25]],
        workflowId: 'wf-1',
        executionId: 'exec-1',
        workflows: ['wf-other' => ['inputs' => [], 'outputs' => ['enabled' => true]]],
    );
    $context = new EvaluationContext($workflowContext, 'step-a', $document);
    $engine = valueEngine();

    expect($engine->resolveValue('$inputs.count', $context))->toBe(42)
        ->and($engine->resolveValue('$outputs.total', $context))->toBe(7)
        ->and($engine->resolveValue('$steps.step-a.outputs.total', $context))->toBe(7)
        ->and($engine->resolveValue('$steps.step-a.response.body#/items', $context))->toBe([1, 2])
        ->and($engine->resolveValue('$response.statusCode', $context))->toBe(201)
        ->and($engine->resolveValue('$response.body#/active', $context))->toBeFalse()
        ->and($engine->resolveValue('$response.body#/score', $context))->toBe(9.5)
        ->and($engine->resolveValue('$request.header.X-Trace', $context))->toBe('trace-1')
        ->and($engine->resolveValue('$statusCode', $context))->toBe(201)
        ->and($engine->resolveValue('$method', $context))->toBe('POST')
        ->and($engine->resolveValue('$url', $context))->toBe('https://api.example.com/items')
        ->and($engine->resolveValue('$workflows.wf-other.outputs.enabled', $context))->toBeTrue()
        ->and($engine->resolveValue('$components.parameters.limit', $context))->toBe(25)
        ->and($engine->resolveValue('$sourceDescriptions.petstore.url', $context))->toBe('https://petstore.example.com/openapi.yaml')
        ->and($engine->resolveValue('$self', $context))->toBe('https://example.com/workflows/pets.arazzo.yaml')
        ->and($engine->resolveValue('$message.payload#/retries', $context))->toBe(3);
});

it('leaves non-expression dollar literals untouched (#539 S2, C1)', function (string $literal): void {
    expect(valueEngine()->resolveValue($literal, valueContext('step-a')))->toBe($literal);
})->with([
    '$',
    '$USD',
    '$foo',
    '$price',
    '$100',
    '$EUR.rate',
    '$urlencoded',
    '$selfie',
    '$inputsX.count',
    '$inputs-foo',
    '$methods',
    '$statusCodes',
    '$url!',
    "\$url\n",
]);

it('still rejects malformed expressions under a recognised Arazzo root (#539)', function (string $raw): void {
    valueEngine()->resolveValue($raw, valueContext('step-a'));
})->with([
    '$inputs.',
    '$steps',
    '$response.nope',
    '$url.extra',
    '$self.foo',
])->throws(ExpressionSyntaxException::class);

it('still rejects explicit SpecExpression DTOs with unknown roots (#539)', function (): void {
    valueEngine()->resolveValue(new SpecExpression('$USD'), valueContext('step-a'));
})->throws(ExpressionSyntaxException::class);

it('leaves a bare dollar expression containing whitespace alone', function (): void {
    expect(valueEngine()->resolveValue('$inputs.a and more', valueContext('step-a')))
        ->toBe('$inputs.a and more');
});

it('routes a Selector to the selector evaluator with the step id', function (): void {
    $context = new EvaluationContext(
        new WorkflowContext(
            'def-1',
            [],
            ['step-a' => ['response' => ['body' => ['id' => 'selected']]]],
            [],
            'wf-1',
            'exec-1',
        ),
        'step-a',
    );
    $selector = new Selector(null, '$.id', ExpressionType::JsonPath);

    expect(valueEngine()->resolveValue($selector, $context))->toBe('selected');
});

it('routes an Expression to the expression evaluator with the step id', function (): void {
    $context = new EvaluationContext(new WorkflowContext('def-1', ['count' => 7], [], [], 'wf-1', 'exec-1'), 'step-a');
    $expression = new SpecExpression('$inputs.count');

    expect(valueEngine()->resolveValue($expression, $context))->toBe(7);
});

it('resolves expressions when no step id is supplied', function (): void {
    $context = new EvaluationContext(new WorkflowContext('def-1', ['name' => 'Ada'], [], [], 'wf-1', 'exec-1'));

    expect(valueEngine()->resolveValue('{$inputs.name}', $context))->toBe('Ada');
});

it('returns empty root for a Selector when no step id is supplied', function (): void {
    $context = new EvaluationContext(
        new WorkflowContext(
            'def-1',
            [],
            ['' => ['response' => ['body' => ['id' => 'selected']]]],
            [],
            'wf-1',
            'exec-1',
        ),
        '',
    );

    expect(valueEngine()->resolveValue(new Selector(null, '$.id', ExpressionType::JsonPath), $context))
        ->toBe('selected');
});
