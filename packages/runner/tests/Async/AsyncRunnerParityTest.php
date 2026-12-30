<?php

declare(strict_types=1);

namespace Alama\Arazzo\Tests\Runner\Async;

use Alama\Arazzo\Contracts\Interfaces\OperationExecutorPluginInterface;
use Alama\Arazzo\Contracts\Spec\Action\RetryAction;
use Alama\Arazzo\Contracts\Spec\Action\SuccessEndAction;
use Alama\Arazzo\Contracts\Spec\ArazzoDocument;
use Alama\Arazzo\Contracts\Spec\Components;
use Alama\Arazzo\Contracts\Spec\Enum\ExecutionStatus;
use Alama\Arazzo\Contracts\Spec\Enum\StepStatus;
use Alama\Arazzo\Contracts\Spec\Expression as SpecExpression;
use Alama\Arazzo\Contracts\Spec\Info;
use Alama\Arazzo\Contracts\Spec\Step;
use Alama\Arazzo\Contracts\Spec\StepExecutionOutcome;
use Alama\Arazzo\Contracts\Spec\StepFactory;
use Alama\Arazzo\Contracts\Spec\StepFlow;
use Alama\Arazzo\Contracts\Spec\StepIo;
use Alama\Arazzo\Contracts\Spec\SuccessCriterion;
use Alama\Arazzo\Contracts\Spec\Workflow;
use Alama\Arazzo\Contracts\State\WorkflowContext;
use Alama\Arazzo\Expression\Expression;
use Alama\Arazzo\Runner\Async\AsyncRunStore;
use Alama\Arazzo\Runner\Async\StepOutcomeHandler;
use Alama\Arazzo\Runner\Async\SubWorkflowInvoker;
use Alama\Arazzo\Runner\Async\WorkerStateSynchronizer;
use Alama\Arazzo\Runner\AsyncRunner;
use Alama\Arazzo\Runner\Data\ExecuteStepJob;
use Alama\Arazzo\Runner\Events\RunCompletedEvent;
use Alama\Arazzo\Runner\Events\RunFailedEvent;
use Alama\Arazzo\Runner\Events\RunStartedEvent;
use Alama\Arazzo\Runner\Events\StepRetriedEvent;
use Alama\Arazzo\Runner\Exceptions\ExecutionTimeoutException;
use Alama\Arazzo\Runner\Exceptions\StepBudgetExceededException;
use Alama\Arazzo\Runner\Exceptions\UnknownWorkflowException;
use Alama\Arazzo\Runner\Execution\Data\ObservabilityContext;
use Alama\Arazzo\Runner\Execution\Data\RunControlFlow;
use Alama\Arazzo\Runner\Policy\ExecutionPolicy;
use Alama\Arazzo\Runner\Queue\SyncQueueDriver;
use Alama\Arazzo\Runner\Runner;
use Alama\Arazzo\Runner\Store\InMemoryExecutionStore;
use Alama\Arazzo\Runner\Sync\WorkflowEngine;
use Alama\Arazzo\Tests\Support\RecordingEventDispatcher;
use DateTimeImmutable;
use Psr\Clock\ClockInterface;

function parityClock(): ClockInterface
{
    return new class() implements ClockInterface
    {
        private DateTimeImmutable $now;

        public function __construct()
        {
            $this->now = new DateTimeImmutable('2026-12-29 12:00:00.000000');
        }

        public function now(): DateTimeImmutable
        {
            return $this->now;
        }

        public function advanceSeconds(int $seconds): void
        {
            $this->now = $this->now->modify("+{$seconds} seconds");
        }
    };
}

/**
 * @param  callable(Step, WorkflowContext, int): StepExecutionOutcome  $handler
 */
function parityExecutor(callable $handler): OperationExecutorPluginInterface
{
    return new class($handler) implements OperationExecutorPluginInterface
    {
        /** @var array<string, int> */
        public array $callsByStep = [];

        /** @var list<string> */
        public array $order = [];

        /**
         * @param  callable(Step, WorkflowContext, int): StepExecutionOutcome  $handler
         */
        public function __construct(
            private readonly mixed $handler,
        ) {}

        public function protocol(): string
        {
            return 'parity-stub';
        }

        public function isFallback(): bool
        {
            return false;
        }

        public function supports(Step $step, ArazzoDocument $document): bool
        {
            return true;
        }

        public function preflight(Step $step, ArazzoDocument $document): void {}

        public function execute(Step $step, WorkflowContext $context, ArazzoDocument $document, string $executionId): StepExecutionOutcome
        {
            $count = ($this->callsByStep[$step->stepId] ?? 0) + 1;
            $this->callsByStep[$step->stepId] = $count;
            $this->order[] = $step->stepId;

            return ($this->handler)($step, $context, $count);
        }
    };
}

/**
 * @param  list<Workflow>  $workflows
 */
function parityDocument(array $workflows): ArazzoDocument
{
    return new ArazzoDocument(
        arazzo: '1.0.1',
        info: new Info(title: 'Async Parity', summary: null, description: null, version: '1.0.0'),
        sourceDescriptions: [],
        workflows: $workflows,
        components: new Components(inputs: [], parameters: [], successActions: [], failureActions: []),
        specificationExtensions: [],
    );
}

