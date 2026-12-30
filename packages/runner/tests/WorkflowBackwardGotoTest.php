<?php

declare(strict_types=1);

namespace Alama\Arazzo\Tests\Runner;

use Alama\Arazzo\Contracts\Interfaces\OperationExecutorPluginInterface;
use Alama\Arazzo\Contracts\Spec\Action\FailureGotoAction;
use Alama\Arazzo\Contracts\Spec\Action\RetryAction;
use Alama\Arazzo\Contracts\Spec\Action\SuccessGotoAction;
use Alama\Arazzo\Contracts\Spec\ArazzoDocument;
use Alama\Arazzo\Contracts\Spec\Components;
use Alama\Arazzo\Contracts\Spec\Enum\ExecutionStatus;
use Alama\Arazzo\Contracts\Spec\Enum\StepStatus;
use Alama\Arazzo\Contracts\Spec\Expression as SpecExpression;
use Alama\Arazzo\Contracts\Spec\Info;
use Alama\Arazzo\Contracts\Spec\Parameter;
use Alama\Arazzo\Contracts\Spec\Step;
use Alama\Arazzo\Contracts\Spec\StepExecutionOutcome;
use Alama\Arazzo\Contracts\Spec\StepFlow;
use Alama\Arazzo\Contracts\Spec\StepIo;
use Alama\Arazzo\Contracts\Spec\StepTarget;
use Alama\Arazzo\Contracts\Spec\SuccessCriterion;
use Alama\Arazzo\Contracts\Spec\Workflow;
use Alama\Arazzo\Contracts\State\WorkflowContext;
use Alama\Arazzo\Expression\Expression;
use Alama\Arazzo\Runner\Async\StepOutcomeHandler;
use Alama\Arazzo\Runner\Async\SubWorkflowInvoker;
use Alama\Arazzo\Runner\AsyncRunner;
use Alama\Arazzo\Runner\Data\ExecuteStepJob;
use Alama\Arazzo\Runner\Exceptions\StepBudgetExceededException;
use Alama\Arazzo\Runner\Execution\Data\ObservabilityContext;
use Alama\Arazzo\Runner\Execution\Data\RunControlFlow;
use Alama\Arazzo\Runner\Policy\ExecutionPolicy;
use Alama\Arazzo\Runner\Queue\SyncQueueDriver;
use Alama\Arazzo\Runner\Runner;
use Alama\Arazzo\Runner\Store\InMemoryExecutionStore;
use Alama\Arazzo\Runner\Sync\WorkflowEngine;

/**
 * @param  callable(Step, WorkflowContext, int): StepExecutionOutcome  $handler
 */
function backwardGotoExecutor(callable $handler): OperationExecutorPluginInterface
{
    return new class($handler) implements OperationExecutorPluginInterface
    {
        /** @var list<string> */
        public array $executed = [];

        /** @var array<string, int> */
        public array $calls = [];

        /** @var array<string, list<mixed>> */
        public array $seenTokens = [];

        /**
         * @param  callable(Step, WorkflowContext, int): StepExecutionOutcome  $handler
         */
        public function __construct(private readonly mixed $handler) {}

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
            $attempt = ($this->calls[$step->stepId] ?? 0) + 1;
            $this->calls[$step->stepId] = $attempt;
            $this->seenTokens[$step->stepId][] = $context->getStepOutput('login', 'token');

            return ($this->handler)($step, $context, $attempt);
        }
    };
}

/**
 * @param  list<Step>  $steps
 * @param  array<string, SpecExpression>  $outputs
 */
function backwardGotoDocument(array $steps, array $outputs = []): ArazzoDocument
{
    $workflow = new Workflow('workflow_1', null, null, null, [], $steps, [], [], $outputs, []);

    return new ArazzoDocument(
        '1.0.1',
        new Info('Backward Goto Test', null, null, '1.0.0'),
        [],
        [$workflow],
        new Components([], [], [], []),
        [],
    );
}

