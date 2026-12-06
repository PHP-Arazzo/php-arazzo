<?php

declare(strict_types=1);

namespace Alama\Arazzo\Tests\Expression\Criteria;

use Alama\Arazzo\Contracts\Spec\Expression as SpecExpression;
use Alama\Arazzo\Contracts\State\WorkflowContext;
use Alama\Arazzo\Expression\Data\EvaluationContext;
use Alama\Arazzo\Expression\Expression;
use Alama\Arazzo\Expression\Plugins\Expression\JsonPathExpressionPlugin;

it('claims only jsonpath expressions', function (string $raw, bool $expected): void {
    $plugin = new JsonPathExpressionPlugin(Expression::create());

    expect($plugin->supports(new SpecExpression($raw)))->toBe($expected);
})->with([
    // JSONPath roots: the sigil followed by a member/index step, or nothing.
    ['$', true],
    ['$.foo', true],
    ["$['a']", true],
    ['$[0]', true],
    ['$..id', true],
    ['$[?(@.price < 10)]', true],
    ['@', true],
    ['@.x', true],
    ['@[0]', true],

    // Arazzo runtime references: never JSONPath, whatever they look like.
    ['$outputs.workflow_order_id', false],
    ['$statusCode', false],
    ['$self', false],
    ['$url', false],
    ['$method', false],
    ['$message.payload', false],
    ['$inputs.user', false],
    ['$steps.s1.outputs.x', false],
    ['$response.body#/id', false],
    ['$request.header.X', false],
    ['$workflows.w.outputs.x', false],
    ['${steps.s1.outputs.x}', false],
]);

it('evaluates every Arazzo runtime reference exactly like the expression engine', function (string $raw): void {
    $context = (new WorkflowContext('def_1'))->withStepResult('s1', [
        'outputs' => ['workflow_order_id' => 'ord_9'],
        'response' => ['statusCode' => 200, 'headers' => [], 'body' => ['id' => 7]],
    ]);
    $input = new EvaluationContext($context, 's1');
    $expression = Expression::create();
    $facade = Expression::create();

    expect($facade->evaluate(new SpecExpression($raw), $input))
        ->toBe($expression->evaluate(new SpecExpression($raw), $input));
})->with([
    '$outputs.workflow_order_id',
    '$statusCode',
    '$self',
    '$url',
    '$method',
    '$message.payload',
]);

it('queries response body not context internals', function (): void {
    $context = (new WorkflowContext('def_1'))->withStepResponse('s1', [
        'statusCode' => 200,
        'headers' => [],
        'body' => ['errorCount' => 0],
    ]);
    $evalContext = new EvaluationContext($context, 's1');
    $engine = Expression::create();

    $scalarBodyContext = new EvaluationContext(
        (new WorkflowContext('def_1'))->withStepResponse('s1', [
            'statusCode' => 200,
            'headers' => [],
            'body' => 'plain text',
        ]),
        's1',
    );

    expect($engine->evaluate(new SpecExpression('$.errorCount'), $evalContext))->toBe(0)
        ->and($engine->evaluate(new SpecExpression('$.currentStepId'), $evalContext))->toBe([])
        ->and($engine->evaluate(new SpecExpression('$.errorCount'), $scalarBodyContext))->toBe([]);
});