function drainQueue(AsyncRunner $runner, SyncQueueDriver $queue): void
{
    while ($slot = array_shift($queue->dispatched)) {
        /** @var ExecuteStepJob $job */
        $job = $slot['job'];
        $runner->handleStep($job);
    }
}

test('it_enforces_hydration_depends_on_run_started_and_execution_timeout', function (): void {
    // Part 1: prerequisite dependsOn workflow + RunStartedEvent + retried step without double-counting
    $prereqStep = StepFactory::http(
        stepId: 'login',
        description: null,
        flow: new StepFlow(),
        io: new StepIo(
            outputs: ['token' => new SpecExpression('$response.body#/token')],
        ),
        operationId: 'opLogin',
    );
    $prereqWf = new Workflow(
        workflowId: 'auth',
        summary: null,
        description: null,
        inputs: null,
        dependsOn: [],
        steps: [$prereqStep],
        successActions: [],
        failureActions: [],
        outputs: ['authToken' => new SpecExpression('$steps.login.outputs.token')],
        parameters: [],
    );

    $retryStep = StepFactory::http(
        stepId: 'fetch',
        description: null,
        flow: new StepFlow(onFailure: [
            new RetryAction(name: 'retryOnce', retryAfter: 0.0, retryLimit: 2, stepId: null, workflowId: null, criteria: []),
        ]),
        io: new StepIo(
            successCriteria: [new SuccessCriterion(null, '$statusCode == 200', null)],
            outputs: ['data' => new SpecExpression('$response.body#/data')],
        ),
        operationId: 'opFetch',
    );
    $mainWf = new Workflow(
        workflowId: 'main',
        summary: null,
        description: null,
        inputs: null,
        dependsOn: ['auth'],
        steps: [$retryStep],
        successActions: [],
        failureActions: [],
        outputs: [
            'token' => new SpecExpression('$workflows.auth.outputs.authToken'),
            'result' => new SpecExpression('$steps.fetch.outputs.data'),
        ],
        parameters: [],
    );
    $doc = parityDocument([$mainWf, $prereqWf]);

    $clock = parityClock();
    $seenPrereqToken = null;
    $executor = parityExecutor(static function (Step $step, WorkflowContext $context, int $call) use (&$seenPrereqToken): StepExecutionOutcome {
        if ($step->stepId === 'login') {
            return StepExecutionOutcome::resolved(200, [], ['token' => 'secret-tok']);
        }

        $seenPrereqToken = $context->getWorkflows()['auth']['outputs']['authToken'] ?? null;

        // Fail twice, succeed on 3rd attempt (retryLimit: 2 allows 2 retries = 3 total attempts).
        if ($call <= 2) {
            return StepExecutionOutcome::resolved(503, [], ['error' => 'flaky']);
        }

        return StepExecutionOutcome::resolved(200, [], ['data' => 'ok-payload']);
    });

    $events = new RecordingEventDispatcher();
    $queue = new SyncQueueDriver();
    $store = new InMemoryExecutionStore($clock);

    $asyncRunner = AsyncRunner::make()
        ->withStore($store)
        ->withQueueDriver($queue)
        ->withClock($clock)
        ->withEventDispatcher($events)
        ->withExecutor($executor)
        ->withPolicy(ExecutionPolicy::default()->withPreflight(false)->withExecutionTimeout(30.0));

    $execId = $asyncRunner->start($doc, 'main', ['env' => 'test'], executionId: 'exec_parity_1');
    drainQueue($asyncRunner, $queue);

    // Compare against sync Runner for exact parity.
    $syncExecutor = parityExecutor(static function (Step $step, WorkflowContext $context, int $call): StepExecutionOutcome {
        if ($step->stepId === 'login') {
            return StepExecutionOutcome::resolved(200, [], ['token' => 'secret-tok']);
        }

        return $call <= 2
            ? StepExecutionOutcome::resolved(503, [], ['error' => 'flaky'])
            : StepExecutionOutcome::resolved(200, [], ['data' => 'ok-payload']);
    });
    $syncResult = Runner::make()
        ->withExecutor($syncExecutor)
        ->withPolicy(ExecutionPolicy::default()->withPreflight(false))
        ->run($doc, 'main', ['env' => 'test']);

    $startedEvents = array_values(array_filter(
        $events->events,
        static fn (object $e): bool => $e instanceof RunStartedEvent,
    ));
    $completedEvents = array_values(array_filter(
        $events->events,
        static fn (object $e): bool => $e instanceof RunCompletedEvent,
    ));

    expect($execId)->toBe('exec_parity_1')
        ->and($store->statusOf('exec_parity_1'))->toBe(ExecutionStatus::Succeeded)
        ->and($executor->order)->toBe(['login', 'fetch', 'fetch', 'fetch'])
        ->and($executor->callsByStep['fetch'])->toBe($syncExecutor->callsByStep['fetch'])
        ->and($seenPrereqToken)->toBe('secret-tok')
        ->and(array_map(static fn (RunStartedEvent $e): string => $e->workflowId, $startedEvents))->toBe(['auth', 'main'])
        ->and(array_map(static fn (RunCompletedEvent $e): string => $e->workflowId, $completedEvents))->toBe(['auth', 'main'])
        ->and($completedEvents[1]->outputs)->toBe($syncResult->outputs)
        ->and($completedEvents[1]->outputs)->toBe(['token' => 'secret-tok', 'result' => 'ok-payload']);

    // Part 2: elapsed runs fail with ExecutionTimeoutException
    $timeoutClock = parityClock();
    $timeoutEvents = new RecordingEventDispatcher();
    $timeoutQueue = new SyncQueueDriver();
    $timeoutStore = new InMemoryExecutionStore($timeoutClock);

    $slowExecutor = parityExecutor(static function (Step $step, WorkflowContext $context, int $call) use ($timeoutClock): StepExecutionOutcome {
        if ($step->stepId === 'login') {
            $timeoutClock->advanceSeconds(5);

            return StepExecutionOutcome::resolved(200, [], ['token' => 'tok']);
        }

        $timeoutClock->advanceSeconds(15);

        return StepExecutionOutcome::resolved(200, [], ['data' => 'slow']);
    });

    $timeoutRunner = AsyncRunner::make()
        ->withStore($timeoutStore)
        ->withQueueDriver($timeoutQueue)
        ->withClock($timeoutClock)
        ->withEventDispatcher($timeoutEvents)
        ->withExecutor($slowExecutor)
        ->withPolicy(ExecutionPolicy::default()->withPreflight(false)->withExecutionTimeout(10.0));

    $timeoutRunner->start($doc, 'main', [], executionId: 'exec_timeout_1');

    expect(fn () => drainQueue($timeoutRunner, $timeoutQueue))
        ->toThrow(ExecutionTimeoutException::class);

    $mainCompleted = array_values(array_filter(
        $timeoutEvents->events,
        static fn (object $e): bool => $e instanceof RunCompletedEvent && $e->workflowId === 'main',
    ));
    $failedEvents = array_values(array_filter(
        $timeoutEvents->events,
        static fn (object $e): bool => $e instanceof RunFailedEvent,
    ));

    expect($timeoutStore->statusOf('exec_timeout_1'))->toBe(ExecutionStatus::Failed)
        ->and($mainCompleted)->toBeEmpty()
        ->and($failedEvents)->not->toBeEmpty();
});

