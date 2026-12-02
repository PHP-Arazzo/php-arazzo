<?php

declare(strict_types=1);

namespace Tests\Execution;

use Alama\Arazzo\Contracts\Spec\Action\SuccessGotoAction;
use Alama\Arazzo\Contracts\Spec\ArazzoDocument;
use Alama\Arazzo\Contracts\Spec\Components;
use Alama\Arazzo\Contracts\Spec\Expression;
use Alama\Arazzo\Contracts\Spec\Info;
use Alama\Arazzo\Contracts\Spec\Step;
use Alama\Arazzo\Contracts\Spec\StepFlow;
use Alama\Arazzo\Contracts\Spec\StepIo;
use Alama\Arazzo\Contracts\Spec\StepTarget;
use Alama\Arazzo\Contracts\Spec\Workflow;
use Alama\Arazzo\Expression\ExpressionInterface;
use Alama\Arazzo\Expression\Interfaces\EvaluationInputInterface;
use Alama\Arazzo\Runner\Execution\Enum\TransitionType;
use Alama\Arazzo\Runner\Sync\WorkflowEngine;
use Alama\Arazzo\Runtime\Policy\RetryPolicy;
use Alama\Arazzo\Runtime\State\Data\ExecutionContext;
use Alama\Arazzo\Tests\Expression\Support\TestExpression;

function skipEngineResolver(): ExpressionInterface
{
    return new class() extends TestExpression
    {
        public function evaluate(Expression $expression, EvaluationInputInterface $context): mixed
        {
            return $expression->raw;
        }
    };
}

function skipEngineWorkflow(array $steps): Workflow
{
    return new Workflow('workflow_1', null, null, null, [], $steps, [], [], [], []);
}

function skipEngineDocument(Workflow $workflow): ArazzoDocument
{
    return new ArazzoDocument('1.0.0', new Info('Test', null, null, '1.0.0'), [], [$workflow], new Components([], [], [], []), []);
}

function skipEngineStep(string $id, array $dependsOn = []): Step
{
    return new Step($id, null, new StepTarget(), new StepFlow(dependsOn: $dependsOn), new StepIo());
}

function skipEngineState(string $executionId = 'exec_1', string $definitionId = 'definition_1', string $workflowId = 'workflow_1', int $maxSteps = 1000): ExecutionContext
{
    return ExecutionContext::start($executionId, $definitionId, $workflowId, maxSteps: $maxSteps);
}

function skipEngineStepResult(array $outputs = []): array
{
    return ['outputs' => $outputs, 'statusCode' => 200, 'attempts' => 1];
}

describe('WorkflowEngine goto skip semantics', function () {
    it('goto transition sets skippedSteps to steps between source and target', function (): void {
        $create = skipEngineStep('create');
        $list = skipEngineStep('list');
        $fetch = skipEngineStep('fetch');
        $workflow = skipEngineWorkflow([$create, $list, $fetch]);
        $goto = new SuccessGotoAction('goto', 'fetch', null, []);
        $step = new Step('create', null, new StepTarget(), new StepFlow(onSuccess: [$goto]), new StepIo());
        $state = skipEngineState()->withStepResult('create', skipEngineStepResult());

        $transition = (new WorkflowEngine(skipEngineResolver(), new RetryPolicy()))->transition(
            skipEngineDocument($workflow), $workflow, $step, $state, true,
        );

        expect($transition->type)->toBe(TransitionType::Goto)
            ->and($transition->stepId)->toBe('fetch')
            ->and($transition->state->getSkippedSteps())->toBe(['list']);
    });

    it('goto does not skip when target is before source (backward jump)', function (): void {
        $fetch = skipEngineStep('fetch');
        $list = skipEngineStep('list');
        $create = skipEngineStep('create');
        $workflow = skipEngineWorkflow([$fetch, $list, $create]);
        $goto = new SuccessGotoAction('goto', 'fetch', null, []);
        $step = new Step('create', null, new StepTarget(), new StepFlow(onSuccess: [$goto]), new StepIo());
        $state = skipEngineState()->withStepResult('create', skipEngineStepResult());

        $transition = (new WorkflowEngine(skipEngineResolver(), new RetryPolicy()))->transition(
            skipEngineDocument($workflow), $workflow, $step, $state, true,
        );

        expect($transition->state->getSkippedSteps())->toBe([]);
    });

    it('goto does not skip when source and target are the same step', function (): void {
        $create = skipEngineStep('create');
        $workflow = skipEngineWorkflow([$create]);
        $goto = new SuccessGotoAction('goto', 'create', null, []);
        $step = new Step('create', null, new StepTarget(), new StepFlow(onSuccess: [$goto]), new StepIo());
        $state = skipEngineState()->withStepResult('create', skipEngineStepResult());

        $transition = (new WorkflowEngine(skipEngineResolver(), new RetryPolicy()))->transition(
            skipEngineDocument($workflow), $workflow, $step, $state, true,
        );

        expect($transition->state->getSkippedSteps())->toBe([]);
    });

    it('nextRunnableStep skips steps in the goto skip set', function (): void {
        $create = skipEngineStep('create');
        $list = skipEngineStep('list');
        $fetch = skipEngineStep('fetch');
        $workflow = skipEngineWorkflow([$create, $list, $fetch]);
        $goto = new SuccessGotoAction('goto', 'fetch', null, []);
        $step = new Step('create', null, new StepTarget(), new StepFlow(onSuccess: [$goto]), new StepIo());
        $state = skipEngineState()
            ->withStepResult('create', skipEngineStepResult())
            ->withStepResult('fetch', skipEngineStepResult())
            ->withSkippedSteps(['list']);

        $engine = new WorkflowEngine(skipEngineResolver(), new RetryPolicy());
        $transition = $engine->transition(
            skipEngineDocument($workflow), $workflow, $step, $state, true,
        );

        $next = $engine->nextRunnableStep($workflow, $transition->state, 'fetch');

        expect($next)->toBeNull();
    });

    it('nextRunnableStep returns non-skipped runnable step', function (): void {
        $create = skipEngineStep('create');
        $list = skipEngineStep('list');
        $fetch = skipEngineStep('fetch');
        $other = skipEngineStep('other');
        $workflow = skipEngineWorkflow([$create, $list, $fetch, $other]);
        $goto = new SuccessGotoAction('goto', 'fetch', null, []);
        $step = new Step('create', null, new StepTarget(), new StepFlow(onSuccess: [$goto]), new StepIo());
        $state = skipEngineState()
            ->withStepResult('create', skipEngineStepResult())
            ->withStepResult('fetch', skipEngineStepResult())
            ->withSkippedSteps(['list']);

        $engine = new WorkflowEngine(skipEngineResolver(), new RetryPolicy());
        $transition = $engine->transition(
            skipEngineDocument($workflow), $workflow, $step, $state, true,
        );

        $next = $engine->nextRunnableStep($workflow, $transition->state, 'fetch');

        expect($next)->toBe('other');
    });
});
