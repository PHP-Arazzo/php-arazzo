<?php

declare(strict_types=1);

namespace Tests\Execution;

use Alama\Arazzo\Contracts\Data\EvaluationContext;
use Alama\Arazzo\Contracts\Interfaces\ExpressionInterface;
use Alama\Arazzo\Contracts\Interfaces\OperationExecutorPluginInterface;
use Alama\Arazzo\Contracts\Spec\Action\SuccessGotoAction;
use Alama\Arazzo\Contracts\Spec\ArazzoDocument;
use Alama\Arazzo\Contracts\Spec\Components;
use Alama\Arazzo\Contracts\Spec\Enum\ExecutionStatus;
use Alama\Arazzo\Contracts\Spec\Expression;
use Alama\Arazzo\Contracts\Spec\Info;
use Alama\Arazzo\Contracts\Spec\Step;
use Alama\Arazzo\Contracts\Spec\StepExecutionOutcome;
use Alama\Arazzo\Contracts\Spec\StepFlow;
use Alama\Arazzo\Contracts\Spec\StepIo;
use Alama\Arazzo\Contracts\Spec\StepTarget;
use Alama\Arazzo\Contracts\Spec\Workflow;
use Alama\Arazzo\Contracts\State\WorkflowContext;
use Alama\Arazzo\Runner\AsyncRunner;
use Alama\Arazzo\Runner\Data\ExecuteStepJob;
use Alama\Arazzo\Runner\Execution\Enum\TransitionType;
use Alama\Arazzo\Runner\Queue\SyncQueueDriver;
use Alama\Arazzo\Runner\Runner;
use Alama\Arazzo\Runner\Store\InMemoryExecutionStore;
use Alama\Arazzo\Runner\Sync\WorkflowEngine;
use Alama\Arazzo\Runtime\Policy\RetryPolicy;
use Alama\Arazzo\Runtime\State\Data\ExecutionContext;
use Alama\Arazzo\Tests\Expression\Support\TestExpression;

function skipEngineResolver(): ExpressionInterface
{
    return new class() extends TestExpression
    {
        public function evaluate(Expression $expression, EvaluationContext $context): mixed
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

    it('accumulates and deduplicates skippedSteps across multiple chained forward gotos', function (): void {
        $s1 = new Step('s1', null, new StepTarget(), new StepFlow(onSuccess: [new SuccessGotoAction('goto_s3', 's3', null, [])]), new StepIo());
        $s2 = skipEngineStep('s2');
        $s3 = new Step('s3', null, new StepTarget(), new StepFlow(onSuccess: [new SuccessGotoAction('goto_s5', 's5', null, [])]), new StepIo());
        $s4 = skipEngineStep('s4');
        $s5 = skipEngineStep('s5');
        $workflow = skipEngineWorkflow([$s1, $s2, $s3, $s4, $s5]);
        $document = skipEngineDocument($workflow);
        $engine = new WorkflowEngine(skipEngineResolver(), new RetryPolicy());

        $state1 = skipEngineState()->withStepResult('s1', skipEngineStepResult());
        $first = $engine->transition($document, $workflow, $s1, $state1, true);

        expect($first->type)->toBe(TransitionType::Goto)
            ->and($first->stepId)->toBe('s3')
            ->and($first->state->getSkippedSteps())->toBe(['s2']);

        $state2 = $first->state->withStepResult('s3', skipEngineStepResult());
        $second = $engine->transition($document, $workflow, $s3, $state2, true);

        expect($second->type)->toBe(TransitionType::Goto)
            ->and($second->stepId)->toBe('s5')
            ->and($second->state->getSkippedSteps())->toBe(['s2', 's4']);

        $state3 = $second->state->withStepResult('s5', skipEngineStepResult());
        $final = $engine->transition($document, $workflow, $s5, $state3, true);

        expect($final->type)->toBe(TransitionType::End)
            ->and($final->state->getSkippedSteps())->toBe(['s2', 's4'])
            ->and($engine->nextRunnableStep($workflow, $final->state, 's5'))->toBeNull();

        // Deduplicates when existing skippedSteps overlaps with newly skipped steps.
        $overlapState = skipEngineState()
            ->withSkippedSteps(['s2'])
            ->withStepResult('s1', skipEngineStepResult());
        $overlap = $engine->transition($document, $workflow, $s1, $overlapState, true);

        expect($overlap->state->getSkippedSteps())->toBe(['s2']);
    });

    it('executes chained forward gotos s1 -> goto s3 -> goto s5 without running s2 or s4 in Sync and Async modes', function (): void {
        $s1 = new Step('s1', null, new StepTarget(), new StepFlow(onSuccess: [new SuccessGotoAction('goto_s3', 's3', null, [])]), new StepIo());
        $s2 = skipEngineStep('s2');
        $s3 = new Step('s3', null, new StepTarget(), new StepFlow(onSuccess: [new SuccessGotoAction('goto_s5', 's5', null, [])]), new StepIo());
        $s4 = skipEngineStep('s4');
        $s5 = skipEngineStep('s5');
        $workflow = skipEngineWorkflow([$s1, $s2, $s3, $s4, $s5]);
        $document = skipEngineDocument($workflow);

        $makeRecorder = static function (): object {
            return new class() implements OperationExecutorPluginInterface
            {
                /** @var list<string> */
                public array $executed = [];

                public function name(): string
                {
                    return 'stub-recorder';
                }

                public function protocol(): string
                {
                    return 'http';
                }

                public function isFallback(): bool
                {
                    return true;
                }

                public function supports(Step $step, ArazzoDocument $document): bool
                {
                    return true;
                }

                public function preflight(Step $step, ArazzoDocument $document): void {}

                public function execute(Step $step, WorkflowContext $context, ArazzoDocument $document, string $executionId): StepExecutionOutcome
                {
                    $this->executed[] = $step->stepId;

                    return StepExecutionOutcome::resolved(200, ['step' => $step->stepId], ['ok' => true]);
                }
            };
        };

        // Sync mode
        $syncRecorder = $makeRecorder();
        $syncResult = Runner::make()
            ->withExecutor($syncRecorder)
            ->run($document, 'workflow_1');

        expect($syncResult->status)->toBe(ExecutionStatus::Succeeded)
            ->and($syncRecorder->executed)->toBe(['s1', 's3', 's5'])
            ->and($syncRecorder->executed)->not->toContain('s2')
            ->and($syncRecorder->executed)->not->toContain('s4');

        // Async mode
        $asyncRecorder = $makeRecorder();
        $queue = new SyncQueueDriver();
        $store = new InMemoryExecutionStore();
        $asyncRunner = AsyncRunner::make()
            ->withStore($store)
            ->withQueueDriver($queue)
            ->withExecutor($asyncRecorder);

        $executionId = $asyncRunner->start($document, 'workflow_1', executionId: 'exec_chained_goto');
        while ($slot = array_shift($queue->dispatched)) {
            /** @var ExecuteStepJob $job */
            $job = $slot['job'];
            $asyncRunner->handleStep($job);
        }

        $persisted = $store->loadState($executionId);

        expect($store->statusOf($executionId))->toBe(ExecutionStatus::Succeeded)
            ->and($asyncRecorder->executed)->toBe(['s1', 's3', 's5'])
            ->and($asyncRecorder->executed)->not->toContain('s2')
            ->and($asyncRecorder->executed)->not->toContain('s4')
            ->and($persisted)->not->toBeNull()
            ->and($persisted['skippedSteps'] ?? null)->toBe(['s2', 's4']);
    });
});
