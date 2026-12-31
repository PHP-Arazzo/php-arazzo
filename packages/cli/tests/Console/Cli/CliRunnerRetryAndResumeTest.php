<?php

declare(strict_types=1);

use Alama\Arazzo\Cli\Console\Cli\CliExecutionStore;
use Alama\Arazzo\Cli\Console\Cli\CliRunner;
use Alama\Arazzo\Cli\Exceptions\CliExecutionException;
use Alama\Arazzo\Contracts\Interfaces\OperationExecutorPluginInterface;
use Alama\Arazzo\Contracts\Spec\Action\RetryAction;
use Alama\Arazzo\Contracts\Spec\ArazzoDocument;
use Alama\Arazzo\Contracts\Spec\Components;
use Alama\Arazzo\Contracts\Spec\Enum\ExecutionStatus;
use Alama\Arazzo\Contracts\Spec\Enum\ParameterIn;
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
use Alama\Arazzo\Runner\Exceptions\ExecutionError;
use Alama\Arazzo\Runner\Execution\RetrySleeper;
use Alama\Arazzo\Runner\Store\InMemoryDefinitionStore;
use Alama\Arazzo\Runtime\State\FileStateStore;
use Alama\Arazzo\Runtime\State\InMemoryStateStore;

function removeStateDir(string $dir): void
{
    if (!is_dir($dir)) {
        return;
    }

    $entries = scandir($dir);
    if (is_array($entries)) {
        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $dir.'/'.$entry;
            if (is_dir($path)) {
                removeStateDir($path);
            } else {
                @unlink($path);
            }
        }
    }

    @rmdir($dir);
}

/**
 * @param  list<float>  $delays
 */
function cliRecordingSleeper(array &$delays): RetrySleeper
{
    return new class($delays) extends RetrySleeper
    {
        /** @param list<float> $delays */
        public function __construct(private array &$delays) {}

        public function sleep(float $seconds): void
        {
            $this->delays[] = $seconds;
        }
    };
}

function cliRetryDocument(float $retryAfter): ArazzoDocument
{
    $retry = new RetryAction(
        name: 'retry_step1',
        retryAfter: $retryAfter,
        retryLimit: 2,
        stepId: null,
        workflowId: null,
        criteria: [],
    );

    $step1 = new Step(
        stepId: 'step1',
        description: null,
        target: new StepTarget(),
        flow: new StepFlow(
            onFailure: [$retry],
        ),
        io: new StepIo(
            successCriteria: [new SuccessCriterion(null, '$statusCode == 200', null)],
            outputs: ['token' => '$response.body.token'],
        ),
    );

    $step2 = new Step(
        stepId: 'step2',
        description: null,
        target: new StepTarget(),
        flow: new StepFlow(dependsOn: ['step1']),
        io: new StepIo(
            parameters: [new Parameter(name: 'auth', in: ParameterIn::Header, value: '$steps.step1.outputs.token')],
            outputs: ['echo' => '$response.body.echo'],
        ),
    );

    $workflow = new Workflow('retry_wf', null, null, null, [], [$step1, $step2], [], [], [], []);

    return new ArazzoDocument(
        arazzo: '1.0.0',
        info: new Info('CLI Retry & Resume', null, null, '1.0.0'),
        sourceDescriptions: [],
        workflows: [$workflow],
        components: new Components([], [], [], []),
        specificationExtensions: [],
    );
}

