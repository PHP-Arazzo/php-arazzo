<?php

declare(strict_types=1);

namespace Alama\Arazzo\Tests\Runner\Async;

use Alama\Arazzo\Contracts\Exceptions\SchemaValidationException;
use Alama\Arazzo\Contracts\Exceptions\TransportException;
use Alama\Arazzo\Contracts\Interfaces\ExpressionInterface;
use Alama\Arazzo\Contracts\Interfaces\OperationExecutorPluginInterface;
use Alama\Arazzo\Contracts\Spec\Action\FailureGotoAction;
use Alama\Arazzo\Contracts\Spec\Action\RetryAction;
use Alama\Arazzo\Contracts\Spec\ArazzoDocument;
use Alama\Arazzo\Contracts\Spec\Components;
use Alama\Arazzo\Contracts\Spec\Enum\CriterionType;
use Alama\Arazzo\Contracts\Spec\Enum\ExecutionStatus;
use Alama\Arazzo\Contracts\Spec\Info;
use Alama\Arazzo\Contracts\Spec\Interfaces\WorkflowContextInterface;
use Alama\Arazzo\Contracts\Spec\Step;
use Alama\Arazzo\Contracts\Spec\StepExecutionOutcome;
use Alama\Arazzo\Contracts\Spec\StepFactory;
use Alama\Arazzo\Contracts\Spec\StepFlow;
use Alama\Arazzo\Contracts\Spec\StepIo;
use Alama\Arazzo\Contracts\Spec\SuccessCriterion;
use Alama\Arazzo\Contracts\Spec\Workflow;
use Alama\Arazzo\Contracts\State\WorkflowContext;
use Alama\Arazzo\Expression\Expression;
use Alama\Arazzo\Runner\Async\StepExecutionWorker;
use Alama\Arazzo\Runner\Data\ExecuteStepJob;
use Alama\Arazzo\Runner\Events\RunCompletedEvent;
use Alama\Arazzo\Runner\Events\RunFailedEvent;
use Alama\Arazzo\Runner\Events\StepExecutedEvent;
use Alama\Arazzo\Runner\Events\StepFailedEvent;
use Alama\Arazzo\Runner\Events\StepRetriedEvent;
use Alama\Arazzo\Runner\Events\StepStartedEvent;
use Alama\Arazzo\Runner\Exceptions\ExecutionError;
use Alama\Arazzo\Runner\Execution\Data\AsyncPorts;
use Alama\Arazzo\Runner\Execution\Data\ObservabilityContext;
use Alama\Arazzo\Runner\Execution\Data\RunControlFlow;
use Alama\Arazzo\Runner\Execution\Defaults\InMemoryLockManager;
use Alama\Arazzo\Runner\Queue\SyncQueueDriver;
use Alama\Arazzo\Runner\Registries\OperationExecutorRegistry;
use Alama\Arazzo\Runner\Store\InMemoryDefinitionStore;
use Alama\Arazzo\Runner\Store\InMemoryExecutionStore;
use Alama\Arazzo\Runner\Sync\WorkflowEngine;
use Alama\Arazzo\Tests\Expression\Support\TestExpression;
use Alama\Arazzo\Tests\Support\RecordingEventDispatcher;
use Closure;
use RuntimeException;

/**
 * @param  Closure(Step, WorkflowContext, ArazzoDocument, string): StepExecutionOutcome  $handler
 */
function makeParityExecutor(Closure $handler): OperationExecutorPluginInterface
{
    return new class($handler) implements OperationExecutorPluginInterface
    {
        /**
         * @param  Closure(Step, WorkflowContext, ArazzoDocument, string): StepExecutionOutcome  $handler
         */
        public function __construct(private readonly Closure $handler) {}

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
            return ($this->handler)($step, $context, $document, $executionId);
        }
    };
}