function backwardGotoStep(string $id, StepFlow $flow = new StepFlow(), StepIo $io = new StepIo()): Step
{
    return new Step($id, null, new StepTarget(operationId: "op_{$id}"), $flow, $io);
}

function drainBackwardGotoQueue(AsyncRunner $runner, SyncQueueDriver $queue, int $guard = 50): int
{
    $processed = 0;
    while ($slot = array_shift($queue->dispatched)) {
        $processed++;
        expect($processed)->toBeLessThanOrEqual($guard, 'async queue loop exceeded safety guard');
        /** @var ExecuteStepJob $job */
        $job = $slot['job'];
        $runner->handleStep($job);
    }

    return $processed;
}

test('it_reexecutes_downstream_steps_on_backward_goto_in_sync', function (): void {
    $login = backwardGotoStep(
        'login',
        io: new StepIo(outputs: ['token' => new SpecExpression('$response.body#/token')]),
    );
    $fetch = backwardGotoStep(
        'fetch',
        flow: new StepFlow(onFailure: [new FailureGotoAction('refreshToken', 'login', null, [])]),
        io: new StepIo(
            successCriteria: [new SuccessCriterion(null, '$statusCode == 200', null)],
            outputs: ['usedToken' => new SpecExpression('$response.body#/usedToken')],
        ),
    );
    $document = backwardGotoDocument(
        [$login, $fetch],
        outputs: ['finalToken' => new SpecExpression('$steps.login.outputs.token')],
    );

    $executor = backwardGotoExecutor(static function (Step $step, WorkflowContext $context, int $call): StepExecutionOutcome {
        if ($step->stepId === 'login') {
            return StepExecutionOutcome::resolved(200, ['token' => "token-{$call}"], ['token' => "token-{$call}"]);
        }

        $token = $context->getStepOutput('login', 'token');
        if ($call === 1) {
            return StepExecutionOutcome::resolved(401, [], ['error' => 'expired', 'usedToken' => $token]);
        }

        return StepExecutionOutcome::resolved(200, ['usedToken' => $token], ['usedToken' => $token]);
    });

    $result = Runner::make()
        ->withExecutor($executor)
        ->run($document, 'workflow_1', [], ExecutionPolicy::default()->withPreflight(false)->withMaxSteps(20));

    expect($result->isSucceeded())->toBeTrue()
        ->and($executor->executed)->toBe(['login', 'fetch', 'login', 'fetch'])
        ->and($executor->seenTokens['fetch'])->toBe(['token-1', 'token-2'])
        ->and($result->outputs['finalToken'] ?? null)->toBe('token-2')
        ->and($result->stepsSpent)->toBe(4);
});

test('it_reexecutes_downstream_steps_on_backward_goto_in_async', function (): void {
    $login = backwardGotoStep(
        'login',
        io: new StepIo(outputs: ['token' => new SpecExpression('$response.body#/token')]),
    );
    $fetch = backwardGotoStep(
        'fetch',
        flow: new StepFlow(onFailure: [new FailureGotoAction('refreshToken', 'login', null, [])]),
        io: new StepIo(
            successCriteria: [new SuccessCriterion(null, '$statusCode == 200', null)],
            outputs: ['usedToken' => new SpecExpression('$response.body#/usedToken')],
        ),
    );
    $document = backwardGotoDocument([$login, $fetch]);

    $executor = backwardGotoExecutor(static function (Step $step, WorkflowContext $context, int $call): StepExecutionOutcome {
        if ($step->stepId === 'login') {
            return StepExecutionOutcome::resolved(200, ['token' => "token-{$call}"], ['token' => "token-{$call}"]);
        }

        $token = $context->getStepOutput('login', 'token');
        if ($call === 1) {
            return StepExecutionOutcome::resolved(401, [], ['error' => 'expired', 'usedToken' => $token]);
        }

        return StepExecutionOutcome::resolved(200, ['usedToken' => $token], ['usedToken' => $token]);
    });

    $queue = new SyncQueueDriver();
    $store = new InMemoryExecutionStore();
    $runner = AsyncRunner::make()
        ->withStore($store)
        ->withQueueDriver($queue)
        ->withExecutor($executor)
        ->withPolicy(ExecutionPolicy::default()->withPreflight(false)->withMaxSteps(20));

    $executionId = $runner->start($document, 'workflow_1', executionId: 'exec_bwd_async_s2');
    drainBackwardGotoQueue($runner, $queue);

    expect($store->statusOf($executionId))->toBe(ExecutionStatus::Succeeded)
        ->and($executor->executed)->toBe(['login', 'fetch', 'login', 'fetch'])
        ->and($executor->seenTokens['fetch'])->toBe(['token-1', 'token-2']);
});

