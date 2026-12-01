<?php

declare(strict_types=1);

namespace Tests\Execution;

use Alama\Arazzo\Contracts\Spec\Enum\CriterionType;
use Alama\Arazzo\Contracts\Spec\Step;
use Alama\Arazzo\Contracts\Spec\StepFlow;
use Alama\Arazzo\Contracts\Spec\StepIo;
use Alama\Arazzo\Contracts\Spec\StepTarget;
use Alama\Arazzo\Contracts\Spec\SuccessCriterion;
use Alama\Arazzo\Contracts\State\WorkflowContext;
use Alama\Arazzo\Expression\Criteria\CriteriaEvaluator;
use Alama\Arazzo\Expression\Criteria\Data\CriterionResultCollection;
use Alama\Arazzo\Expression\Criteria\Enum\CriterionOutcome;
use Alama\Arazzo\Expression\Expression;

beforeEach(function () {
    $this->evaluator = new CriteriaEvaluator(expression: Expression::create());
});

it('evaluates success criteria simple regex jsonpath', function () {
    $evaluator = $this->evaluator;

    $step = new Step(
        stepId: 'step1',
        description: null,
        target: new StepTarget(),
        flow: new StepFlow(),
        io: new StepIo(successCriteria: [
            new SuccessCriterion(null, '{$statusCode} == 200', CriterionType::Simple),
            new SuccessCriterion('{$statusCode}', '^20[0-1]$', CriterionType::Regex),
            new SuccessCriterion(null, '$.users[?(@.id==1)]', CriterionType::JsonPath),
        ]),
    );

    $context = (new WorkflowContext('def_1'))
        ->withStepRequest('step1', [])
        ->withStepResponse('step1', [
            'statusCode' => 200,
            'headers' => [],
            'body' => ['users' => [['id' => 1], ['id' => 2]]],
        ]);

    expect($evaluator->evaluateSuccessCriteria($step, $context))->toBeTrue();
});

it('evaluates xpath criteria against xml response bodies', function () {
    $evaluator = $this->evaluator;

    $step = new Step(
        stepId: 'step1',
        description: null,
        target: new StepTarget(),
        flow: new StepFlow(),
        io: new StepIo(successCriteria: [
            new SuccessCriterion(null, '/users/user[@id="1"]/name', CriterionType::XPath),
        ]),
    );

    $context = (new WorkflowContext('def_1'))->withStepResponse('step1', [
        'statusCode' => 200,
        'headers' => [],
        'body' => '<?xml version="1.0"?><users><user id="1"><name>Amy</name></user></users>',
    ]);

    expect($evaluator->evaluateSuccessCriteria($step, $context))->toBeTrue();

    $missingMatch = (new WorkflowContext('def_1'))->withStepResponse('step1', [
        'statusCode' => 200,
        'headers' => [],
        'body' => '<?xml version="1.0"?><users/>',
    ]);

    expect($evaluator->evaluateSuccessCriteria($step, $context))->toBeTrue()
        ->and($evaluator->evaluateSuccessCriteria($step, $missingMatch))->toBeFalse();
});

it('fails xpath criteria deterministically on non-xml bodies', function () {
    $evaluator = $this->evaluator;

    $step = new Step(
        stepId: 'step1',
        description: null,
        target: new StepTarget(),
        flow: new StepFlow(),
        io: new StepIo(successCriteria: [
            new SuccessCriterion(null, '/users', CriterionType::XPath),
        ]),
    );

    $context = (new WorkflowContext('def_1'))->withStepResponse('step1', [
        'statusCode' => 200,
        'headers' => [],
        'body' => ['not' => 'xml'],
    ]);

    expect($evaluator->evaluateSuccessCriteria($step, $context))->toBeFalse();
});

it('evaluateCriteria evaluates an arbitrary criteria list against the current step response, independent of successCriteria', function () {
    $evaluator = $this->evaluator;

    $step = new Step(
        stepId: 'step1',
        description: null,
        target: new StepTarget(),
        flow: new StepFlow(),
        io: new StepIo(successCriteria: []),
    );

    $context = (new WorkflowContext('def_1'))->withStepResponse('step1', [
        'statusCode' => 500,
        'headers' => [],
        'body' => [],
    ]);

    $criteria = [
        new SuccessCriterion('{$statusCode}', '^5\d\d$', CriterionType::Regex),
    ];

    $passResults = $evaluator->evaluateCriteria($criteria, $step, $context);

    expect($passResults->count())->toBe(1)
        ->and($passResults->results[0]->outcome)->toBe(CriterionOutcome::Passed);

    $failCriteria = [
        new SuccessCriterion('{$statusCode}', '^2\d\d$', CriterionType::Regex),
    ];

    $failResults = $evaluator->evaluateCriteria($failCriteria, $step, $context);

    expect($failResults->count())->toBe(1)
        ->and($failResults->results[0]->outcome)->toBe(CriterionOutcome::Failed);
});