/**
 * @return array{
 *     worker: StepExecutionWorker,
 *     store: InMemoryExecutionStore,
 *     queue: SyncQueueDriver,
 *     events: RecordingEventDispatcher,
 *     definitionId: string,
 * }
 */
function makeParityWorker(
    ArazzoDocument $document,
    OperationExecutorPluginInterface $plugin,
    ?ExpressionInterface $expression = null,
): array {
    $expr = $expression ?? Expression::make();
    $store = new InMemoryExecutionStore();
    $definitions = new InMemoryDefinitionStore();
    $definitionId = $definitions->save($document, 'parity-def');
    $queue = new SyncQueueDriver();
    $events = new RecordingEventDispatcher();
    $registry = OperationExecutorRegistry::make()->snapshot([$plugin]);

    $worker = new StepExecutionWorker(
        new AsyncPorts($store, $definitions, $queue, new InMemoryLockManager()),
        $expr,
        $registry,
        new RunControlFlow(
            new WorkflowEngine($expr),
            $queue,
            new ObservabilityContext(events: $events),
        ),
    );

    return [
        'worker' => $worker,
        'store' => $store,
        'queue' => $queue,
        'events' => $events,
        'definitionId' => $definitionId,
    ];
}

function drainWorkerQueue(StepExecutionWorker $worker, SyncQueueDriver $queue): void
{
    while ($slot = array_shift($queue->dispatched)) {
        /** @var ExecuteStepJob $job */
        $job = $slot['job'];
        $worker->handle($job);
    }
}

it('handles failed outcomes, exceptions, and events', function (): void {
    $transportError = TransportException::connectionRefused('https://api.test/status', 'GET');
    $step = StepFactory::http(
        's1',
        null,
        new StepFlow(onFailure: [new RetryAction('retry-once', 2, 1, null, null, [])]),
        new StepIo(successCriteria: [new SuccessCriterion(null, '$statusCode != 500', CriterionType::Simple)]),
        operationId: 'checkStatus',
    );
    $workflow = new Workflow('wf1', null, null, null, [], [$step], [], [], [], []);
    $doc = new ArazzoDocument('1.0.0', new Info('Parity', null, null, '1.0.0'), [], [$workflow], new Components([], [], [], []), []);

    $calls = 0;
    $harness = makeParityWorker($doc, makeParityExecutor(static function () use (&$calls, $transportError): StepExecutionOutcome {
        $calls++;

        return StepExecutionOutcome::failed(
            $transportError,
            'transport',
            ['method' => 'GET', 'url' => 'https://api.test/status'],
        );
    }));

    $harness['store']->markStarted('exec-s1', $harness['definitionId'], 'wf1');
    $harness['queue']->dispatch(new ExecuteStepJob($step, new WorkflowContext($harness['definitionId'], [], [], [], 'wf1', 'exec-s1')));
    drainWorkerQueue($harness['worker'], $harness['queue']);

    $retried = array_values(array_filter($harness['events']->events, static fn (object $e): bool => $e instanceof StepRetriedEvent));
    $stepFailed = array_values(array_filter($harness['events']->events, static fn (object $e): bool => $e instanceof StepFailedEvent));
    $runFailed = array_values(array_filter($harness['events']->events, static fn (object $e): bool => $e instanceof RunFailedEvent));
    $stepExecuted = array_values(array_filter($harness['events']->events, static fn (object $e): bool => $e instanceof StepExecutedEvent));

    expect($calls)->toBe(2)
        ->and($harness['store']->statusOf('exec-s1'))->toBe(ExecutionStatus::Failed)
        ->and($stepExecuted)->toBeEmpty()
        ->and($retried)->toHaveCount(1)
        ->and($retried[0]->attempt)->toBe(1)
        ->and($retried[0]->delaySeconds)->toBe(2)
        ->and($retried[0]->lastError)->toBe($transportError)
        ->and($stepFailed)->toHaveCount(2)
        ->and($stepFailed[0]->category)->toBe('transport')
        ->and($stepFailed[0]->cause)->toBe($transportError)
        ->and($runFailed)->toHaveCount(1)
        ->and($runFailed[0]->category)->toBe('transport')
        ->and($runFailed[0]->cause)->toBe($transportError);

    // Unhandled exception must mark the execution Failed in the store.
    $boomHarness = makeParityWorker($doc, makeParityExecutor(static function (): StepExecutionOutcome {
        throw new RuntimeException('unexpected worker crash');
    }));
    $boomHarness['store']->markStarted('exec-crash', $boomHarness['definitionId'], 'wf1');

    expect(fn () => $boomHarness['worker']->handle(new ExecuteStepJob(
        $step,
        new WorkflowContext($boomHarness['definitionId'], [], [], [], 'wf1', 'exec-crash'),
    )))->toThrow(RuntimeException::class, 'unexpected worker crash');

    expect($boomHarness['store']->statusOf('exec-crash'))->toBe(ExecutionStatus::Failed);
});