it('hydrates persisted WorkflowContext state in WorkerStateSynchronizer without relying on executionId key', function (): void {
    $store = new InMemoryExecutionStore();
    $step1 = StepFactory::http('s1', null, new StepFlow(), new StepIo(), 'op1');
    $step2 = StepFactory::http('s2', null, new StepFlow(), new StepIo(), 'op2');
    $workflow = new Workflow('wf_hydrate', null, null, null, [], [$step1, $step2], [], [], [], []);

    // Persisted payload in standard WorkflowContext::toArray() shape (NO executionId key).
    $store->saveState('exec_hyd_1', [
        'definitionId' => 'def_1',
        'workflowId' => 'wf_hydrate',
        'steps' => [
            's1' => ['status' => StepStatus::Failed->value, 'attempts' => 2, 'statusCode' => 503],
        ],
        'inputs' => ['user' => 'alice'],
        'components' => ['c' => 1],
        'stepsSpent' => 4,
        'workflowCallStack' => ['parent_wf', 'wf_hydrate'],
        'workflows' => [
            'prereq' => ['inputs' => [], 'outputs' => ['token' => 'persisted-tok']],
        ],
        'skippedSteps' => ['s_skipped'],
        'startedAt' => 1000.0,
    ]);

    $clock = parityClock();
    $sync = new WorkerStateSynchronizer($store, Expression::make(), null, $clock);

    // Incoming context only has the newly executed step s2, missing persisted workflows/skippedSteps/prior retries.
    $contextWithResult = (new WorkflowContext('def_1', ['user' => 'alice'], [], [], 'wf_hydrate', 'exec_hyd_1'))
        ->withStepResult('s2', ['statusCode' => 200, 'attempts' => 1, 'outputs' => ['ok' => true]]);

    $state = $sync->hydrateState(
        $contextWithResult,
        $workflow,
        $step2,
        ExecutionPolicy::default()->withExecutionTimeout(null)->withMaxSteps(25)->withMaxWorkflowDepth(8),
    );

    expect($state->executionId)->toBe('exec_hyd_1')
        ->and($state->workflows['prereq']['outputs']['token'] ?? null)->toBe('persisted-tok')
        ->and($state->getSkippedSteps())->toBe(['s_skipped'])
        ->and($state->attemptFor('s1'))->toBe(2)
        ->and($state->attemptFor('s2'))->toBe(0)
        ->and($state->stepsSpent)->toBe(4)
        ->and($state->workflowCallStack)->toBe(['parent_wf', 'wf_hydrate'])
        ->and($state->maxSteps)->toBe(25)
        ->and($state->maxWorkflowDepth)->toBe(8)
        ->and($state->hasStepResult('s1'))->toBeTrue()
        ->and($state->hasStepResult('s2'))->toBeTrue();
});

