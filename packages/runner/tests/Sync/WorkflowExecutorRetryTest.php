<?php

declare(strict_types=1);

namespace Alama\Arazzo\Tests\Runner\Sync;

use Alama\Arazzo\Contracts\Interfaces\OperationExecutorPluginInterface;
use Alama\Arazzo\Contracts\Spec\Action\RetryAction;
use Alama\Arazzo\Contracts\Spec\ArazzoDocument;
use Alama\Arazzo\Contracts\Spec\Components;
use Alama\Arazzo\Contracts\Spec\Info;
use Alama\Arazzo\Contracts\Spec\Step;
use Alama\Arazzo\Contracts\Spec\StepExecutionOutcome;
use Alama\Arazzo\Contracts\Spec\StepFactory;
use Alama\Arazzo\Contracts\Spec\StepFlow;
use Alama\Arazzo\Contracts\Spec\StepIo;
use Alama\Arazzo\Contracts\Spec\SuccessCriterion;
use Alama\Arazzo\Contracts\Spec\Workflow;
use Alama\Arazzo\Contracts\State\WorkflowContext;
use Alama\Arazzo\Runner\Events\RunFailedEvent;
use Alama\Arazzo\Runner\Events\StepRetriedEvent;
use Alama\Arazzo\Runner\Exceptions\ExecutionTimeoutException;
use Alama\Arazzo\Runner\Execution\RetrySleeper;
use Alama\Arazzo\Runner\Policy\ExecutionPolicy;
use Alama\Arazzo\Runner\Runner;
use Alama\Arazzo\Runtime\Policy\RetryPolicy;
use Alama\Arazzo\Tests\Support\RecordingEventDispatcher;
use DateTimeImmutable;
use Psr\Clock\ClockInterface;
use Throwable;

/**
 * @param  list<string>  $timeline
 */
function recordingRetrySleeper(?ClockInterface $clock = null, array &$timeline = []): RetrySleeper
{
    return new class($clock, $timeline) extends RetrySleeper
    {
        /** @var list<float> */
        public array $delays = [];

        /** @param list<string> $timeline */
        public function __construct(
            private readonly ?ClockInterface $clock,
            public array &$timeline,
        ) {}

        public function sleep(float $seconds): void
        {
            $this->delays[] = $seconds;
            $this->timeline[] = "sleep:{$seconds}";
            if ($this->clock !== null && method_exists($this->clock, 'advanceSeconds')) {
                $this->clock->advanceSeconds((int) round($seconds));
            }
        }
    };
}