it('bypasses evaluateSuccessCriteria completely when StepExecutionOutcome is failed', function (): void {
    $transportError = TransportException::timeout('https://api.test/slow', 'POST');
    $step = StepFactory::http(
        's1',
        null,
        new StepFlow(),
        new StepIo(successCriteria: [new SuccessCriterion(null, '$statusCode != 500', CriterionType::Simple)]),
        operationId: 'slowOp',
    );
    $workflow = new Workflow('wf1', null, null, null, [], [$step], [], [], [], []);
    $doc = new ArazzoDocument('1.0.0', new Info('Parity', null, null, '1.0.0'), [], [$workflow], new Components([], [], [], []), []);

    $spyExpression = new class() extends TestExpression
    {
        public bool $criteriaEvaluated = false;

        public function evaluateSuccessCriteria(Step $step, WorkflowContextInterface $context, ?ArazzoDocument $document = null): bool
        {
            $this->criteriaEvaluated = true;

            return true;
        }
    };

    $harness = makeParityWorker($doc, makeParityExecutor(static fn (): StepExecutionOutcome => StepExecutionOutcome::failed(
        $transportError,
        'transport',
        ['method' => 'POST', 'url' => 'https://api.test/slow'],
    )), $spyExpression);

    $harness['worker']->handle(new ExecuteStepJob($step, new WorkflowContext($harness['definitionId'], [], [], [], 'wf1', 'exec-bypass')));

    $persisted = $harness['store']->loadState('exec-bypass');
    $stepRecord = $persisted['steps']['s1'] ?? [];
    $eventNames = array_map(static fn (object $e): string => $e::class, $harness['events']->events);

    expect($spyExpression->criteriaEvaluated)->toBeFalse()
        ->and($harness['store']->statusOf('exec-bypass'))->toBe(ExecutionStatus::Failed)
        ->and($stepRecord['statusCode'])->toBeNull()
        ->and($stepRecord['failureCategory'])->toBe('transport')
        ->and($eventNames)->toBe([
            StepStartedEvent::class,
            StepFailedEvent::class,
            RunFailedEvent::class,
        ]);
});