it('does not double-count retries in StepOutcomeHandler and emits workflow outputs on RunCompletedEvent', function (): void {
    $clock = parityClock();
    $events = new RecordingEventDispatcher();
    $queue = new SyncQueueDriver();
    $store = new InMemoryExecutionStore($clock);
    $expr = Expression::make();
    $engine = new WorkflowEngine($expr);

    $retryAction = new RetryAction('retry-1', retryAfter: 0, retryLimit: 1, stepId: null, workflowId: null, criteria: []);
    $step1 = StepFactory::http(
        'wait-step',
        null,
        new StepFlow(onFailure: [$retryAction], onSuccess: [new SuccessEndAction('done', [])]),
        new StepIo(outputs: ['stepVal' => 'from-step']),
        'opWait',
    );
    $workflow = new Workflow(
        workflowId: 'wf_outcome',
        summary: null,
        description: null,
        inputs: null,
        dependsOn: [],
        steps: [$step1],
        successActions: [],
        failureActions: [],
        outputs: [
            'workflowSummary' => new SpecExpression('$steps.wait-step.outputs.stepVal'),
            'fromInput' => new SpecExpression('$inputs.who'),
        ],
        parameters: [],
    );
    $doc = parityDocument([$workflow]);

    $handler = new StepOutcomeHandler(
        $store,
        new RunControlFlow($engine, $queue, new ObservabilityContext(events: $events, clock: $clock)),
        \Mockery::mock(SubWorkflowInvoker::class),
        $expr,
    );

    // Suspended step already had attempts=1 from StepExecutionWorker::executeUnderLock before suspending.
    // With retryLimit=1, the first failure MUST trigger 1 retry (not 0!) with StepRetriedEvent::$attempt === 1.
    $suspendedCtx = (new WorkflowContext('def_1', ['who' => 'world'], [], [], 'wf_outcome', 'exec_retry_out'))
        ->withStepAttemptIncremented('wait-step')
        ->withStepStatus('wait-step', StepStatus::Suspended);

    $handler->handle($doc, $workflow, $step1, $suspendedCtx, 'exec_retry_out', false);

    $retriedEvents = array_values(array_filter(
        $events->events,
        static fn (object $e): bool => $e instanceof StepRetriedEvent,
    ));

    expect($queue->dispatched)->toHaveCount(1)
        ->and($queue->dispatched[0]['job']->context->getStepAttempts('wait-step'))->toBe(1)
        ->and($retriedEvents)->toHaveCount(1)
        ->and($retriedEvents[0]->attempt)->toBe(1);

    // Second failure after StepExecutionWorker increments attempts to 2 and suspends again MUST exhaust retryLimit=1.
    $secondSuspended = $queue->dispatched[0]['job']->context
        ->withStepAttemptIncremented('wait-step')
        ->withStepStatus('wait-step', StepStatus::Suspended);
    $queue->dispatched = [];

    $handler->handle($doc, $workflow, $step1, $secondSuspended, 'exec_retry_out', false);
    expect($queue->dispatched)->toBeEmpty()
        ->and($store->statusOf('exec_retry_out'))->toBe(ExecutionStatus::Failed);

    // On success, RunCompletedEvent MUST carry evaluated workflow outputs, not raw last-step outputs.
    $okEvents = new RecordingEventDispatcher();
    $okStore = new InMemoryExecutionStore($clock);
    $okHandler = new StepOutcomeHandler(
        $okStore,
        new RunControlFlow($engine, new SyncQueueDriver(), new ObservabilityContext(events: $okEvents, clock: $clock)),
        \Mockery::mock(SubWorkflowInvoker::class),
        $expr,
    );

    $okCtx = (new WorkflowContext('def_1', ['who' => 'world'], [], [], 'wf_outcome', 'exec_ok_out'));
    $okHandler->handle($doc, $workflow, $step1, $okCtx, 'exec_ok_out', true);

    $completed = array_values(array_filter(
        $okEvents->events,
        static fn (object $e): bool => $e instanceof RunCompletedEvent,
    ));

    expect($completed)->toHaveCount(1)
        ->and($completed[0]->outputs)->toBe([
            'workflowSummary' => 'from-step',
            'fromInput' => 'world',
        ]);
});