it('honors retryAfter delay via sleeper without real sleep and forwards step1 outputs to step2', function (): void {
    $dir = tempStateDir();

    try {
        $delays = [];
        $sleeper = cliRecordingSleeper($delays);

        $executor = new class() implements OperationExecutorPluginInterface
        {
            public int $step1Calls = 0;

            public ?string $seenTokenInStep2 = null;

            public function protocol(): string
            {
                return 'cli-retry-fake';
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
                if ($step->stepId === 'step1') {
                    $this->step1Calls++;
                    if ($this->step1Calls === 1) {
                        return StepExecutionOutcome::resolved(503, ['error' => 'busy'], [], inputs: []);
                    }

                    return StepExecutionOutcome::resolved(200, ['token' => 'secret-abc'], [], inputs: []);
                }

                $outputs = $context->getStepOutputs('step1');
                $token = is_string($outputs['token'] ?? null) ? $outputs['token'] : null;
                $this->seenTokenInStep2 = $token;

                return StepExecutionOutcome::resolved(200, ['echo' => $token], [], inputs: []);
            }
        };

        $document = cliRetryDocument(retryAfter: 2.0);
        $definitions = new InMemoryDefinitionStore();
        $definitionId = $definitions->save($document);
        $store = new CliExecutionStore(new FileStateStore($dir));

        $runner = (new CliRunner(
            expression: Expression::make(),
            store: $store,
            definitions: $definitions,
            protocolExecutors: [$executor],
        ))->withSleeper($sleeper);

        $result = $runner->run($document, 'retry_wf', [], 'exec_retry_1', $definitionId);

        expect($result->succeeded())->toBeTrue()
            ->and($result->status)->toBe('succeeded')
            ->and($executor->step1Calls)->toBe(2)
            ->and($executor->seenTokenInStep2)->toBe('secret-abc')
            ->and($delays)->toBe([2.0]);
    } finally {
        removeStateDir($dir);
    }
});

it('does not invoke sleeper when retryAfter is zero or no retries occur', function (): void {
    $dir = tempStateDir();

    try {
        $delays = [];
        $sleeper = cliRecordingSleeper($delays);

        $executor = new class() implements OperationExecutorPluginInterface
        {
            public int $step1Calls = 0;

            public function protocol(): string
            {
                return 'cli-zero-delay-fake';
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
                if ($step->stepId === 'step1') {
                    $this->step1Calls++;
                    if ($this->step1Calls === 1) {
                        return StepExecutionOutcome::resolved(503, ['error' => 'busy'], [], inputs: []);
                    }

                    return StepExecutionOutcome::resolved(200, ['token' => 'ok'], [], inputs: []);
                }

                return StepExecutionOutcome::resolved(200, ['echo' => 'ok'], [], inputs: []);
            }
        };

        $document = cliRetryDocument(retryAfter: 0.0);
        $definitions = new InMemoryDefinitionStore();
        $definitionId = $definitions->save($document);
        $store = new CliExecutionStore(new FileStateStore($dir));

        $runner = (new CliRunner(
            expression: Expression::make(),
            store: $store,
            definitions: $definitions,
            protocolExecutors: [$executor],
        ))->withSleeper($sleeper);

        $result = $runner->run($document, 'retry_wf', [], 'exec_zero_delay', $definitionId);

        expect($result->succeeded())->toBeTrue()
            ->and($executor->step1Calls)->toBe(2)
            ->and($delays)->toBe([]);
    } finally {
        removeStateDir($dir);
    }
});