it('normalizes raw exceptions via ErrorClassifier and propagates delta stepsSpent on failed outcomes', function (): void {
    $step = StepFactory::http('s1', null, new StepFlow(), new StepIo(), operationId: 'op1');
    $workflow = new Workflow('wf1', null, null, null, [], [$step], [], [], [], []);
    $doc = new ArazzoDocument('1.0.0', new Info('Parity', null, null, '1.0.0'), [], [$workflow], new Components([], [], [], []), []);

    $harness = makeParityWorker($doc, makeParityExecutor(static fn (): StepExecutionOutcome => StepExecutionOutcome::failed(
        new RuntimeException('connection refused'),
        'transport',
        ['method' => 'GET', 'url' => 'https://api.test/items'],
    )->withStepsSpent(2)));

    $harness['worker']->handle(new ExecuteStepJob($step, new WorkflowContext($harness['definitionId'], [], [], [], 'wf1', 'exec-norm')));

    $stepFailed = array_values(array_filter($harness['events']->events, static fn (object $e): bool => $e instanceof StepFailedEvent));
    $runFailed = array_values(array_filter($harness['events']->events, static fn (object $e): bool => $e instanceof RunFailedEvent));
    $persisted = $harness['store']->loadState('exec-norm');

    expect($stepFailed)->toHaveCount(1)
        ->and($stepFailed[0]->cause)->toBeInstanceOf(TransportException::class)
        ->and($stepFailed[0]->category)->toBe('transport')
        ->and($runFailed)->toHaveCount(1)
        ->and($runFailed[0]->cause)->toBeInstanceOf(TransportException::class)
        ->and($runFailed[0]->category)->toBe('transport')
        ->and($persisted['stepsSpent'] ?? null)->toBe(3);
});

it('classifies failed outcomes without an exception using their failureCategory and ExecutionError fallback', function (): void {
    $step = StepFactory::http('s1', null, new StepFlow(), new StepIo(), operationId: 'op1');
    $workflow = new Workflow('wf1', null, null, null, [], [$step], [], [], [], []);
    $doc = new ArazzoDocument('1.0.0', new Info('Parity', null, null, '1.0.0'), [], [$workflow], new Components([], [], [], []), []);

    $harness = makeParityWorker($doc, makeParityExecutor(static fn (): StepExecutionOutcome => StepExecutionOutcome::resolved(
        500,
        [],
        ['fault' => 'soap'],
        failureCategory: 'protocol',
    )));

    $harness['worker']->handle(new ExecuteStepJob($step, new WorkflowContext($harness['definitionId'], [], [], [], 'wf1', 'exec-proto')));

    $stepFailed = array_values(array_filter($harness['events']->events, static fn (object $e): bool => $e instanceof StepFailedEvent));
    $runFailed = array_values(array_filter($harness['events']->events, static fn (object $e): bool => $e instanceof RunFailedEvent));

    expect($harness['store']->statusOf('exec-proto'))->toBe(ExecutionStatus::Failed)
        ->and($stepFailed)->toHaveCount(1)
        ->and($stepFailed[0]->category)->toBe('protocol')
        ->and($stepFailed[0]->cause)->toBeInstanceOf(ExecutionError::class)
        ->and($runFailed)->toHaveCount(1)
        ->and($runFailed[0]->category)->toBe('protocol')
        ->and($runFailed[0]->cause)->toBeInstanceOf(ExecutionError::class);
});

it('retries transport failure and recovers cleanly when a subsequent attempt succeeds', function (): void {
    $transportError = TransportException::networkError('https://api.test/flaky', 'GET', 'Temporary glitch');
    $step = StepFactory::http(
        's1',
        null,
        new StepFlow(onFailure: [new RetryAction('retry-flaky', 0, 2, null, null, [])]),
        new StepIo(successCriteria: [new SuccessCriterion(null, '$statusCode == 200', CriterionType::Simple)]),
        operationId: 'flakyOp',
    );
    $workflow = new Workflow('wf1', null, null, null, [], [$step], [], [], [], []);
    $doc = new ArazzoDocument('1.0.0', new Info('Parity', null, null, '1.0.0'), [], [$workflow], new Components([], [], [], []), []);

    $attempt = 0;
    $harness = makeParityWorker($doc, makeParityExecutor(static function () use (&$attempt, $transportError): StepExecutionOutcome {
        $attempt++;

        return $attempt === 1
            ? StepExecutionOutcome::failed($transportError, 'transport')
            : StepExecutionOutcome::resolved(200, ['ok' => true], ['ok' => true]);
    }));

    $harness['queue']->dispatch(new ExecuteStepJob($step, new WorkflowContext($harness['definitionId'], [], [], [], 'wf1', 'exec-recover')));
    drainWorkerQueue($harness['worker'], $harness['queue']);

    $eventNames = array_map(static fn (object $e): string => $e::class, $harness['events']->events);
    $retried = array_values(array_filter($harness['events']->events, static fn (object $e): bool => $e instanceof StepRetriedEvent));

    expect($harness['store']->statusOf('exec-recover'))->toBe(ExecutionStatus::Succeeded)
        ->and($attempt)->toBe(2)
        ->and($retried)->toHaveCount(1)
        ->and($retried[0]->attempt)->toBe(1)
        ->and($retried[0]->delaySeconds)->toBe(0)
        ->and($retried[0]->lastError)->toBe($transportError)
        ->and($eventNames)->toBe([
            StepStartedEvent::class,
            StepRetriedEvent::class,
            StepFailedEvent::class,
            StepStartedEvent::class,
            StepExecutedEvent::class,
            RunCompletedEvent::class,
        ]);
});