it('completes 0-step workflows cleanly with RunStartedEvent, RunCompletedEvent, and evaluated outputs', function (): void {
    $clock = parityClock();
    $events = new RecordingEventDispatcher();
    $queue = new SyncQueueDriver();
    $store = new InMemoryExecutionStore($clock);

    $prereq = new Workflow(
        workflowId: 'dep_wf',
        summary: null,
        description: null,
        inputs: null,
        dependsOn: [],
        steps: [
            StepFactory::http('d1', null, new StepFlow(), new StepIo(outputs: ['v' => new SpecExpression('$response.body#/v')]), 'opD1'),
        ],
        successActions: [],
        failureActions: [],
        outputs: ['val' => new SpecExpression('$steps.d1.outputs.v')],
        parameters: [],
    );
    $emptyWf = new Workflow(
        workflowId: 'empty_wf',
        summary: null,
        description: null,
        inputs: null,
        dependsOn: ['dep_wf'],
        steps: [],
        successActions: [],
        failureActions: [],
        outputs: [
            'echo' => new SpecExpression('$inputs.greeting'),
            'fromDep' => new SpecExpression('$workflows.dep_wf.outputs.val'),
        ],
        parameters: [],
    );
    $doc = parityDocument([$emptyWf, $prereq]);

    $runner = AsyncRunner::make()
        ->withStore($store)
        ->withQueueDriver($queue)
        ->withClock($clock)
        ->withEventDispatcher($events)
        ->withExecutor(parityExecutor(static fn (): StepExecutionOutcome => StepExecutionOutcome::resolved(200, [], ['v' => 42])))
        ->withPolicy(ExecutionPolicy::default()->withPreflight(false));

    $execId = $runner->start($doc, 'empty_wf', ['greeting' => 'hello'], executionId: 'exec_empty_1');

    $started = array_values(array_filter($events->events, static fn (object $e): bool => $e instanceof RunStartedEvent));
    $completed = array_values(array_filter($events->events, static fn (object $e): bool => $e instanceof RunCompletedEvent));

    expect($execId)->toBe('exec_empty_1')
        ->and($queue->dispatched)->toBeEmpty()
        ->and($store->statusOf('exec_empty_1'))->toBe(ExecutionStatus::Succeeded)
        ->and(array_map(static fn (RunStartedEvent $e): string => $e->workflowId, $started))->toBe(['dep_wf', 'empty_wf'])
        ->and(array_map(static fn (RunCompletedEvent $e): string => $e->workflowId, $completed))->toBe(['dep_wf', 'empty_wf'])
        ->and($completed[1]->outputs)->toBe(['echo' => 'hello', 'fromDep' => 42]);
});

it('handles diamond dependsOn once, fails fast on dependency failure, and shares maxSteps budget in AsyncRunner', function (): void {
    $base = new Workflow('base', null, null, null, [], [StepFactory::http('b1', null, new StepFlow(), new StepIo(), 'op')], [], [], [], []);
    $left = new Workflow('left', null, null, null, ['base'], [StepFactory::http('l1', null, new StepFlow(), new StepIo(), 'op')], [], [], [], []);
    $right = new Workflow('right', null, null, null, ['base'], [StepFactory::http('r1', null, new StepFlow(), new StepIo(), 'op')], [], [], [], []);
    $target = new Workflow('target', null, null, null, ['left', 'right'], [StepFactory::http('t1', null, new StepFlow(), new StepIo(), 'op')], [], [], [], []);
    $doc = parityDocument([$target, $left, $right, $base]);

    // 1. Diamond executes base once.
    $exec = parityExecutor(static fn (): StepExecutionOutcome => StepExecutionOutcome::resolved(200, [], []));
    $queue = new SyncQueueDriver();
    $store = new InMemoryExecutionStore();
    $runner = AsyncRunner::make()
        ->withStore($store)
        ->withQueueDriver($queue)
        ->withExecutor($exec)
        ->withPolicy(ExecutionPolicy::default()->withPreflight(false));

    $runner->start($doc, 'target', [], executionId: 'exec_diamond');
    drainQueue($runner, $queue);

    expect($exec->order)->toBe(['b1', 'l1', 'r1', 't1'])
        ->and($store->statusOf('exec_diamond'))->toBe(ExecutionStatus::Succeeded);

    // 2. Failed prerequisite aborts target without dispatching target step.
    $failDep = new Workflow('dep_fail', null, null, null, [], [
        StepFactory::http('df1', null, new StepFlow(), new StepIo(successCriteria: [new SuccessCriterion(null, '$statusCode == 200', null)]), 'op'),
    ], [], [], [], []);
    $failTarget = new Workflow('target_after_fail', null, null, null, ['dep_fail'], [
        StepFactory::http('tf1', null, new StepFlow(), new StepIo(), 'op'),
    ], [], [], [], []);
    $failDoc = parityDocument([$failTarget, $failDep]);

    $failExec = parityExecutor(static fn (): StepExecutionOutcome => StepExecutionOutcome::resolved(500, [], []));
    $failQueue = new SyncQueueDriver();
    $failStore = new InMemoryExecutionStore();
    $failEvents = new RecordingEventDispatcher();

    $failRunner = AsyncRunner::make()
        ->withStore($failStore)
        ->withQueueDriver($failQueue)
        ->withEventDispatcher($failEvents)
        ->withExecutor($failExec)
        ->withPolicy(ExecutionPolicy::default()->withPreflight(false));

    $failRunner->start($failDoc, 'target_after_fail', [], executionId: 'exec_dep_fail');

    $targetFailed = array_values(array_filter(
        $failEvents->events,
        static fn (object $e): bool => $e instanceof RunFailedEvent && $e->workflowId === 'target_after_fail',
    ));

    expect($failExec->order)->toBe(['df1'])
        ->and($failQueue->dispatched)->toBeEmpty()
        ->and($failStore->statusOf('exec_dep_fail'))->toBe(ExecutionStatus::Failed)
        ->and($targetFailed)->toHaveCount(1);

    // 3. Shared maxSteps budget propagates from prerequisites into async target steps.
    $budgetQueue = new SyncQueueDriver();
    $budgetStore = new InMemoryExecutionStore();
    $budgetExec = parityExecutor(static fn (): StepExecutionOutcome => StepExecutionOutcome::resolved(200, [], []));
    $budgetRunner = AsyncRunner::make()
        ->withStore($budgetStore)
        ->withQueueDriver($budgetQueue)
        ->withExecutor($budgetExec)
        ->withPolicy(ExecutionPolicy::default()->withPreflight(false)->withMaxSteps(3));

    $budgetRunner->start($doc, 'target', [], executionId: 'exec_budget');
    expect(fn () => drainQueue($budgetRunner, $budgetQueue))
        ->toThrow(StepBudgetExceededException::class);
});

