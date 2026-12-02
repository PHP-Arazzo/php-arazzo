<?php

declare(strict_types=1);

namespace Alama\Arazzo\Tests\Expression\Criteria;

use Alama\Arazzo\Contracts\Spec\StepFactory;
use Alama\Arazzo\Contracts\Spec\StepFlow;
use Alama\Arazzo\Contracts\Spec\StepIo;
use Alama\Arazzo\Contracts\State\WorkflowContext;
use Alama\Arazzo\Expression\Expression;

it('applies the receive default through the evaluation engine', function (): void {
    $engine = Expression::create();
    $step = StepFactory::async('wait', null, new StepFlow(), new StepIo(), 'receive', 'channels/x');

    $received = (new WorkflowContext('def_1'))->withStepResult('wait', ['messageReceived' => true]);

    expect($engine->evaluateSuccessCriteria($step, $received))->toBeTrue()
        ->and($engine->evaluateSuccessCriteria($step, new WorkflowContext('def_1')))->toBeFalse();
});

it('applies the operation 2xx default through the evaluation engine', function (): void {
    $engine = Expression::create();
    $step = StepFactory::http('op', null, new StepFlow(), new StepIo(), operationId: 'findPet');

    $ok = (new WorkflowContext('def_1'))->withStepResponse('op', ['statusCode' => 200, 'headers' => [], 'body' => []]);
    $error = (new WorkflowContext('def_1'))->withStepResponse('op', ['statusCode' => 500, 'headers' => [], 'body' => []]);

    expect($engine->evaluateSuccessCriteria($step, $ok))->toBeTrue()
        ->and($engine->evaluateSuccessCriteria($step, $error))->toBeFalse();
});

it('evaluates sub-workflow steps without criteria from child outcome', function (): void {
    $engine = Expression::create();
    $step = StepFactory::workflow('call-child', null, new StepFlow(), new StepIo(), workflowId: 'childFlow');

    $succeeded = (new WorkflowContext('def_1'))->withStepResponse('call-child', ['statusCode' => 200, 'headers' => [], 'body' => []]);
    $failedByCategory = (new WorkflowContext('def_1'))->withStepResponse('call-child', ['statusCode' => 500, 'headers' => [], 'body' => [], 'failureCategory' => 'subworkflow']);
    $failedAsync = (new WorkflowContext('def_1'))->withStepResult('call-child', ['statusCode' => 500, 'failureCategory' => 'subworkflow']);

    expect($engine->evaluateSuccessCriteria($step, $succeeded))->toBeTrue()
        ->and($engine->evaluateSuccessCriteria($step, $failedByCategory))->toBeFalse()
        ->and($engine->evaluateSuccessCriteria($step, $failedAsync))->toBeFalse();
});

it('fails default HTTP criteria when the step record is missing or statusCode is null or malformed', function (mixed $statusCode): void {
    $engine = Expression::create();
    $step = StepFactory::http('op', null, new StepFlow(), new StepIo(), operationId: 'findPet');

    $context = (new WorkflowContext('def_1'))->withStepResponse('op', [
        'statusCode' => $statusCode,
        'headers' => [],
        'body' => [],
    ]);

    expect($engine->evaluateSuccessCriteria($step, $context))->toBeFalse();
})->with([
    'null' => [null],
    'trailing garbage' => ['200abc'],
    'leading/trailing whitespace' => [' 200 '],
    'plus sign' => ['+200'],
    'minus sign' => ['-200'],
    'empty string' => [''],
    'float' => [200.0],
    'bool' => [true],
    'array' => [[200]],
    '199 string' => ['199'],
    '300 string' => ['300'],
    '500 string' => ['500'],
]);

it('accepts strictly digit-only 2xx string status codes for default HTTP criteria', function (string $statusCode): void {
    $engine = Expression::create();
    $step = StepFactory::http('op', null, new StepFlow(), new StepIo(), operationId: 'findPet');

    $context = (new WorkflowContext('def_1'))->withStepResponse('op', [
        'statusCode' => $statusCode,
        'headers' => [],
        'body' => [],
    ]);

    expect($engine->evaluateSuccessCriteria($step, $context))->toBeTrue();
})->with(['200', '204', '299']);

it('fails default HTTP criteria when no step record exists', function (): void {
    $engine = Expression::create();
    $step = StepFactory::http('op', null, new StepFlow(), new StepIo(), operationId: 'findPet');

    expect($engine->evaluateSuccessCriteria($step, new WorkflowContext('def_1')))->toBeFalse();
});

it('fails default sub-workflow criteria when record is missing or statusCode is null or malformed', function (): void {
    $engine = Expression::create();
    $step = StepFactory::workflow('call-child', null, new StepFlow(), new StepIo(), workflowId: 'childFlow');

    $missing = new WorkflowContext('def_1');
    $nullStatus = (new WorkflowContext('def_1'))->withStepResponse('call-child', ['statusCode' => null, 'headers' => [], 'body' => []]);
    $malformedStatus = (new WorkflowContext('def_1'))->withStepResponse('call-child', ['statusCode' => '200abc', 'headers' => [], 'body' => []]);
    $stringOk = (new WorkflowContext('def_1'))->withStepResponse('call-child', ['statusCode' => '200', 'headers' => [], 'body' => []]);

    expect($engine->evaluateSuccessCriteria($step, $missing))->toBeFalse()
        ->and($engine->evaluateSuccessCriteria($step, $nullStatus))->toBeFalse()
        ->and($engine->evaluateSuccessCriteria($step, $malformedStatus))->toBeFalse()
        ->and($engine->evaluateSuccessCriteria($step, $stringOk))->toBeTrue();
});
