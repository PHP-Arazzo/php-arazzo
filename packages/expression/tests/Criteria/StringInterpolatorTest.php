<?php

declare(strict_types=1);

namespace Alama\Arazzo\Tests\Expression\Criteria;

use Alama\Arazzo\Contracts\Data\EmbeddedSegment;
use Alama\Arazzo\Contracts\Data\EvaluationContext;
use Alama\Arazzo\Contracts\Interfaces\ExpressionInterface;
use Alama\Arazzo\Contracts\Spec\ArazzoDocument;
use Alama\Arazzo\Contracts\Spec\Components;
use Alama\Arazzo\Contracts\Spec\Enum\SourceType;
use Alama\Arazzo\Contracts\Spec\Enum\SpecVersion;
use Alama\Arazzo\Contracts\Spec\Expression as SpecExpression;
use Alama\Arazzo\Contracts\Spec\Info;
use Alama\Arazzo\Contracts\Spec\SourceDescription;
use Alama\Arazzo\Contracts\State\WorkflowContext;
use Alama\Arazzo\Expression\Criteria\StringInterpolator;
use Alama\Arazzo\Expression\Expression;
use Mockery;

function segments(array $pairs): array
{
    $out = [];
    $offset = 0;

    foreach ($pairs as [$isExpression, $text]) {
        $out[] = new EmbeddedSegment($isExpression, $text, $offset);
        $offset += strlen($text);
    }

    return $out;
}

function grammarInterpolator(): StringInterpolator
{
    return new StringInterpolator(Expression::make());
}

it('interpolates multiple expressions in a string', function () {
    $context = new WorkflowContext('wf1', ['token' => 'abc1234', 'userId' => 42]);
    $evaluator = Mockery::mock(ExpressionInterface::class);
    $evaluator->shouldReceive('parseEmbedded')->andReturn(segments([
        [false, 'Bearer '],
        [true, '$inputs.token'],
        [false, ' for user '],
        [true, '$inputs.userId'],
    ]));
    $evaluator->shouldReceive('evaluate')->andReturnUsing(function ($expr, $ctx) {
        $raw = $expr->raw;
        if ($raw === '{$inputs.token}') {
            return 'abc1234';
        }
        if ($raw === '{$inputs.userId}') {
            return 42;
        }

        return null;
    });

    $interpolator = new StringInterpolator($evaluator);

    $result = $interpolator->interpolate('Bearer {$inputs.token} for user {$inputs.userId}', new EvaluationContext($context, 'step1'));

    expect($result)->toBe('Bearer abc1234 for user 42');
});

it('json encodes complex values', function () {
    $context = new WorkflowContext('wf1', ['user' => ['id' => 42, 'name' => 'Alice']]);
    $evaluator = Mockery::mock(ExpressionInterface::class);
    $evaluator->shouldReceive('parseEmbedded')->andReturn(segments([
        [false, 'User data: '],
        [true, '$inputs.user'],
    ]));
    $evaluator->shouldReceive('evaluate')->andReturn(['id' => 42, 'name' => 'Alice']);

    $interpolator = new StringInterpolator($evaluator);

    $result = $interpolator->interpolate('User data: {$inputs.user}', new EvaluationContext($context, 'step1'));

    expect($result)->toBe('User data: {"id":42,"name":"Alice"}');
});

it('leaves missing expressions blank', function () {
    $context = new WorkflowContext('wf1', []);
    $evaluator = Mockery::mock(ExpressionInterface::class);
    $evaluator->shouldReceive('parseEmbedded')->andReturn(segments([
        [false, 'Bearer '],
        [true, '$inputs.missing'],
    ]));
    $evaluator->shouldReceive('evaluate')->andReturn(null);

    $interpolator = new StringInterpolator($evaluator);

    $result = $interpolator->interpolate('Bearer {$inputs.missing}', new EvaluationContext($context, 'step1'));

    expect($result)->toBe('Bearer ');
});

it('interpolates the ${...} spelling and mixes it with the {$...} spelling', function () {
    $context = new WorkflowContext('wf1', ['token' => 'abc1234', 'userId' => 42]);
    $evaluator = Mockery::mock(ExpressionInterface::class);
    // Both spellings must reach the evaluator in the canonical {$...} form.
    $evaluator->shouldReceive('evaluate')->andReturnUsing(function ($expr) {
        expect($expr->raw)->toStartWith('{$')->not()->toContain('${');

        return match ($expr->raw) {
            '{$inputs.token}' => 'abc1234',
            '{$inputs.userId}' => 42,
            default => null,
        };
    });
    $evaluator->shouldReceive('parseEmbedded')->andReturnUsing(function ($raw) {
        return match ($raw) {
            'Bearer ${inputs.token}' => segments([
                [false, 'Bearer '],
                [true, '$inputs.token'],
            ]),
            'u-${inputs.userId}' => segments([
                [false, 'u-'],
                [true, '$inputs.userId'],
            ]),
            '${inputs.token}/${inputs.userId}' => segments([
                [true, '$inputs.token'],
                [false, '/'],
                [true, '$inputs.userId'],
            ]),
            default => [],
        };
    });

    $interpolator = new StringInterpolator($evaluator);
    $evalContext = new EvaluationContext($context, 'step1');

    expect($interpolator->interpolate('Bearer ${inputs.token}', $evalContext))->toBe('Bearer abc1234')
        ->and($interpolator->interpolate('u-${inputs.userId}', $evalContext))->toBe('u-42')
        ->and($interpolator->interpolate('${inputs.token}/${inputs.userId}', $evalContext))->toBe('abc1234/42');
});