it('enforces executionTimeout before step execution, across dependsOn, in StepOutcomeHandler, and allows null unbounded', function (): void {
    // 1. Pre-step timeout: clock advances past executionTimeout before queued job executes -> executor never runs.
    $clock = parityClock();
    $queue = new SyncQueueDriver();
    $store = new InMemoryExecutionStore($clock);
    $events = new RecordingEventDispatcher();
    $exec = parityExecutor(static fn (): StepExecutionOutcome => StepExecutionOutcome::resolved(200, [], []));

    $doc = parityDocument([
        new Workflow('wf_pre', null, null, null, [], [StepFactory::http('s1', null, new StepFlow(), new StepIo(), 'op')], [], [], [], []),
    ]);

    $runner = AsyncRunner::make()
        ->withStore($store)
        ->withQueueDriver($queue)
        ->withClock($clock)
        ->withEventDispatcher($events)
        ->withExecutor($exec)
        ->withPolicy(ExecutionPolicy::default()->withPreflight(false)->withExecutionTimeout(10.0));

    $runner->start($doc, 'wf_pre', [], executionId: 'exec_pre_to');
    $clock->advanceSeconds(15);

    expect(fn () => drainQueue($runner, $queue))
        ->toThrow(ExecutionTimeoutException::class);

    expect($exec->order)->toBe([])
        ->and($store->statusOf('exec_pre_to'))->toBe(ExecutionStatus::Failed);

    // 2. StepOutcomeHandler enforces executionTimeout against persisted startedAt.
    $handlerClock = parityClock();
    $handlerStore = new InMemoryExecutionStore($handlerClock);
    $handlerEvents = new RecordingEventDispatcher();
    $handlerStore->saveState('exec_h_to', [
        'definitionId' => 'def_1',
        'workflowId' => 'wf_pre',
        'steps' => [],
        'inputs' => [],
        'components' => [],
        'startedAt' => (float) $handlerClock->now()->format('U.u'),
    ]);
    $handlerClock->advanceSeconds(20);

    $handler = new StepOutcomeHandler(
        $handlerStore,
        new RunControlFlow(
            new WorkflowEngine(Expression::make()),
            new SyncQueueDriver(),
            new ObservabilityContext(events: $handlerEvents, clock: $handlerClock),
            ExecutionPolicy::default()->withExecutionTimeout(10.0),
        ),
        \Mockery::mock(SubWorkflowInvoker::class),
        Expression::make(),
    );

    $step = $doc->findWorkflow('wf_pre')?->firstStep();
    assert($step instanceof Step);

    expect(fn () => $handler->handle(
        $doc,
        $doc->findWorkflow('wf_pre'),
        $step,
        new WorkflowContext('def_1', [], [], [], 'wf_pre', 'exec_h_to'),
        'exec_h_to',
        true,
    ))->toThrow(ExecutionTimeoutException::class);

    expect($handlerStore->statusOf('exec_h_to'))->toBe(ExecutionStatus::Failed);

    // 3. Unbounded executionTimeout (null) succeeds even after large clock jumps.
    $nullClock = parityClock();
    $nullQueue = new SyncQueueDriver();
    $nullStore = new InMemoryExecutionStore($nullClock);
    $nullRunner = AsyncRunner::make()
        ->withStore($nullStore)
        ->withQueueDriver($nullQueue)
        ->withClock($nullClock)
        ->withExecutor(parityExecutor(static function () use ($nullClock): StepExecutionOutcome {
            $nullClock->advanceSeconds(1000);

            return StepExecutionOutcome::resolved(200, [], []);
        }))
        ->withPolicy(ExecutionPolicy::default()->withPreflight(false)->withExecutionTimeout(null));

    $nullRunner->start($doc, 'wf_pre', [], executionId: 'exec_null_to');
    drainQueue($nullRunner, $nullQueue);

    expect($nullStore->statusOf('exec_null_to'))->toBe(ExecutionStatus::Succeeded);
});