it('preserves pre-target completed steps without re-running them in sync and async', function (): void {
    $setup = backwardGotoStep('setup');
    $login = backwardGotoStep('login');
    $fetch = backwardGotoStep(
        'fetch',
        flow: new StepFlow(onFailure: [new FailureGotoAction('refreshToken', 'login', null, [])]),
        io: new StepIo(successCriteria: [new SuccessCriterion(null, '$statusCode == 200', null)]),
    );
    $document = backwardGotoDocument([$setup, $login, $fetch]);

    $makeHandler = static fn (): callable => static function (Step $step, WorkflowContext $context, int $call): StepExecutionOutcome {
        if ($step->stepId === 'setup') {
            return StepExecutionOutcome::resolved(200, ['env' => 'prod'], ['env' => 'prod']);
        }
        if ($step->stepId === 'login') {
            return StepExecutionOutcome::resolved(200, ['token' => "tok-{$call}"], []);
        }

        return StepExecutionOutcome::resolved($call === 1 ? 401 : 200, [], []);
    };

    $syncExec = backwardGotoExecutor($makeHandler());
    $syncResult = Runner::make()
        ->withExecutor($syncExec)
        ->run($document, 'workflow_1', [], ExecutionPolicy::default()->withPreflight(false));

    expect($syncResult->isSucceeded())->toBeTrue()
        ->and($syncExec->executed)->toBe(['setup', 'login', 'fetch', 'login', 'fetch'])
        ->and($syncExec->calls['setup'])->toBe(1);

    $asyncExec = backwardGotoExecutor($makeHandler());
    $queue = new SyncQueueDriver();
    $store = new InMemoryExecutionStore();
    $asyncRunner = AsyncRunner::make()
        ->withStore($store)
        ->withQueueDriver($queue)
        ->withExecutor($asyncExec)
        ->withPolicy(ExecutionPolicy::default()->withPreflight(false));

    $executionId = $asyncRunner->start($document, 'workflow_1', executionId: 'exec_bwd_pretarget');
    drainBackwardGotoQueue($asyncRunner, $queue);

    expect($store->statusOf($executionId))->toBe(ExecutionStatus::Succeeded)
        ->and($asyncExec->executed)->toBe(['setup', 'login', 'fetch', 'login', 'fetch'])
        ->and($asyncExec->calls['setup'])->toBe(1);
});