it('resumes a suspended execution from CliExecutionStore across fresh runner and store instances restoring step1 outputs', function (): void {
    $dir = tempStateDir();

    try {
        $document = cliRetryDocument(retryAfter: 1.0);

        // Phase 1: run step1 to completion, suspend on step2, persist to disk.
        $phase1Executor = new class() implements OperationExecutorPluginInterface
        {
            public function protocol(): string
            {
                return 'cli-suspend-fake';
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
                if ($step->stepId === 'step1') {
                    return StepExecutionOutcome::resolved(200, ['token' => 'persisted-token-42'], [], inputs: []);
                }

                return StepExecutionOutcome::suspended('awaiting-resume');
            }
        };

        $phase1Definitions = new InMemoryDefinitionStore();
        $phase1DefId = $phase1Definitions->save($document);
        $phase1Store = new CliExecutionStore(new FileStateStore($dir));

        $phase1Runner = new CliRunner(
            expression: Expression::make(),
            store: $phase1Store,
            definitions: $phase1Definitions,
            protocolExecutors: [$phase1Executor],
        );

        $suspendedResult = $phase1Runner->run($document, 'retry_wf', ['env' => 'prod'], 'exec_suspend_1', $phase1DefId);
        expect($suspendedResult->suspended)->toBeTrue()
            ->and($suspendedResult->status)->toBe('running');

        // Phase 2: brand new CliExecutionStore, InMemoryDefinitionStore, and CliRunner pointing to same FileStateStore dir.
        $phase2Executor = new class() implements OperationExecutorPluginInterface
        {
            public int $step1Calls = 0;

            public ?string $seenTokenInStep2 = null;

            public function protocol(): string
            {
                return 'cli-resume-fake';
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
                if ($step->stepId === 'step1') {
                    $this->step1Calls++;

                    return StepExecutionOutcome::resolved(200, ['token' => 'unexpected-rerun'], [], inputs: []);
                }

                $outputs = $context->getStepOutputs('step1');
                $token = is_string($outputs['token'] ?? null) ? $outputs['token'] : null;
                $this->seenTokenInStep2 = $token;

                return StepExecutionOutcome::resolved(200, ['echo' => $token], [], inputs: []);
            }
        };

        $phase2Store = new CliExecutionStore(new FileStateStore($dir));
        expect($phase2Store->statusOf('exec_suspend_1'))->toBe(ExecutionStatus::Running);

        $phase2Runner = new CliRunner(
            expression: Expression::make(),
            store: $phase2Store,
            definitions: new InMemoryDefinitionStore(),
            protocolExecutors: [$phase2Executor],
        );

        $resumedResult = $phase2Runner->resume($document, 'exec_suspend_1');

        expect($resumedResult->succeeded())->toBeTrue()
            ->and($resumedResult->status)->toBe('succeeded')
            ->and($resumedResult->suspended)->toBeFalse()
            ->and($phase2Executor->step1Calls)->toBe(0)
            ->and($phase2Executor->seenTokenInStep2)->toBe('persisted-token-42');

        // Phase 3: fresh CliExecutionStore sees terminal Succeeded status and restored outputs on disk.
        $phase3Store = new CliExecutionStore(new FileStateStore($dir));
        expect($phase3Store->statusOf('exec_suspend_1'))->toBe(ExecutionStatus::Succeeded);
        $persisted = $phase3Store->loadState('exec_suspend_1');
        expect($persisted)->not->toBeNull()
            ->and($persisted['steps']['step1']['outputs']['token'] ?? null)->toBe('persisted-token-42')
            ->and($persisted['steps']['step2']['outputs']['echo'] ?? null)->toBe('persisted-token-42');
    } finally {
        removeStateDir($dir);
    }
});

it('persists execution statuses and pending correlations across CliExecutionStore instances', function (): void {
    $dir = tempStateDir();

    try {
        $store1 = new CliExecutionStore(new FileStateStore($dir));
        $store1->markStarted('exec_meta', 'def_1', 'wf_1');
        $store1->saveCorrelation('corr_abc', 'exec_meta', 'wait_step', 'events/orders', 60);

        $store2 = new CliExecutionStore(new FileStateStore($dir));
        expect($store2->statusOf('exec_meta'))->toBe(ExecutionStatus::Running)
            ->and($store2->hasPendingCorrelations('exec_meta'))->toBeTrue()
            ->and($store2->findCorrelation('corr_abc')?->stepId)->toBe('wait_step');

        $store2->consumeCorrelation('corr_abc');
        $store2->markCompleted('exec_meta', ExecutionStatus::Succeeded);

        $store3 = new CliExecutionStore(new FileStateStore($dir));
        expect($store3->statusOf('exec_meta'))->toBe(ExecutionStatus::Succeeded)
            ->and($store3->hasPendingCorrelations('exec_meta'))->toBeFalse()
            ->and($store3->findCorrelation('corr_abc'))->toBeNull();

        $store3->deleteState('exec_meta');
        $store4 = new CliExecutionStore(new FileStateStore($dir));
        expect($store4->statusOf('exec_meta'))->toBeNull();
    } finally {
        removeStateDir($dir);
    }
});