it('enforces executionTimeout across dependsOn chains, resume(), and retryAfter overshoot in StepOutcomeHandler', function (): void {
    // 1. dependsOn prerequisite exceeding executionTimeout aborts before target starts and marks store Failed.
    $depClock = parityClock();
    $depQueue = new SyncQueueDriver();
    $depStore = new InMemoryExecutionStore($depClock);
    $depEvents = new RecordingEventDispatcher();
    $depExec = parityExecutor(static function () use ($depClock): StepExecutionOutcome {
        $depClock->advanceSeconds(15);

        return StepExecutionOutcome::resolved(200, [], []);
    });

    $depDoc = parityDocument([
        new Workflow('slow_dep', null, null, null, [], [StepFactory::http('sd1', null, new StepFlow(), new StepIo(), 'op')], [], [], [], []),
        new Workflow('main_after_slow', null, null, null, ['slow_dep'], [StepFactory::http('ms1', null, new StepFlow(), new StepIo(), 'op')], [], [], [], []),
    ]);

    $depRunner = AsyncRunner::make()
        ->withStore($depStore)
        ->withQueueDriver($depQueue)
        ->withClock($depClock)
        ->withEventDispatcher($depEvents)
        ->withExecutor($depExec)
        ->withPolicy(ExecutionPolicy::default()->withPreflight(false)->withExecutionTimeout(10.0));

    expect(fn () => $depRunner->start($depDoc, 'main_after_slow', [], executionId: 'exec_dep_to'))
        ->toThrow(ExecutionTimeoutException::class);

    expect($depExec->order)->toBe(['sd1'])
        ->and($depQueue->dispatched)->toBeEmpty()
        ->and($depStore->statusOf('exec_dep_to'))->toBe(ExecutionStatus::Failed);

    // 2. Unknown dependsOn workflow throws UnknownWorkflowException.
    $unknownDepDoc = parityDocument([
        new Workflow('orphan', null, null, null, ['missing_dep'], [StepFactory::http('o1', null, new StepFlow(), new StepIo(), 'op')], [], [], [], []),
    ]);
    expect(fn () => AsyncRunner::make()->withPolicy(ExecutionPolicy::default()->withPreflight(false))->start($unknownDepDoc, 'orphan'))
        ->toThrow(UnknownWorkflowException::class);

    // 3. resume() fails with ExecutionTimeoutException when elapsed time exceeds executionTimeout.
    $resClock = parityClock();
    $resStore = new InMemoryExecutionStore($resClock);
    $resDoc = parityDocument([
        new Workflow('wf_res', null, null, null, [], [StepFactory::http('r1', null, new StepFlow(), new StepIo(), 'op')], [], [], [], []),
    ]);
    $resStore->saveState('exec_res_to', [
        'definitionId' => 'def_res',
        'workflowId' => 'wf_res',
        'steps' => [],
        'inputs' => [],
        'components' => [],
        'startedAt' => (float) $resClock->now()->format('U.u'),
    ]);
    $resClock->advanceSeconds(25);

    $resRunner = AsyncRunner::make()
        ->withStore($resStore)
        ->withClock($resClock)
        ->withPolicy(ExecutionPolicy::default()->withPreflight(false)->withExecutionTimeout(10.0));

    expect(fn () => $resRunner->resume($resDoc, 'exec_res_to'))
        ->toThrow(ExecutionTimeoutException::class);
    expect($resStore->statusOf('exec_res_to'))->toBe(ExecutionStatus::Failed);

    // 4. StepOutcomeHandler aborts when retry delay overshoots remaining executionTimeout.
    $retryClock = parityClock();
    $retryStore = new InMemoryExecutionStore($retryClock);
    $retryStore->saveState('exec_retry_delay_to', [
        'definitionId' => 'def_1',
        'workflowId' => 'wf_rd',
        'steps' => [],
        'inputs' => [],
        'components' => [],
        'startedAt' => (float) $retryClock->now()->format('U.u'),
    ]);
    $retryClock->advanceSeconds(8); // 2s remaining of 10s budget; retryAfter=5s overshoots!

    $retryStep = StepFactory::http('s_rd', null, new StepFlow(onFailure: [
        new RetryAction('r_slow', retryAfter: 5.0, retryLimit: 3, stepId: null, workflowId: null, criteria: []),
    ]), new StepIo(), 'op');
    $retryWf = new Workflow('wf_rd', null, null, null, [], [$retryStep], [], [], [], []);
    $retryDoc = parityDocument([$retryWf]);

    $retryHandler = new StepOutcomeHandler(
        $retryStore,
        new RunControlFlow(
            new WorkflowEngine(Expression::make()),
            new SyncQueueDriver(),
            new ObservabilityContext(clock: $retryClock),
            ExecutionPolicy::default()->withExecutionTimeout(10.0),
        ),
        \Mockery::mock(SubWorkflowInvoker::class),
        Expression::make(),
    );

    expect(fn () => $retryHandler->handle(
        $retryDoc,
        $retryWf,
        $retryStep,
        new WorkflowContext('def_1', [], [], [], 'wf_rd', 'exec_retry_delay_to'),
        'exec_retry_delay_to',
        false,
    ))->toThrow(ExecutionTimeoutException::class);
    expect($retryStore->statusOf('exec_retry_delay_to'))->toBe(ExecutionStatus::Failed);
});