it('reexecutes a self-goto target once then succeeds in sync and async', function (): void {
    $step1 = backwardGotoStep(
        'step1',
        flow: new StepFlow(onFailure: [new FailureGotoAction('retrySelf', 'step1', null, [])]),
        io: new StepIo(successCriteria: [new SuccessCriterion(null, '$statusCode == 200', null)]),
    );
    $document = backwardGotoDocument([$step1]);

    $makeHandler = static fn (): callable => static fn (Step $step, WorkflowContext $context, int $call): StepExecutionOutcome => StepExecutionOutcome::resolved($call === 1 ? 401 : 200, [], []);

    $syncExec = backwardGotoExecutor($makeHandler());
    $syncResult = Runner::make()
        ->withExecutor($syncExec)
        ->run($document, 'workflow_1', [], ExecutionPolicy::default()->withPreflight(false));

    expect($syncResult->isSucceeded())->toBeTrue()
        ->and($syncExec->executed)->toBe(['step1', 'step1']);

    $asyncExec = backwardGotoExecutor($makeHandler());
    $queue = new SyncQueueDriver();
    $store = new InMemoryExecutionStore();
    $asyncRunner = AsyncRunner::make()
        ->withStore($store)
        ->withQueueDriver($queue)
        ->withExecutor($asyncExec)
        ->withPolicy(ExecutionPolicy::default()->withPreflight(false));

    $executionId = $asyncRunner->start($document, 'workflow_1', executionId: 'exec_bwd_self');
    drainBackwardGotoQueue($asyncRunner, $queue);

    expect($store->statusOf($executionId))->toBe(ExecutionStatus::Succeeded)
        ->and($asyncExec->executed)->toBe(['step1', 'step1']);

    // Also test self-goto via onSuccess (prior status was Succeeded, must not be dropped in Async).
    $pollStep = backwardGotoStep(
        'poll',
        flow: new StepFlow(onSuccess: [
            new SuccessGotoAction('pollAgain', 'poll', null, [new SuccessCriterion(null, '$response.body#/ready == false', null)]),
        ]),
    );
    $pollDoc = backwardGotoDocument([$pollStep]);
    $pollHandler = static fn (): callable => static fn (Step $step, WorkflowContext $context, int $call): StepExecutionOutcome => StepExecutionOutcome::resolved(200, [], ['ready' => $call >= 2]);

    $syncPollExec = backwardGotoExecutor($pollHandler());
    $syncPollRes = Runner::make()->withExecutor($syncPollExec)->run($pollDoc, 'workflow_1', [], ExecutionPolicy::default()->withPreflight(false));
    expect($syncPollRes->isSucceeded())->toBeTrue()
        ->and($syncPollExec->executed)->toBe(['poll', 'poll']);

    $asyncPollExec = backwardGotoExecutor($pollHandler());
    $pollQueue = new SyncQueueDriver();
    $pollStore = new InMemoryExecutionStore();
    $pollRunner = AsyncRunner::make()
        ->withStore($pollStore)
        ->withQueueDriver($pollQueue)
        ->withExecutor($asyncPollExec)
        ->withPolicy(ExecutionPolicy::default()->withPreflight(false));

    $pollExecId = $pollRunner->start($pollDoc, 'workflow_1', executionId: 'exec_bwd_self_success');
    drainBackwardGotoQueue($pollRunner, $pollQueue);

    expect($pollStore->statusOf($pollExecId))->toBe(ExecutionStatus::Succeeded)
        ->and($asyncPollExec->executed)->toBe(['poll', 'poll']);
});

it('bounds infinite backward goto by maxSteps in sync and async without hanging', function (): void {
    $login = backwardGotoStep('login');
    $fetch = backwardGotoStep(
        'fetch',
        flow: new StepFlow(onFailure: [new FailureGotoAction('loopBack', 'login', null, [])]),
        io: new StepIo(successCriteria: [new SuccessCriterion(null, '$statusCode == 200', null)]),
    );
    $document = backwardGotoDocument([$login, $fetch]);

    $always401 = static fn (): callable => static fn (Step $step): StepExecutionOutcome => StepExecutionOutcome::resolved($step->stepId === 'fetch' ? 401 : 200, [], []);

    $syncExec = backwardGotoExecutor($always401());
    expect(fn () => Runner::make()
        ->withExecutor($syncExec)
        ->run($document, 'workflow_1', [], ExecutionPolicy::default()->withPreflight(false)->withMaxSteps(4)))
        ->toThrow(StepBudgetExceededException::class);

    $asyncExec = backwardGotoExecutor($always401());
    $queue = new SyncQueueDriver();
    $store = new InMemoryExecutionStore();
    $asyncRunner = AsyncRunner::make()
        ->withStore($store)
        ->withQueueDriver($queue)
        ->withExecutor($asyncExec)
        ->withPolicy(ExecutionPolicy::default()->withPreflight(false)->withMaxSteps(4));

    $executionId = $asyncRunner->start($document, 'workflow_1', executionId: 'exec_bwd_budget');
    expect(fn () => drainBackwardGotoQueue($asyncRunner, $queue, guard: 10))
        ->toThrow(StepBudgetExceededException::class);
    expect($store->statusOf($executionId))->toBe(ExecutionStatus::Failed);
});