it('records multiple consecutive retry delays and marks Failed when retryLimit is exhausted', function (): void {
    $dir = tempStateDir();

    try {
        $delays = [];
        $sleeper = cliRecordingSleeper($delays);

        $executor = new class() implements OperationExecutorPluginInterface
        {
            public int $step1Calls = 0;

            public function protocol(): string
            {
                return 'cli-multi-retry-fake';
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
                if ($step->stepId === 'step1') {
                    $this->step1Calls++;
                    if ($this->step1Calls <= 2) {
                        return StepExecutionOutcome::resolved(503, ['error' => 'busy'], [], inputs: []);
                    }

                    return StepExecutionOutcome::resolved(200, ['token' => 'third-try'], [], inputs: []);
                }

                return StepExecutionOutcome::resolved(200, ['echo' => 'ok'], [], inputs: []);
            }
        };

        $document = cliRetryDocument(retryAfter: 2.0);
        $definitions = new InMemoryDefinitionStore();
        $definitionId = $definitions->save($document);
        $store = new CliExecutionStore(new FileStateStore($dir));

        $runner = (new CliRunner(
            expression: Expression::make(),
            store: $store,
            definitions: $definitions,
            protocolExecutors: [$executor],
        ))->withSleeper($sleeper);

        $result = $runner->run($document, 'retry_wf', [], 'exec_multi_retry', $definitionId);

        expect($result->succeeded())->toBeTrue()
            ->and($executor->step1Calls)->toBe(3)
            ->and($delays)->toBe([2.0, 2.0]);

        // Now exhaust retryLimit (2 retries -> 3 total attempts failing with 503).
        $exhaustedDelays = [];
        $exhaustedSleeper = cliRecordingSleeper($exhaustedDelays);
        $failingExecutor = new class() implements OperationExecutorPluginInterface
        {
            public int $step1Calls = 0;

            public function protocol(): string
            {
                return 'cli-exhaust-retry-fake';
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
                $this->step1Calls++;

                return StepExecutionOutcome::resolved(503, ['error' => 'still-busy'], [], inputs: []);
            }
        };

        $exhaustedRunner = (new CliRunner(
            expression: Expression::make(),
            store: $store,
            definitions: $definitions,
            protocolExecutors: [$failingExecutor],
        ))->withSleeper($exhaustedSleeper);

        $failedResult = $exhaustedRunner->run($document, 'retry_wf', [], 'exec_exhausted', $definitionId);

        expect($failedResult->failed())->toBeTrue()
            ->and($failedResult->status)->toBe('failed')
            ->and($failedResult->suspended)->toBeFalse()
            ->and($failingExecutor->step1Calls)->toBe(3)
            ->and($exhaustedDelays)->toBe([2.0, 2.0])
            ->and($store->statusOf('exec_exhausted'))->toBe(ExecutionStatus::Failed);
    } finally {
        removeStateDir($dir);
    }
});

it('rejects resume on missing state, already-terminal executions, and missing or empty definitionId', function (): void {
    $dir = tempStateDir();

    try {
        $document = cliRetryDocument(retryAfter: 0.0);
        $stateStore = new FileStateStore($dir);
        $store = new CliExecutionStore($stateStore);
        $definitions = new InMemoryDefinitionStore();

        $runner = new CliRunner(
            expression: Expression::make(),
            store: $store,
            definitions: $definitions,
        );

        // Missing persisted state delegates to AsyncRunner which throws ExecutionError.
        expect(fn () => $runner->resume($document, 'exec_missing'))
            ->toThrow(ExecutionError::class);

        // Already-terminal Succeeded execution must throw and preserve Succeeded status on disk.
        $store->saveState('exec_done', ['definitionId' => 'def_1', 'workflowId' => 'retry_wf']);
        $store->markStarted('exec_done', 'def_1', 'retry_wf');
        $store->markCompleted('exec_done', ExecutionStatus::Succeeded);

        expect(fn () => $runner->resume($document, 'exec_done'))
            ->toThrow(CliExecutionException::class, 'already reached terminal status');
        expect((new CliExecutionStore(new FileStateStore($dir)))->statusOf('exec_done'))
            ->toBe(ExecutionStatus::Succeeded);

        // Already-terminal Failed execution must throw and preserve Failed status on disk.
        $store->saveState('exec_failed', ['definitionId' => 'def_1', 'workflowId' => 'retry_wf']);
        $store->markStarted('exec_failed', 'def_1', 'retry_wf');
        $store->markCompleted('exec_failed', ExecutionStatus::Failed);

        expect(fn () => $runner->resume($document, 'exec_failed'))
            ->toThrow(CliExecutionException::class, 'already reached terminal status');
        expect((new CliExecutionStore(new FileStateStore($dir)))->statusOf('exec_failed'))
            ->toBe(ExecutionStatus::Failed);

        // Missing or empty definitionId on a non-terminal execution must fail fast.
        $store->saveState('exec_no_def', ['workflowId' => 'retry_wf']);
        $store->markStarted('exec_no_def', 'def_1', 'retry_wf');
        expect(fn () => $runner->resume($document, 'exec_no_def'))
            ->toThrow(CliExecutionException::class, 'missing a definitionId');

        $store->saveState('exec_empty_def', ['definitionId' => '', 'workflowId' => 'retry_wf']);
        $store->markStarted('exec_empty_def', '', 'retry_wf');
        expect(fn () => $runner->resume($document, 'exec_empty_def'))
            ->toThrow(CliExecutionException::class, 'missing a definitionId');
    } finally {
        removeStateDir($dir);
    }
});