it('leaves a bare dollar that is not a braced expression alone', function () {
    $context = new WorkflowContext('wf1', ['token' => 'abc1234']);
    $evaluator = Mockery::mock(ExpressionInterface::class);
    $evaluator->shouldReceive('parseEmbedded')->andReturn(segments([
        [false, 'costs $5 and $token'],
    ]));
    $evaluator->shouldNotReceive('evaluate');

    $interpolator = new StringInterpolator($evaluator);

    expect($interpolator->interpolate('costs $5 and $token', new EvaluationContext($context, 'step1')))->toBe('costs $5 and $token');
});

it('returns a template without expressions untouched', function () {
    $context = new EvaluationContext(new WorkflowContext('wf1', []), 'step1');

    expect(grammarInterpolator()->interpolate('plain text', $context))->toBe('plain text');
});

it('interpolates adjacent expressions without inventing a separator', function () {
    $context = new EvaluationContext(new WorkflowContext('wf1', ['a' => 'A', 'b' => 'B']), 'step1');

    expect(grammarInterpolator()->interpolate('{$inputs.a}{$inputs.b}', $context))->toBe('AB');
});

it('passes a literal brace that does not open an expression through', function () {
    $context = new EvaluationContext(new WorkflowContext('wf1', ['x' => 'X']), 'step1');

    expect(grammarInterpolator()->interpolate('{not an expression} {$inputs.x}', $context))
        ->toBe('{not an expression} X');
});

it('closes an embedded expression at the first closing brace', function () {
    // A `}` inside a JSON Pointer is not a delimiter under any supported spec
    // version, so it ends the expression and the remainder stays literal.
    $context = new EvaluationContext(new WorkflowContext('wf1', ['user' => ['city' => 'Berlin']]), 'step1');

    expect(grammarInterpolator()->interpolate('{$inputs.user#/city}b}', $context))
        ->toBe('Berlinb}');
});

it('returns the template unchanged when an embedded expression is malformed', function () {
    // Runtime interpolation must stay lenient: the validator is the strict
    // path, while odd step data passes through verbatim.
    $context = new EvaluationContext(new WorkflowContext('wf1', []), 'step1');

    expect(grammarInterpolator()->interpolate('Hello {$inputs.name', $context))
        ->toBe('Hello {$inputs.name')
        ->and(grammarInterpolator()->interpolate('Bad {$inputs.}!', $context))
        ->toBe('Bad {$inputs.}!');
});

it('forwards $document so {$self} and {$sourceDescriptions.*} interpolate properly', function () {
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
    $evalContext = new EvaluationContext(new WorkflowContext('wf1', ['id' => 7]), 'step1', $document);
    $engine = Expression::make();

    expect($engine->interpolate('self={$self} url={$sourceDescriptions.petstore.url} type={$sourceDescriptions.petstore.type}', $evalContext))
        ->toBe('self=https://example.com/workflows/pets.arazzo.yaml url=https://petstore.example.com/openapi.yaml type=openapi')
        ->and($engine->interpolate('legacy=${sourceDescriptions.petstore.url}/${inputs.id}', $evalContext))
        ->toBe('legacy=https://petstore.example.com/openapi.yaml/7')
        ->and($engine->resolveValue('$self', $evalContext))
        ->toBe('https://example.com/workflows/pets.arazzo.yaml')
        ->and($engine->resolveValue('{$sourceDescriptions.petstore.url}', $evalContext))
        ->toBe('https://petstore.example.com/openapi.yaml')
        ->and($engine->resolveValue(new SpecExpression('$self'), $evalContext))
        ->toBe('https://example.com/workflows/pets.arazzo.yaml');
});

it('stringifies booleans as true and false during interpolation and header lookup', function () {
    $workflowContext = (new WorkflowContext('wf1', ['active' => true, 'enabled' => false]))
        ->withStepResponse('step1', [
            'statusCode' => 200,
            'headers' => ['X-Active' => true, 'X-Disabled' => false],
            'body' => [],
        ]);
    $evalContext = new EvaluationContext($workflowContext, 'step1');
    $engine = Expression::make();

    expect($engine->interpolate('active={$inputs.active} enabled={$inputs.enabled}', $evalContext))
        ->toBe('active=true enabled=false')
        ->and($evalContext->stepResponseHeader('step1', 'X-Active'))->toBe('true')
        ->and($evalContext->stepResponseHeader('step1', 'X-Disabled'))->toBe('false');
});
