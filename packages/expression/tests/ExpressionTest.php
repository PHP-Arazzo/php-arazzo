<?php

declare(strict_types=1);

use Alama\Arazzo\Contracts\Data\EvaluationContext;
use Alama\Arazzo\Contracts\Data\ExpressionReference;
use Alama\Arazzo\Contracts\Data\ReferenceKind;
use Alama\Arazzo\Contracts\Exceptions\ExpressionSyntaxException;
use Alama\Arazzo\Contracts\Interfaces\ExpressionInterface;
use Alama\Arazzo\Contracts\Policy\InterpolationPolicy;
use Alama\Arazzo\Contracts\Spec\Enum\ExpressionType;
use Alama\Arazzo\Contracts\Spec\Expression as SpecExpression;
use Alama\Arazzo\Contracts\Spec\Selector;
use Alama\Arazzo\Contracts\State\WorkflowContext;
use Alama\Arazzo\Expression\Expression;

it('implements ExpressionInterface', function () {
    $engine = Expression::create();

    expect($engine)->toBeInstanceOf(ExpressionInterface::class);
});

it('parses valid and invalid expressions', function () {
    $engine = Expression::create();

    expect($engine->parseExpression('$inputs.userId'))
        ->toBeNull()
        ->and($engine->parseExpression('invalid expr'))
        ->toBeInstanceOf(ExpressionSyntaxException::class);
});

it('projects expression references statically', function () {
    $engine = Expression::create();

    $ref = $engine->expressionReferences('$inputs.userId');
    expect($ref)->toBeInstanceOf(ExpressionReference::class)
        ->and($ref->kind)->toBe(ReferenceKind::Input)
        ->and($ref->target)->toBe('userId')
        ->and($engine->expressionReferences('bad'))->toBeNull();
});

it('declares evaluate, evaluateSelector, evaluateRawSelector, xpath and jsonPath on the public interface', function () {
    $reflection = new ReflectionClass(ExpressionInterface::class);

    expect($reflection->hasMethod('evaluate'))->toBeTrue()
        ->and($reflection->hasMethod('evaluateSelector'))->toBeTrue()
        ->and($reflection->hasMethod('evaluateRawSelector'))->toBeTrue()
        ->and($reflection->hasMethod('xpath'))->toBeTrue()
        ->and($reflection->hasMethod('jsonPath'))->toBeTrue()
        ->and($reflection->hasMethod('supportedSelectorVersions'))->toBeTrue()
        ->and($reflection->hasMethod('selectorPlugins'))->toBeFalse();
});

it('evaluates expressions through the public face', function () {
    $engine = Expression::create();
    $context = new EvaluationContext((new WorkflowContext('def_1'))->withStepResponse('step1', [
        'statusCode' => 201,
        'body' => ['userId' => 'user-123'],
    ]), 'step1');

    expect($engine->evaluate(new SpecExpression('{$steps.step1.response.body#/userId}'), $context))
        ->toBe('user-123');
});

it('evaluates raw jsonpath queries through the public face', function () {
    $engine = Expression::create();

    expect($engine->jsonPath('$.store.book[1].title', [
        'store' => ['book' => [
            ['title' => 'A'], ['title' => 'B'],
        ]],
    ]))->toBe('B');
});

it('creates an engine via create() static factory', function () {
    $engine = Expression::create();

    expect($engine)->toBeInstanceOf(ExpressionInterface::class)
        ->and($engine)->toBeInstanceOf(Expression::class);
});

it('evaluates xpath queries through the public face', function () {
    $engine = Expression::create();

    expect($engine->supportedSelectorVersions(ExpressionType::XPath))->toBe(['xpath-10', 'xpath-31']);
    expect($engine->xpath('/root/user/name', '<root><user><name>Ada</name></user></root>', 'xpath-10'))->toBe('Ada');
    expect($engine->xpath('/root/user/name', '<root><user><name>Ada</name></user></root>', 'xpath-31'))->toBe('Ada');
});

it('evaluates raw selectors through the public face', function () {
    $engine = Expression::create();

    expect($engine->evaluateRawSelector(ExpressionType::JsonPath, '$.name', ['name' => 'Ada']))->toBe('Ada');
});

it('exposes immutable InterpolationPolicy following the *Policy standard', function () {
    $default = InterpolationPolicy::default();
    $custom = $default->withStringify(fn (mixed $v): string => strtoupper((string) $v));

    expect($default)->toBeInstanceOf(InterpolationPolicy::class)
        ->and($default->getStringify())->toBeNull()
        ->and($custom)->not->toBe($default)
        ->and($custom->getStringify())->not->toBeNull();
});

it('evaluates selectors through the public face', function () {
    $engine = Expression::create();
    $context = (new WorkflowContext('test'))->withStepResponse('step1', [
        'statusCode' => 200,
        'headers' => [],
        'body' => ['userId' => 'user-123'],
    ]);

    $selector = new Selector(type: ExpressionType::JsonPath, selector: '$.userId', context: null);

    expect($engine->evaluateSelector($selector, new EvaluationContext($context, 'step1')))->toBe('user-123');
});
