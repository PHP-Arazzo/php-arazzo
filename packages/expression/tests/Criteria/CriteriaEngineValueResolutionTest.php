<?php

declare(strict_types=1);

namespace Alama\Arazzo\Tests\Expression\Criteria;

use Alama\Arazzo\Contracts\Data\EvaluationContext;
use Alama\Arazzo\Contracts\Spec\Enum\ExpressionType;
use Alama\Arazzo\Contracts\Spec\Expression as SpecExpression;
use Alama\Arazzo\Contracts\Spec\Selector;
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