it('emits StepFailedEvent with criteria category and StepRetriedEvent on criteria failure retries and goto recovery', function (): void {
    // 1. Criteria failure with retry limit 2 -> 2 StepRetriedEvents (attempts 1, 2) with delaySeconds 3 and ExecutionError lastError.
    $retryStep = StepFactory::http(
        's1',
        null,
        new StepFlow(onFailure: [new RetryAction('retry-criteria', 3, 2, null, null, [])]),
        new StepIo(successCriteria: [new SuccessCriterion(null, '$statusCode == 200', CriterionType::Simple)]),
        operationId: 'op1',
    );
    $retryWf = new Workflow('wf-retry', null, null, null, [], [$retryStep], [], [], [], []);
    $retryDoc = new ArazzoDocument('1.0.0', new Info('Retry', null, null, '1.0.0'), [], [$retryWf], new Components([], [], [], []), []);

    $retryHarness = makeParityWorker($retryDoc, makeParityExecutor(static fn (): StepExecutionOutcome => StepExecutionOutcome::resolved(503, [], ['error' => 'busy'])));
    $retryHarness['queue']->dispatch(new ExecuteStepJob($retryStep, new WorkflowContext($retryHarness['definitionId'], [], [], [], 'wf-retry', 'exec-criteria-retry')));
    drainWorkerQueue($retryHarness['worker'], $retryHarness['queue']);

    $retried = array_values(array_filter($retryHarness['events']->events, static fn (object $e): bool => $e instanceof StepRetriedEvent));
    $stepFailed = array_values(array_filter($retryHarness['events']->events, static fn (object $e): bool => $e instanceof StepFailedEvent));
    $stepExecuted = array_values(array_filter($retryHarness['events']->events, static fn (object $e): bool => $e instanceof StepExecutedEvent));
    $runFailed = array_values(array_filter($retryHarness['events']->events, static fn (object $e): bool => $e instanceof RunFailedEvent));

    expect($retryHarness['store']->statusOf('exec-criteria-retry'))->toBe(ExecutionStatus::Failed)
        ->and($stepExecuted)->toBeEmpty()
        ->and($retried)->toHaveCount(2)
        ->and(array_map(static fn (StepRetriedEvent $e): int => $e->attempt, $retried))->toBe([1, 2])
        ->and(array_map(static fn (StepRetriedEvent $e): ?int => $e->delaySeconds, $retried))->toBe([3, 3])
        ->and($retried[0]->lastError)->toBeInstanceOf(ExecutionError::class)
        ->and($stepFailed)->toHaveCount(3)
        ->and($stepFailed[0]->category)->toBe('criteria')
        ->and($runFailed)->toHaveCount(1)
        ->and($runFailed[0]->category)->toBe('criteria');

    // 2. Criteria failure recovered via onFailure goto -> StepFailedEvent (criteria) without RunFailedEvent.
    $primary = StepFactory::http(
        'primary',
        null,
        new StepFlow(onFailure: [new FailureGotoAction('to-fallback', 'fallback', null, [])]),
        new StepIo(successCriteria: [new SuccessCriterion(null, '$statusCode == 200', CriterionType::Simple)]),
        operationId: 'primaryOp',
    );
    $fallback = StepFactory::http('fallback', null, new StepFlow(), new StepIo(), operationId: 'fallbackOp');
    $gotoWf = new Workflow('wf-goto', null, null, null, [], [$primary, $fallback], [], [], [], []);
    $gotoDoc = new ArazzoDocument('1.0.0', new Info('Goto', null, null, '1.0.0'), [], [$gotoWf], new Components([], [], [], []), []);

    $gotoHarness = makeParityWorker($gotoDoc, makeParityExecutor(static fn (Step $s): StepExecutionOutcome => $s->stepId === 'primary'
        ? StepExecutionOutcome::resolved(500, [], ['err' => true])
        : StepExecutionOutcome::resolved(200, ['recovered' => true], ['recovered' => true])));

    $gotoHarness['queue']->dispatch(new ExecuteStepJob($primary, new WorkflowContext($gotoHarness['definitionId'], [], [], [], 'wf-goto', 'exec-goto-recover')));
    drainWorkerQueue($gotoHarness['worker'], $gotoHarness['queue']);

    $gotoStepFailed = array_values(array_filter($gotoHarness['events']->events, static fn (object $e): bool => $e instanceof StepFailedEvent));
    $gotoRunFailed = array_values(array_filter($gotoHarness['events']->events, static fn (object $e): bool => $e instanceof RunFailedEvent));
    $gotoCompleted = array_values(array_filter($gotoHarness['events']->events, static fn (object $e): bool => $e instanceof RunCompletedEvent));

    expect($gotoHarness['store']->statusOf('exec-goto-recover'))->toBe(ExecutionStatus::Succeeded)
        ->and($gotoStepFailed)->toHaveCount(1)
        ->and($gotoStepFailed[0]->stepId)->toBe('primary')
        ->and($gotoStepFailed[0]->category)->toBe('criteria')
        ->and($gotoRunFailed)->toBeEmpty()
        ->and($gotoCompleted)->toHaveCount(1);
});

