<?php

declare(strict_types=1);

namespace Tests\Execution;

use Alama\Arazzo\Contracts\Data\EvaluationContext;
use Alama\Arazzo\Contracts\Interfaces\LockManagerInterface;
use Alama\Arazzo\Contracts\Interfaces\OperationExecutorPluginInterface;
use Alama\Arazzo\Contracts\Interfaces\QueueDriverInterface;
use Alama\Arazzo\Contracts\Spec\ArazzoDocument;
use Alama\Arazzo\Contracts\Spec\Components;
use Alama\Arazzo\Contracts\Spec\Expression;
use Alama\Arazzo\Contracts\Spec\Info;
use Alama\Arazzo\Contracts\Spec\Step;
use Alama\Arazzo\Contracts\Spec\StepExecutionOutcome;
use Alama\Arazzo\Contracts\Spec\StepFlow;
use Alama\Arazzo\Contracts\Spec\StepIo;
use Alama\Arazzo\Contracts\Spec\StepTarget;
use Alama\Arazzo\Contracts\Spec\Workflow;
use Alama\Arazzo\Contracts\State\WorkflowContext;
use Alama\Arazzo\Runner\Async\StepExecutionWorker;
use Alama\Arazzo\Runner\Data\ExecuteStepJob;
use Alama\Arazzo\Runner\DefinitionStoreInterface;
use Alama\Arazzo\Runner\Events\CorrelationPendingEvent;
use Alama\Arazzo\Runner\Exceptions\StepBudgetExceededException;
use Alama\Arazzo\Runner\Execution\Data\AsyncPorts;
use Alama\Arazzo\Runner\Execution\Data\ObservabilityContext;
use Alama\Arazzo\Runner\Execution\Data\RunControlFlow;
use Alama\Arazzo\Runner\Policy\ExecutionPolicy;
use Alama\Arazzo\Runner\Registries\OperationExecutorRegistry;
use Alama\Arazzo\Runner\Store\InMemoryExecutionStore;
use Alama\Arazzo\Runner\Sync\WorkflowEngine;
use Alama\Arazzo\Tests\Expression\Support\TestExpression;
use Closure;
use Psr\EventDispatcher\EventDispatcherInterface;

class WorkerMockLockManager implements LockManagerInterface
{
    public int $acquireCount = 0;

    /** @var list<string> */
    public array $keysUsed = [];

    public function acquire(string $key, int $ttlSeconds, callable $callback): mixed
    {
        $this->acquireCount++;
        $this->keysUsed[] = $key;

        return $callback();
    }

    public function tryAcquire(string $key, int $ttlSeconds): bool
    {
        $this->acquireCount++;
        $this->keysUsed[] = $key;

        return true;
    }

    public function release(string $key): void {}
}

class WorkerMockExpressionResolver extends TestExpression
{
    public function evaluate(Expression $expression, EvaluationContext $context): mixed
    {
        return $expression->raw;
    }
}

class WorkerMockQueueDriver implements QueueDriverInterface
{
    /** @var list<object> */
    public array $dispatched = [];

    public function dispatch(object $job, int $delaySeconds = 0): void
    {
        $this->dispatched[] = $job;
    }
}

class WorkerHandoffEventDispatcher implements EventDispatcherInterface
{
    /** @var list<object> */
    public array $dispatched = [];

    public function dispatch(object $event): object
    {
        $this->dispatched[] = $event;

        return $event;
    }
}

class WorkerHandoffExpressionResolver extends WorkerMockExpressionResolver
{
    public ?Closure $correlationHook = null;

    public function evaluate(Expression $expression, EvaluationContext $context): mixed
    {
        if ($this->correlationHook !== null) {
            return ($this->correlationHook)($expression->raw);
        }

        return parent::evaluate($expression, $context);
    }
}

class WorkerHandoffDefinitionStore implements DefinitionStoreInterface
{
    public function __construct(private readonly ArazzoDocument $document) {}

    public function save(ArazzoDocument $document, ?string $definitionId = null): string
    {
        return $definitionId ?? 'test-def';
    }

    public function find(string $definitionId): ?ArazzoDocument
    {
        return $this->document;
    }
}

class WorkerHandoffSuspendingExecutor implements OperationExecutorPluginInterface
{
    public function protocol(): string
    {
        return 'handoff';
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
        return StepExecutionOutcome::suspended();
    }
}