it('clears downstream skippedSteps on backward goto while preserving pre-target skippedSteps', function (): void {
    $pre0 = backwardGotoStep('pre0', flow: new StepFlow(onSuccess: [new SuccessGotoAction('skipPre1', 'login', null, [])]));
    $pre1 = backwardGotoStep('pre1');
    $login = backwardGotoStep(
        'login',
        flow: new StepFlow(onSuccess: [
            new SuccessGotoAction('skipMidOnce', 'fetch', null, [new SuccessCriterion(null, '$statusCode == 201', null)]),
        ]),
    );
    $mid = backwardGotoStep('mid');
    $fetch = backwardGotoStep(
        'fetch',
        flow: new StepFlow(onFailure: [new FailureGotoAction('backToLogin', 'login', null, [])]),
        io: new StepIo(successCriteria: [new SuccessCriterion(null, '$statusCode == 200', null)]),
    );
    $document = backwardGotoDocument([$pre0, $pre1, $login, $mid, $fetch]);

    $makeHandler = static fn (): callable => static function (Step $step, WorkflowContext $context, int $call): StepExecutionOutcome {
        if ($step->stepId === 'login') {
            // Pass 1 returns 201 -> triggers forward goto to fetch (skipping mid).
            // Pass 2 returns 200 -> no goto, so mid must run before fetch!
            return StepExecutionOutcome::resolved($call === 1 ? 201 : 200, [], []);
        }
        if ($step->stepId === 'fetch') {
            return StepExecutionOutcome::resolved($call === 1 ? 401 : 200, [], []);
        }

        return StepExecutionOutcome::resolved(200, [], []);
    };

    $syncExec = backwardGotoExecutor($makeHandler());
    $syncResult = Runner::make()
        ->withExecutor($syncExec)
        ->run($document, 'workflow_1', [], ExecutionPolicy::default()->withPreflight(false));

    expect($syncResult->isSucceeded())->toBeTrue()
        ->and($syncExec->executed)->toBe(['pre0', 'login', 'fetch', 'login', 'mid', 'fetch'])
        ->and($syncExec->executed)->not->toContain('pre1');

    $asyncExec = backwardGotoExecutor($makeHandler());
    $queue = new SyncQueueDriver();
    $store = new InMemoryExecutionStore();
    $asyncRunner = AsyncRunner::make()
        ->withStore($store)
        ->withQueueDriver($queue)
        ->withExecutor($asyncExec)
        ->withPolicy(ExecutionPolicy::default()->withPreflight(false));

    $executionId = $asyncRunner->start($document, 'workflow_1', executionId: 'exec_bwd_skips');
    drainBackwardGotoQueue($asyncRunner, $queue);

    expect($store->statusOf($executionId))->toBe(ExecutionStatus::Succeeded)
        ->and($asyncExec->executed)->toBe(['pre0', 'login', 'fetch', 'login', 'mid', 'fetch'])
        ->and($asyncExec->executed)->not->toContain('pre1');
});

