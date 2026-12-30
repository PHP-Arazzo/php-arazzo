<?php

declare(strict_types=1);

use Alama\Arazzo\Cli\Console\Cli\CliExecutionStore;
use Alama\Arazzo\Cli\Console\Cli\CliRunner;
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
use Alama\Arazzo\Runner\Execution\RetrySleeper;
use Alama\Arazzo\Runner\Store\InMemoryDefinitionStore;
use Alama\Arazzo\Runtime\State\FileStateStore;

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

it('honors retryAfter delay via sleeper without real sleep and resumes stored executions across fresh stores', function (): void {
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