it('marks execution Failed in store when recordStepException handles schema or runtime exceptions', function (): void {
    $step = StepFactory::http('s1', null, new StepFlow(), new StepIo(), operationId: 'op1');
    $workflow = new Workflow('wf1', null, null, null, [], [$step], [], [], [], []);
    $doc = new ArazzoDocument('1.0.0', new Info('Ex', null, null, '1.0.0'), [], [$workflow], new Components([], [], [], []), []);

    $schemaHarness = makeParityWorker($doc, makeParityExecutor(static function (): StepExecutionOutcome {
        throw new SchemaValidationException('s1', [['path' => '/id', 'message' => 'required']]);
    }));
    $schemaHarness['store']->markStarted('exec-schema', $schemaHarness['definitionId'], 'wf1');

    expect(fn () => $schemaHarness['worker']->handle(new ExecuteStepJob(
        $step,
        new WorkflowContext($schemaHarness['definitionId'], [], [], [], 'wf1', 'exec-schema'),
    )))->toThrow(SchemaValidationException::class);

    $stepFailed = array_values(array_filter($schemaHarness['events']->events, static fn (object $e): bool => $e instanceof StepFailedEvent));
    $runFailed = array_values(array_filter($schemaHarness['events']->events, static fn (object $e): bool => $e instanceof RunFailedEvent));

    expect($schemaHarness['store']->statusOf('exec-schema'))->toBe(ExecutionStatus::Failed)
        ->and($stepFailed)->toHaveCount(1)
        ->and($stepFailed[0]->category)->toBe('schema')
        ->and($runFailed)->toHaveCount(1)
        ->and($runFailed[0]->category)->toBe('schema');
});