/**
 * @return array{0: StepExecutionWorker, 1: WorkerHandoffEventDispatcher, 2: InMemoryExecutionStore}
 */
function makeHandoffWorker(ArazzoDocument $document, WorkerHandoffExpressionResolver $resolver): array
{
    $events = new WorkerHandoffEventDispatcher();
    $store = new InMemoryExecutionStore();
    $queue = new WorkerMockQueueDriver();

    $executors = OperationExecutorRegistry::make();
    $executors->register(new WorkerHandoffSuspendingExecutor());

    $ports = new AsyncPorts(
        store: $store,
        definitions: new WorkerHandoffDefinitionStore($document),
        queueDriver: $queue,
        lockManager: new WorkerMockLockManager(),
    );

    $controlFlow = new RunControlFlow(
        new WorkflowEngine($resolver, maxRetryAttempts: 10, retryBackoffMultiplier: 1.0),
        $queue,
        new ObservabilityContext(events: $events),
    );

    $worker = new StepExecutionWorker($ports, $resolver, $executors, $controlFlow);

    return [$worker, $events, $store];
}

it('emits an empty correlation id for a receive step whose correlation expression resolves to a non-scalar', function (): void {
    $step = new Step('wait-approval', null, StepTarget::async('receive', 'channels/approvals', new Expression('$request.body#/id')), new StepFlow(), new StepIo());
    $workflow = new Workflow('wf_1', null, null, null, [], [$step], [], [], [], []);
    $document = new ArazzoDocument('1.0.0', new Info('Test', null, null, '1.0.0'), [], [$workflow], new Components([], [], [], []), []);

    $resolver = new WorkerHandoffExpressionResolver();
    $resolver->correlationHook = static fn (string $raw): mixed => new \stdClass();

    [$worker, $events] = makeHandoffWorker($document, $resolver);

    $worker->handle(new ExecuteStepJob($step, new WorkflowContext('test-def', [], [], [], 'wf_1', 'exec_1')));

    $pendingEvents = array_values(array_filter(
        $events->dispatched,
        static fn (object $event): bool => $event instanceof CorrelationPendingEvent,
    ));

    expect($pendingEvents)->toHaveCount(1)
        ->and($pendingEvents[0]->correlationId)->toBe('')
        ->and($pendingEvents[0]->channelPath)->toBe('channels/approvals');
});
it('propagates delta stepsSpent from StepExecutionOutcome in async worker and enforces maxSteps', function (): void {
    $step1 = new Step('call1', null, new StepTarget(workflowId: 'child'), new StepFlow(), new StepIo());
    $step2 = new Step('call2', null, new StepTarget(workflowId: 'child'), new StepFlow(dependsOn: ['call1']), new StepIo());
    $workflow = new Workflow('parent', null, null, null, [], [$step1, $step2], [], [], [], []);
    $document = new ArazzoDocument('1.0.0', new Info('Test', null, null, '1.0.0'), [], [$workflow], new Components([], [], [], []), []);

    $store = new InMemoryExecutionStore();
    $queue = new WorkerMockQueueDriver();
    $resolver = new WorkerMockExpressionResolver();

    $executors = OperationExecutorRegistry::make()->snapshot([
        new class() implements OperationExecutorPluginInterface
        {
            public function protocol(): string
            {
                return 'fake-sub';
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
                return StepExecutionOutcome::resolved(200, [], [])->withStepsSpent(3);
            }
        },
    ]);

    $worker = new StepExecutionWorker(
        new AsyncPorts(
            store: $store,
            definitions: new WorkerHandoffDefinitionStore($document),
            queueDriver: $queue,
            lockManager: new WorkerMockLockManager(),
        ),
        $resolver,
        $executors,
        new RunControlFlow(
            new WorkflowEngine($resolver),
            $queue,
            policy: ExecutionPolicy::default()->withMaxSteps(5),
        ),
    );

    $worker->handle(new ExecuteStepJob($step1, new WorkflowContext('test-def', [], [], [], 'parent', 'exec_budget')));

    $persisted = $store->loadState('exec_budget');
    expect($persisted['stepsSpent'] ?? null)->toBe(4)
        ->and($queue->dispatched)->toHaveCount(1);

    $nextJob = $queue->dispatched[0];
    assert($nextJob instanceof ExecuteStepJob);

    expect(fn () => $worker->handle($nextJob))
        ->toThrow(StepBudgetExceededException::class);
});