it('covers AsyncRunStore delegation, AsyncStateHydrator ExecutionState/corrupt/fresh shapes, and dependency exceptions', function (): void {
    $clock = parityClock();
    $inner = new InMemoryExecutionStore($clock);
    $wrapped = new AsyncRunStore($inner, $clock);

    // Save with startedAt, then overwrite without startedAt -> startedAt is preserved.
    $wrapped->saveState('e_store', ['workflowId' => 'wf', 'startedAt' => 1234.5]);
    $wrapped->saveState('e_store', ['workflowId' => 'wf', 'steps' => ['a' => []]]);
    expect($wrapped->loadState('e_store')['startedAt'] ?? null)->toBe(1234.5)
        ->and($wrapped->getClock())->toBe($clock);

    // Delegate correlation & lifecycle methods.
    $wrapped->markStarted('e_store', 'def', 'wf');
    $wrapped->saveCorrelation('c1', 'e_store', 's1', 'chan/1', 60);
    expect($wrapped->findCorrelation('c1'))->not->toBeNull()
        ->and($wrapped->hasPendingCorrelations('e_store'))->toBeTrue();
    $wrapped->consumeCorrelation('c1');
    expect($wrapped->hasPendingCorrelations('e_store'))->toBeFalse();
    $wrapped->markCompleted('e_store', ExecutionStatus::Succeeded);
    expect($inner->statusOf('e_store'))->toBe(ExecutionStatus::Succeeded);
    $wrapped->deleteState('e_store');
    expect($wrapped->loadState('e_store'))->toBeNull();

    // AsyncStateHydrator: fresh state (no persisted record) preserves context workflows.
    $wf = new Workflow('wf_h', null, null, null, [], [StepFactory::http('s1', null, new StepFlow(), new StepIo(), 'op')], [], [], [], []);
    $step = $wf->firstStep();
    assert($step instanceof Step);
    $sync = new WorkerStateSynchronizer($inner, Expression::make(), null, $clock);
    $freshCtx = (new WorkflowContext('def_1', ['k' => 'v'], [], [], 'wf_h', 'exec_fresh'))
        ->withWorkflowData('dep', ['outputs' => ['x' => 7]])
        ->withStepResult('s1', ['statusCode' => 200, 'attempts' => 1]);
    $freshState = $sync->hydrateState($freshCtx, $wf, $step, ExecutionPolicy::default()->withExecutionTimeout(null));
    expect($freshState->workflows['dep']['outputs']['x'] ?? null)->toBe(7);

    // AsyncStateHydrator: persisted ExecutionState payload with stepAttempts and corrupt steps entry.
    $inner->saveState('exec_es', [
        'executionId' => 'exec_es',
        'definitionId' => '',
        'workflowId' => 'wf_h',
        'stepAttempts' => ['s1' => 2],
        'steps' => ['s1' => ['statusCode' => 500], 'corrupt' => 'bad'],
        'inputs' => [],
        'components' => [],
    ]);
    $esState = $sync->hydrateState(
        new WorkflowContext('def_1', [], [], [], 'wf_h', 'exec_es'),
        $wf,
        $step,
        ExecutionPolicy::default()->withExecutionTimeout(null),
    );
    expect($esState->attemptFor('s1'))->toBe(2)
        ->and($esState->definitionId)->toBe('def_1');

    // AsyncStateHydrator: persisted WorkflowContext payload with succeeded step (attempts=1 -> 0 retries) and non-array step.
    $inner->saveState('exec_wc', [
        'definitionId' => 'def_1',
        'workflowId' => 'wf_h',
        'steps' => [
            'done' => ['status' => StepStatus::Succeeded->value, 'attempts' => 1],
            'zero' => ['status' => StepStatus::Pending->value, 'attempts' => 0],
            'corrupt' => 'bad',
        ],
        'inputs' => ['a' => 1],
        'components' => [],
    ]);
    $wcState = $sync->hydrateState(
        (new WorkflowContext('', [], [], [], 'wf_h', 'exec_wc'))->withStepResult('s1', ['attempts' => 2]),
        $wf,
        $step,
        ExecutionPolicy::default()->withExecutionTimeout(null),
    );
    expect($wcState->attemptFor('done'))->toBe(0)
        ->and($wcState->attemptFor('s1'))->toBe(1)
        ->and($wcState->definitionId)->toBe('def_1');

    // Prerequisite throwing runtime exception marks execution Failed and rethrows.
    $boomStore = new InMemoryExecutionStore();
    $boomExec = parityExecutor(static function (): StepExecutionOutcome {
        throw new \RuntimeException('dep boom');
    });
    $boomDoc = parityDocument([
        new Workflow('dep_boom', null, null, null, [], [StepFactory::http('db1', null, new StepFlow(), new StepIo(), 'op')], [], [], [], []),
        new Workflow('target_boom', null, null, null, ['dep_boom'], [StepFactory::http('tb1', null, new StepFlow(), new StepIo(), 'op')], [], [], [], []),
    ]);
    $boomRunner = AsyncRunner::make()
        ->withStore($boomStore)
        ->withExecutor($boomExec)
        ->withPolicy(ExecutionPolicy::default()->withPreflight(false));

    expect(fn () => $boomRunner->start($boomDoc, 'target_boom', [], executionId: 'exec_dep_boom'))
        ->toThrow(\RuntimeException::class, 'dep boom');
    expect($boomStore->statusOf('exec_dep_boom'))->toBe(ExecutionStatus::Failed);
});