function retryTestClock(): ClockInterface
{
    return new class() implements ClockInterface
    {
        private DateTimeImmutable $now;

        public function __construct()
        {
            $this->now = new DateTimeImmutable('2026-11-29 12:00:00.000000');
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
 * @param  list<StepExecutionOutcome>  $outcomes
 * @param  list<string>  $timeline
 */
function scriptedRetryPlugin(
    array $outcomes,
    array &$timeline = [],
    ?ClockInterface $clock = null,
    int $stepDurationSeconds = 0,
): OperationExecutorPluginInterface {
    return new class($outcomes, $timeline, $clock, $stepDurationSeconds) implements OperationExecutorPluginInterface
    {
        public int $calls = 0;

        /**
         * @param  list<StepExecutionOutcome>  $outcomes
         * @param  list<string>  $timeline
         */
        public function __construct(
            private readonly array $outcomes,
            public array &$timeline,
            private readonly ?ClockInterface $clock,
            private readonly int $stepDurationSeconds,
        ) {}

        public function protocol(): string
        {
            return 'scripted-retry';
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
            $index = $this->calls;
            $this->calls++;
            $this->timeline[] = "attempt:{$this->calls}";

            if ($this->clock !== null && $this->stepDurationSeconds > 0 && method_exists($this->clock, 'advanceSeconds')) {
                $this->clock->advanceSeconds($this->stepDurationSeconds);
            }

            return $this->outcomes[$index] ?? $this->outcomes[array_key_last($this->outcomes)];
        }
    };
}

function retryWorkflowDocument(RetryAction $retryAction): ArazzoDocument
{
    $step = StepFactory::http(
        stepId: 'flaky',
        description: null,
        flow: new StepFlow(onFailure: [$retryAction]),
        io: new StepIo(
            successCriteria: [
                new SuccessCriterion(null, '$statusCode == 200', null),
            ],
        ),
        operationId: 'flakyOp',
    );

    $workflow = new Workflow(
        workflowId: 'wf-retry',
        summary: null,
        description: null,
        inputs: null,
        dependsOn: [],
        steps: [$step],
        successActions: [],
        failureActions: [],
        outputs: [],
        parameters: [],
    );

    return new ArazzoDocument(
        arazzo: '1.0.1',
        info: new Info(title: 'Retry Delay Test', summary: null, description: null, version: '1.0.0'),
        sourceDescriptions: [],
        workflows: [$workflow],
        components: new Components(inputs: [], parameters: [], successActions: [], failureActions: []),
        specificationExtensions: [],
    );
}

it('waits for retryAfter delay via sleeper seam before each retry attempt in sync execution (S1)', function (): void {
    $timeline = [];
    $sleeper = recordingRetrySleeper(timeline: $timeline);
    $plugin = scriptedRetryPlugin([
        StepExecutionOutcome::resolved(503, [], ['error' => 'busy']),
        StepExecutionOutcome::resolved(503, [], ['error' => 'still busy']),
        StepExecutionOutcome::resolved(200, [], ['ok' => true]),
    ], $timeline);

    $doc = retryWorkflowDocument(new RetryAction(
        name: 'retryLater',
        retryAfter: 5.0,
        retryLimit: 2,
        stepId: null,
        workflowId: null,
        criteria: [],
    ));

    $result = Runner::make()
        ->withSleeper($sleeper)
        ->withExecutor($plugin)
        ->withPolicy(ExecutionPolicy::default()->withPreflight(false))
        ->run($doc, 'wf-retry');

    expect($result->isSucceeded())->toBeTrue()
        ->and($sleeper->delays)->toBe([5.0, 5.0])
        ->and($timeline)->toBe(['attempt:1', 'sleep:5', 'attempt:2', 'sleep:5', 'attempt:3']);
});

it('dispatches StepRetriedEvent with computed delaySeconds instead of null (S2)', function (): void {
    $timeline = [];
    $sleeper = recordingRetrySleeper(timeline: $timeline);
    $events = new RecordingEventDispatcher();
    $plugin = scriptedRetryPlugin([
        StepExecutionOutcome::resolved(503, [], ['error' => 'busy']),
        StepExecutionOutcome::resolved(503, [], ['error' => 'busy']),
        StepExecutionOutcome::resolved(200, [], ['ok' => true]),
    ], $timeline);

    $doc = retryWorkflowDocument(new RetryAction(
        name: 'retryLater',
        retryAfter: 5.0,
        retryLimit: 2,
        stepId: null,
        workflowId: null,
        criteria: [],
    ));

    Runner::make()
        ->withSleeper($sleeper)
        ->withEventDispatcher($events)
        ->withExecutor($plugin)
        ->withPolicy(ExecutionPolicy::default()->withPreflight(false))
        ->run($doc, 'wf-retry');

    $retriedEvents = array_values(array_filter(
        $events->events,
        static fn (object $event): bool => $event instanceof StepRetriedEvent,
    ));

    expect($retriedEvents)->toHaveCount(2)
        ->and($retriedEvents[0]->attempt)->toBe(1)
        ->and($retriedEvents[0]->delaySeconds)->toBe(5)
        ->and($retriedEvents[0]->lastError)->toBeInstanceOf(Throwable::class)
        ->and($retriedEvents[1]->attempt)->toBe(2)
        ->and($retriedEvents[1]->delaySeconds)->toBe(5)
        ->and($retriedEvents[1]->lastError)->toBeInstanceOf(Throwable::class);
});

it('honors RetryPolicy exponential backoff multiplier and HTTP Retry-After header in sync retries (C1)', function (): void {
    $timeline = [];
    $sleeper = recordingRetrySleeper(timeline: $timeline);
    $events = new RecordingEventDispatcher();
    $plugin = scriptedRetryPlugin([
        StepExecutionOutcome::resolved(503, [], ['error' => 'try-1']),
        StepExecutionOutcome::resolved(503, [], ['error' => 'try-2']),
        StepExecutionOutcome::resolved(503, [], ['error' => 'try-3'], responseHeaders: ['Retry-After' => '17']),
        StepExecutionOutcome::resolved(200, [], ['ok' => true]),
    ], $timeline);

    $doc = retryWorkflowDocument(new RetryAction(
        name: 'retryBackoff',
        retryAfter: 5.0,
        retryLimit: 3,
        stepId: null,
        workflowId: null,
        criteria: [],
    ));

    $policy = ExecutionPolicy::default()
        ->withPreflight(false)
        ->withRetryPolicy(RetryPolicy::default()->withBackoffMultiplier(2.0));

    $result = Runner::make()
        ->withSleeper($sleeper)
        ->withEventDispatcher($events)
        ->withExecutor($plugin)
        ->withPolicy($policy)
        ->run($doc, 'wf-retry');

    $retriedEvents = array_values(array_filter(
        $events->events,
        static fn (object $event): bool => $event instanceof StepRetriedEvent,
    ));

    expect($result->isSucceeded())->toBeTrue()
        ->and($sleeper->delays)->toBe([5.0, 10.0, 17.0])
        ->and(array_map(static fn (StepRetriedEvent $e): ?int => $e->delaySeconds, $retriedEvents))
        ->toBe([5, 10, 17]);
});

it('fails with ExecutionTimeoutException without sleeping when retryAfter exceeds remaining executionTimeout (R1)', function (): void {
    $clock = retryTestClock();
    $timeline = [];
    $sleeper = recordingRetrySleeper($clock, $timeline);
    $events = new RecordingEventDispatcher();

    // Each step takes 8s; executionTimeout is 10s (2s remaining), retryAfter is 5s -> overshoots!
    $plugin = scriptedRetryPlugin(
        [StepExecutionOutcome::resolved(503, [], ['error' => 'busy'])],
        $timeline,
        $clock,
        stepDurationSeconds: 8,
    );

    $doc = retryWorkflowDocument(new RetryAction(
        name: 'retrySlow',
        retryAfter: 5.0,
        retryLimit: 3,
        stepId: null,
        workflowId: null,
        criteria: [],
    ));

    $runner = Runner::make()
        ->withClock($clock)
        ->withSleeper($sleeper)
        ->withEventDispatcher($events)
        ->withExecutor($plugin)
        ->withPolicy(ExecutionPolicy::default()->withPreflight(false)->withExecutionTimeout(10.0));

    try {
        $runner->run($doc, 'wf-retry');
        test()->fail('Expected ExecutionTimeoutException was not thrown');
    } catch (ExecutionTimeoutException $e) {
        expect($e->getErrorCode())->toBe('transport.execution_timeout');
    }

    $runFailed = array_values(array_filter(
        $events->events,
        static fn (object $event): bool => $event instanceof RunFailedEvent,
    ));

    expect($sleeper->delays)->toBe([])
        ->and($timeline)->toBe(['attempt:1'])
        ->and($runFailed)->toHaveCount(1)
        ->and($runFailed[0]->category)->toBe('transport')
        ->and($runFailed[0]->cause)->toBeInstanceOf(ExecutionTimeoutException::class);
});

it('allows retry sleep within remaining executionTimeout and unbounded executionTimeout', function (): void {
    $clock = retryTestClock();
    $timeline = [];
    $sleeper = recordingRetrySleeper($clock, $timeline);

    // Step takes 3s + retryAfter 5s = 8s <= 10s timeout -> sleeps and succeeds on attempt 2 (1s, total 9s).
    $plugin = scriptedRetryPlugin([
        StepExecutionOutcome::resolved(503, [], ['error' => 'busy']),
        StepExecutionOutcome::resolved(200, [], ['ok' => true]),
    ], $timeline, $clock, stepDurationSeconds: 2);

    $doc = retryWorkflowDocument(new RetryAction(
        name: 'retryWithinBudget',
        retryAfter: 5.0,
        retryLimit: 2,
        stepId: null,
        workflowId: null,
        criteria: [],
    ));

    $result = Runner::make()
        ->withClock($clock)
        ->withSleeper($sleeper)
        ->withExecutor($plugin)
        ->withPolicy(ExecutionPolicy::default()->withPreflight(false)->withExecutionTimeout(10.0))
        ->run($doc, 'wf-retry');

    expect($result->isSucceeded())->toBeTrue()
        ->and($sleeper->delays)->toBe([5.0]);

    // Unbounded timeout (null) allows large retry delays without timing out.
    $unboundedTimeline = [];
    $unboundedSleeper = recordingRetrySleeper(timeline: $unboundedTimeline);
    $unboundedPlugin = scriptedRetryPlugin([
        StepExecutionOutcome::resolved(503, [], ['error' => 'busy']),
        StepExecutionOutcome::resolved(200, [], ['ok' => true]),
    ], $unboundedTimeline);

    $unboundedDoc = retryWorkflowDocument(new RetryAction(
        name: 'retryLong',
        retryAfter: 600.0,
        retryLimit: 1,
        stepId: null,
        workflowId: null,
        criteria: [],
    ));

    $unboundedResult = Runner::make()
        ->withSleeper($unboundedSleeper)
        ->withExecutor($unboundedPlugin)
        ->withPolicy(ExecutionPolicy::default()->withPreflight(false)->withExecutionTimeout(null))
        ->run($unboundedDoc, 'wf-retry');

    expect($unboundedResult->isSucceeded())->toBeTrue()
        ->and($unboundedSleeper->delays)->toBe([600.0]);
});

it('does not invoke sleeper when retryAfter is zero while still reporting delaySeconds 0 on StepRetriedEvent', function (): void {
    $timeline = [];
    $sleeper = recordingRetrySleeper(timeline: $timeline);
    $events = new RecordingEventDispatcher();
    $plugin = scriptedRetryPlugin([
        StepExecutionOutcome::resolved(503, [], ['error' => 'busy']),
        StepExecutionOutcome::resolved(200, [], ['ok' => true]),
    ], $timeline);

    $doc = retryWorkflowDocument(new RetryAction(
        name: 'retryNow',
        retryAfter: 0.0,
        retryLimit: 1,
        stepId: null,
        workflowId: null,
        criteria: [],
    ));

    $result = Runner::make()
        ->withSleeper($sleeper)
        ->withEventDispatcher($events)
        ->withExecutor($plugin)
        ->withPolicy(ExecutionPolicy::default()->withPreflight(false))
        ->run($doc, 'wf-retry');

    $retriedEvents = array_values(array_filter(
        $events->events,
        static fn (object $event): bool => $event instanceof StepRetriedEvent,
    ));

    expect($result->isSucceeded())->toBeTrue()
        ->and($sleeper->delays)->toBe([])
        ->and($retriedEvents)->toHaveCount(1)
        ->and($retriedEvents[0]->delaySeconds)->toBe(0);
});

it('handles zero, negative, and tiny positive delays in default RetrySleeper', function (): void {
    $sleeper = new RetrySleeper();
    $sleeper->sleep(0.0);
    $sleeper->sleep(-2.5);

    $started = microtime(true);
    $sleeper->sleep(0.001);
    $elapsed = microtime(true) - $started;

    expect($elapsed)->toBeGreaterThanOrEqual(0.0005);
});