it('evaluates goto parameters before clearing downstream state and resets per-step retry attempts', function (): void {
    $login = backwardGotoStep('login');
    $fetch = backwardGotoStep(
        'fetch',
        flow: new StepFlow(onFailure: [
            new RetryAction('retryOnce', retryAfter: 0.0, retryLimit: 1, stepId: null, workflowId: null, criteria: []),
            new FailureGotoAction('refreshWithParam', 'login', null, [], [
                new Parameter('lastFailureStatus', null, new SpecExpression('$statusCode')),
            ]),
        ]),
        io: new StepIo(successCriteria: [new SuccessCriterion(null, '$statusCode == 200', null)]),
    );
    $document = backwardGotoDocument([$login, $fetch]);

    $seenInputStatuses = [];
    $executor = backwardGotoExecutor(static function (Step $step, WorkflowContext $context, int $call) use (&$seenInputStatuses): StepExecutionOutcome {
        if ($step->stepId === 'login') {
            $seenInputStatuses[] = $context->getInput('lastFailureStatus');

            return StepExecutionOutcome::resolved(200, ['token' => "tok-{$call}"], []);
        }

        // Calls 1 & 2 fail (exhaust retryLimit: 1 -> trigger backward goto to login).
        // Call 3 fails (fresh retry budget allows 1 retry!), call 4 succeeds!
        return StepExecutionOutcome::resolved($call <= 3 ? 401 : 200, [], []);
    });

    $result = Runner::make()
        ->withExecutor($executor)
        ->run($document, 'workflow_1', [], ExecutionPolicy::default()->withPreflight(false)->withMaxSteps(20));

    expect($result->isSucceeded())->toBeTrue()
        ->and($executor->executed)->toBe(['login', 'fetch', 'fetch', 'login', 'fetch', 'fetch'])
        ->and($seenInputStatuses)->toBe([null, 401]);
});

it('reexecutes downstream steps after backward goto through StepOutcomeHandler', function (): void {
    $login = backwardGotoStep('login');
    $fetch = backwardGotoStep(
        'fetch',
        flow: new StepFlow(onFailure: [new FailureGotoAction('refresh', 'login', null, [])]),
    );
    $document = backwardGotoDocument([$login, $fetch]);
    $workflow = $document->findWorkflow('workflow_1');
    assert($workflow instanceof Workflow);

    $queue = new SyncQueueDriver();
    $store = new InMemoryExecutionStore();
    $expr = Expression::make();
    $handler = new StepOutcomeHandler(
        $store,
        new RunControlFlow(new WorkflowEngine($expr), $queue, new ObservabilityContext()),
        \Mockery::mock(SubWorkflowInvoker::class),
        $expr,
    );

    $context = (new WorkflowContext('def_1', [], [], [], 'workflow_1', 'exec_outcome_bwd'))
        ->withStepResult('login', ['statusCode' => 200, 'outputs' => ['token' => 'old'], 'status' => StepStatus::Succeeded->value])
        ->withStepResult('fetch', ['statusCode' => 401]);

    // Step fetch fails -> backward goto login
    $handler->handle($document, $workflow, $fetch, $context, 'exec_outcome_bwd', false);

    expect($queue->dispatched)->toHaveCount(1);
    $loginJob = $queue->dispatched[0]['job'];
    expect($loginJob->step->stepId)->toBe('login')
        ->and($loginJob->context->getStepStatus('login'))->toBe(StepStatus::Pending)
        ->and($loginJob->context->getStepOutput('login', 'token'))->toBeNull()
        ->and($loginJob->context->hasStep('fetch'))->toBeFalse();

    // Now login finishes with fresh token -> StepOutcomeHandler MUST dispatch fetch (not end early!)
    $queue->dispatched = [];
    $afterLogin = $loginJob->context->withStepResult('login', ['statusCode' => 200, 'outputs' => ['token' => 'fresh']]);
    $handler->handle($document, $workflow, $login, $afterLogin, 'exec_outcome_bwd', true);

    expect($queue->dispatched)->toHaveCount(1)
        ->and($queue->dispatched[0]['job']->step->stepId)->toBe('fetch')
        ->and($store->statusOf('exec_outcome_bwd'))->not->toBe(ExecutionStatus::Succeeded);
});