it('evaluateCriteria returns true for an empty criteria list', function () {
    $evaluator = $this->evaluator;

    $step = new Step(
        stepId: 'step1',
        description: null,
        target: new StepTarget(),
        flow: new StepFlow(),
        io: new StepIo(successCriteria: []),
    );

    $context = new WorkflowContext('def_1');

    $emptyResults = $evaluator->evaluateCriteria([], $step, $context);

    expect($emptyResults)->toBeInstanceOf(CriterionResultCollection::class)
        ->and($emptyResults->count())->toBe(0);
});

it('simple criteria fail the step when the status code does not match', function () {
    $evaluator = $this->evaluator;

    $makeStep = fn (string $condition) => new Step(
        stepId: 'step1',
        description: null,
        target: new StepTarget(),
        flow: new StepFlow(),
        io: new StepIo(successCriteria: [new SuccessCriterion(null, $condition, CriterionType::Simple)]),
    );

    $ok = (new WorkflowContext('def_1'))->withStepResponse('step1', ['statusCode' => 200, 'headers' => [], 'body' => []]);
    $serverError = (new WorkflowContext('def_1'))->withStepResponse('step1', ['statusCode' => 500, 'headers' => [], 'body' => []]);

    expect($evaluator->evaluateSuccessCriteria($makeStep('$statusCode == 200'), $ok))->toBeTrue();
    expect($evaluator->evaluateSuccessCriteria($makeStep('$statusCode == 200'), $serverError))->toBeFalse();
    expect($evaluator->evaluateSuccessCriteria($makeStep('{$statusCode} == 200 && $statusCode < 300'), $ok))->toBeTrue();
});

it('malformed simple criteria fail deterministically instead of throwing', function () {
    $evaluator = $this->evaluator;

    $step = new Step(
        stepId: 'step1',
        description: null,
        target: new StepTarget(),
        flow: new StepFlow(),
        io: new StepIo(successCriteria: [new SuccessCriterion(null, '$statusCode === 200', CriterionType::Simple)]),
    );

    $context = (new WorkflowContext('def_1'))->withStepResponse('step1', ['statusCode' => 200, 'headers' => [], 'body' => []]);

    expect($evaluator->evaluateSuccessCriteria($step, $context))->toBeFalse();
});

it('jsonpath criteria evaluate against the declared context node', function () {
    $evaluator = $this->evaluator;

    $makeStep = fn (string $context) => new Step(
        stepId: 's2',
        description: null,
        target: new StepTarget(),
        flow: new StepFlow(),
        io: new StepIo(successCriteria: [new SuccessCriterion($context, '$[?(@.ok == true)]', CriterionType::JsonPath)]),
    );

    $context = (new WorkflowContext('def_1'))
        ->withStepResponse('s1', ['statusCode' => 200, 'headers' => [], 'body' => ['items' => [['ok' => true]]]])
        ->withStepOutput('s1', 'list', [['ok' => true]]);

    expect($evaluator->evaluateSuccessCriteria($makeStep('{$steps.s1.outputs.list}'), $context))->toBeTrue();

    $emptyContext = (new WorkflowContext('def_1'))
        ->withStepResponse('s1', ['statusCode' => 200, 'headers' => [], 'body' => []])
        ->withStepOutput('s1', 'list', []);

    expect($evaluator->evaluateSuccessCriteria($makeStep('{$steps.s1.outputs.list}'), $emptyContext))->toBeFalse();
});

it('jsonpath criteria without context fall back to the current response body', function () {
    $evaluator = $this->evaluator;

    $step = new Step(
        stepId: 'step1',
        description: null,
        target: new StepTarget(),
        flow: new StepFlow(),
        io: new StepIo(successCriteria: [new SuccessCriterion(null, '$.users[*].id', CriterionType::JsonPath)]),
    );

    $context = (new WorkflowContext('def_1'))->withStepResponse('step1', [
        'statusCode' => 200,
        'headers' => [],
        'body' => ['users' => [['id' => 1], ['id' => 2]]],
    ]);

    expect($evaluator->evaluateSuccessCriteria($step, $context))->toBeTrue();
});

it('regex criteria without a context fail instead of being skipped', function () {
    $evaluator = $this->evaluator;

    $step = new Step(
        stepId: 'step1',
        description: null,
        target: new StepTarget(),
        flow: new StepFlow(),
        io: new StepIo(successCriteria: [new SuccessCriterion(null, '^20[0-1]$', CriterionType::Regex)]),
    );

    $context = (new WorkflowContext('def_1'))->withStepResponse('step1', ['statusCode' => 200, 'headers' => [], 'body' => []]);

    expect($evaluator->evaluateSuccessCriteria($step, $context))->toBeFalse();
});

it('regex criteria against a missing context value fail deterministically', function () {
    $evaluator = $this->evaluator;

    $step = new Step(
        stepId: 'step1',
        description: null,
        target: new StepTarget(),
        flow: new StepFlow(),
        io: new StepIo(successCriteria: [new SuccessCriterion('{$response.header.X-Missing}', '^.*$', CriterionType::Regex)]),
    );

    $context = (new WorkflowContext('def_1'))->withStepResponse('step1', ['statusCode' => 200, 'headers' => [], 'body' => []]);

    expect($evaluator->evaluateSuccessCriteria($step, $context))->toBeFalse();
});
