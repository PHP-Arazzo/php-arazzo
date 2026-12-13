<?php

declare(strict_types=1);

namespace Alama\Arazzo\Tests\Engine\Runtime\State\Data;

use Alama\Arazzo\Contracts\State\WorkflowContext;
use Alama\Arazzo\Runtime\State\Data\ErrorEntry;
use Alama\Arazzo\Runtime\State\Data\ExecutionContext;
use Alama\Arazzo\Runtime\State\Data\StepResult;

describe('Engine ExecutionContext skippedSteps', function () {
    it('defaults to an empty skippedSteps list', function (): void {
        $context = ExecutionContext::start('exec_1', 'def_1', 'wf_1');

        expect($context->getSkippedSteps())->toBe([]);
    });

    it('carries skippedSteps through fromWorkflowContext', function (): void {
        $context = (new WorkflowContext('def_1'))
            ->withWorkflowId('wf_1')
            ->withExecutionId('exec_1')
            ->withSkippedSteps(['list', 'fetch']);

        $engineContext = ExecutionContext::fromWorkflowContext($context);

        expect($engineContext->getSkippedSteps())->toBe(['list', 'fetch']);
    });

    it('carries skippedSteps through toWorkflowContext', function (): void {
        $context = ExecutionContext::start('exec_1', 'def_1', 'wf_1')
            ->withSkippedSteps(['list']);

        $workflowContext = $context->toWorkflowContext();

        expect($workflowContext->getSkippedSteps())->toBe(['list']);
    });

    it('carries skippedSteps through toExecutionState', function (): void {
        $context = ExecutionContext::start('exec_1', 'def_1', 'wf_1')
            ->withSkippedSteps(['list']);

        $state = $context->toExecutionState();

        expect($state->getSkippedSteps())->toBe(['list']);
    });

    it('carries skippedSteps through withSkippedSteps immutably', function (): void {
        $context = ExecutionContext::start('exec_1', 'def_1', 'wf_1')
            ->withSkippedSteps(['list']);

        expect($context->getSkippedSteps())->toBe(['list']);

        $updated = $context->withSkippedSteps(['list', 'fetch']);

        expect($updated->getSkippedSteps())->toBe(['list', 'fetch'])
            ->and($context->getSkippedSteps())->toBe(['list']);
    });

    it('toArray includes skippedSteps key', function (): void {
        $context = ExecutionContext::start('exec_1', 'def_1', 'wf_1')
            ->withSkippedSteps(['list']);

        $array = $context->toArray();

        expect(array_key_exists('skippedSteps', $array))->toBeTrue()
            ->and($array['skippedSteps'])->toBe(['list']);
    });

    it('preserves skippedSteps across all 11 ExecutionContext mutators', function (): void {
        $context = ExecutionContext::start('exec_1', 'def_1', 'wf_1')
            ->withSkippedSteps(['s2']);

        $stepResult = StepResult::success(200, ['id' => 1], []);
        $errorEntry = new ErrorEntry('retry_exhausted', 's1', 3, 'limit reached');

        expect($context->withStepResult('s1', ['statusCode' => 200])->getSkippedSteps())->toBe(['s2'])
            ->and($context->withStepResult('s1', $stepResult)->getSkippedSteps())->toBe(['s2'])
            ->and($context->withStepAttempt('s1')->getSkippedSteps())->toBe(['s2'])
            ->and($context->spendStep()->getSkippedSteps())->toBe(['s2'])
            ->and($context->withWorkflow('wf_2')->getSkippedSteps())->toBe(['s2'])
            ->and($context->withCurrentStep('s3')->getSkippedSteps())->toBe(['s2'])
            ->and($context->withStatus('succeeded')->getSkippedSteps())->toBe(['s2'])
            ->and($context->enterWorkflow('wf_2')->getSkippedSteps())->toBe(['s2'])
            ->and($context->enterWorkflow('wf_2')->leaveWorkflow()->getSkippedSteps())->toBe(['s2'])
            ->and($context->withInputs(['key' => 'val'])->getSkippedSteps())->toBe(['s2'])
            ->and($context->withError($errorEntry)->getSkippedSteps())->toBe(['s2'])
            ->and($context->restoreBudget(4, ['wf_1'])->getSkippedSteps())->toBe(['s2']);
    });
});
