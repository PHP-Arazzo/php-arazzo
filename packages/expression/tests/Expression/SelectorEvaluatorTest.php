<?php

declare(strict_types=1);

namespace Alama\Arazzo\Tests\Expression;

use Alama\Arazzo\Contracts\Spec\Enum\ExpressionType;
use Alama\Arazzo\Contracts\Spec\Selector;
use Alama\Arazzo\Contracts\State\WorkflowContext;
use Alama\Arazzo\Expression\Data\EvaluationContext;
use Alama\Arazzo\Expression\ExpressionDependencyProvider;
use Alama\Arazzo\Expression\SelectorEvaluator;

function selectorEvaluator(): SelectorEvaluator
{
    return (new ExpressionDependencyProvider())->getSelectorEvaluator();
}

it('evaluates JSONPath selector against the default response body context', function () {
    $evaluator = selectorEvaluator();

    $selector = new Selector(
        type: ExpressionType::JsonPath,
        selector: '$.userId',
        context: null,
    );

    $context = (new WorkflowContext('test'))->withStepResponse('step1', [
        'statusCode' => 200,
        'headers' => [],
        'body' => ['userId' => 'user-123'],
    ]);

    $result = $evaluator->evaluate($selector, new EvaluationContext($context, 'step1'));

    expect($result)->toBe('user-123');
});

it('evaluates JSONPointer selector against the default response body context', function () {
    $evaluator = selectorEvaluator();

    $selector = new Selector(
        type: ExpressionType::JsonPointer,
        selector: '/userId',
        context: null,
    );

    $context = (new WorkflowContext('test'))->withStepResponse('step1', [
        'statusCode' => 200,
        'headers' => [],
        'body' => ['userId' => 'user-123'],
    ]);

    $result = $evaluator->evaluate($selector, new EvaluationContext($context, 'step1'));

    expect($result)->toBe('user-123');
});

it('evaluates XPath selector', function () {
    $evaluator = selectorEvaluator();

    $xml = '<root><inputs><userId>user-123</userId></inputs></root>';

    $selector = new Selector(
        type: ExpressionType::XPath,
        selector: '//inputs/userId/text()',
        context: '{$inputs.xmlData}', // Using expression to select the XML data from context
    );

    $context = new WorkflowContext(
        definitionId: 'test',
        inputs: ['xmlData' => $xml],
    );

    $result = $evaluator->evaluate($selector, new EvaluationContext($context, 'step1'));

    expect($result)->toBe('user-123');
});

it('evaluates selector with context expression', function () {
    $evaluator = selectorEvaluator();

    $selector = new Selector(
        type: ExpressionType::JsonPointer,
        selector: '/userId',
        context: '{$inputs.userObject}',
    );

    $context = new WorkflowContext(
        definitionId: 'test',
        inputs: [
            'userObject' => [
                'userId' => 'user-123',
                'name' => 'John Doe',
            ],
        ],
    );

    $result = $evaluator->evaluate($selector, new EvaluationContext($context, 'step1'));

    expect($result)->toBe('user-123');
});

it('evaluates namespaced XPath selector when namespaces are declared', function () {
    $evaluator = selectorEvaluator();

    $xml = '<ns:root xmlns:ns="http://example.com/ns"><ns:item>widget</ns:item></ns:root>';

    $selector = new Selector(
        type: ExpressionType::XPath,
        selector: '/ns:root/ns:item',
        context: '{$inputs.xmlData}',
        namespaces: ['ns' => 'http://example.com/ns'],
    );

    $context = new WorkflowContext(
        definitionId: 'test',
        inputs: ['xmlData' => $xml],
    );

    $result = $evaluator->evaluate($selector, new EvaluationContext($context, 'step1'));

    expect($result)->toBe('widget');
});