it('deleteState removes pending correlations across fresh stores and hydrateCorrelation rejects invalid expiresAt cleanly', function (): void {
    $dir = tempStateDir();

    try {
        $store1 = new CliExecutionStore(new FileStateStore($dir));
        $store1->saveState('exec_corr_del', ['definitionId' => 'def_1', 'workflowId' => 'wf_1']);
        $store1->markStarted('exec_corr_del', 'def_1', 'wf_1');
        $store1->saveCorrelation('corr_del_1', 'exec_corr_del', 'wait_step', 'events/orders', 60);
        $store1->saveCorrelation('corr_del_2', 'exec_corr_del', 'wait_step2', 'events/payments');

        $store1->deleteState('exec_corr_del');

        $store2 = new CliExecutionStore(new FileStateStore($dir));
        expect($store2->loadState('exec_corr_del'))->toBeNull()
            ->and($store2->statusOf('exec_corr_del'))->toBeNull()
            ->and($store2->hasPendingCorrelations('exec_corr_del'))->toBeFalse()
            ->and($store2->findCorrelation('corr_del_1'))->toBeNull()
            ->and($store2->findCorrelation('corr_del_2'))->toBeNull();

        // Corrupt expiresAt (malformed string and non-string) must return null without throwing.
        $rawStore = new InMemoryStateStore();
        $corrStore = new CliExecutionStore($rawStore);

        $rawStore->save('cli_corr:corr_bad_str', [
            'correlationId' => 'corr_bad_str',
            'executionId' => 'exec_1',
            'stepId' => 'step1',
            'channelPath' => 'events/a',
            'expiresAt' => 'not-a-valid-atom-date',
        ]);
        expect($corrStore->findCorrelation('corr_bad_str'))->toBeNull();

        $rawStore->save('cli_corr:corr_non_str', [
            'correlationId' => 'corr_non_str',
            'executionId' => 'exec_1',
            'stepId' => 'step1',
            'channelPath' => 'events/a',
            'expiresAt' => 123456,
        ]);
        expect($corrStore->findCorrelation('corr_non_str'))->toBeNull();
    } finally {
        removeStateDir($dir);
    }
});

it('reflects state changes immediately across CliExecutionStore instances and preserves status metadata', function (): void {
    $rawStore = new InMemoryStateStore();
    $storeA = new CliExecutionStore($rawStore);
    $storeB = new CliExecutionStore($rawStore);

    $storeA->markStarted('exec_shared', 'def_shared', 'wf_shared');
    expect($storeB->statusOf('exec_shared'))->toBe(ExecutionStatus::Running);

    $storeA->markCompleted('exec_shared', ExecutionStatus::Succeeded);
    expect($storeB->statusOf('exec_shared'))->toBe(ExecutionStatus::Succeeded);

    $persistedStatus = $rawStore->load('cli_status:exec_shared');
    expect($persistedStatus)->toBe([
        'status' => 'succeeded',
        'definitionId' => 'def_shared',
        'workflowId' => 'wf_shared',
    ]);
});
