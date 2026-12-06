<?php

declare(strict_types=1);

use Alama\Arazzo\Contracts\Interfaces\OperationExecutorPluginInterface;
use Alama\Arazzo\Contracts\Spec\ArazzoDocument;
use Alama\Arazzo\Contracts\Spec\Enum\ExecutionStatus;
use Alama\Arazzo\Contracts\Spec\PendingCorrelation;
use Alama\Arazzo\Contracts\Spec\Step;
use Alama\Arazzo\Contracts\Spec\StepExecutionOutcome;
use Alama\Arazzo\Contracts\State\WorkflowContext;
use Alama\Arazzo\Contracts\Support\Events\Dispatcher\SimpleEventDispatcher;
use Alama\Arazzo\Document\Document;
use Alama\Arazzo\Runner\AsyncRunner;
use Alama\Arazzo\Runner\Data\ExecuteStepJob;
use Alama\Arazzo\Runner\Events\RunCompletedEvent;
use Alama\Arazzo\Runner\Events\RunStartedEvent;
use Alama\Arazzo\Runner\Events\StepExecutedEvent;
use Alama\Arazzo\Runner\Execution\Defaults\ExecutionStoreCorrelationBridge;
use Alama\Arazzo\Runner\ExecutionStoreInterface;
use Alama\Arazzo\Runner\Queue\SyncQueueDriver;
use Alama\Arazzo\Runner\Runner;
use Alama\Arazzo\Runner\Store\InMemoryDefinitionStore;
use Alama\Arazzo\Runtime\State\FileStateStore;

/**
 * Protocol-agnostic scripted executor for Runner integration tests.
 */
final class RunnerScriptedExecutor implements OperationExecutorPluginInterface
{
    /** @var list<string> */
    public array $executedSteps = [];

    /** @var array<string, int> */
    public array $attempts = [];

    /**
     * @param  callable(Step, WorkflowContext, int): StepExecutionOutcome  $handler
     */
    public function __construct(private readonly mixed $handler) {}

    public function protocol(): string
    {
        return 'scripted';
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
        $this->executedSteps[] = $step->stepId;
        $this->attempts[$step->stepId] = ($this->attempts[$step->stepId] ?? 0) + 1;

        return ($this->handler)($step, $context, $this->attempts[$step->stepId]);
    }
}

/**
 * File-backed ExecutionStoreInterface wrapping engine's FileStateStore so
 * separate AsyncRunner instances share state strictly through disk files.
 */
final class DiskBackedExecutionStore implements ExecutionStoreInterface
{
    private readonly FileStateStore $stateStore;

    private readonly string $metaDir;

    public function __construct(string $dir)
    {
        $this->stateStore = new FileStateStore($dir.'/state');
        $this->metaDir = $dir.'/meta';
        if (!is_dir($this->metaDir)) {
            mkdir($this->metaDir, 0777, true);
        }
    }

    public function saveState(string $executionId, array $state, ?int $ttlSeconds = null): void
    {
        $this->stateStore->save($executionId, $state, $ttlSeconds);
    }

    public function loadState(string $executionId): ?array
    {
        return $this->stateStore->load($executionId);
    }

    public function deleteState(string $executionId): void
    {
        $this->stateStore->delete($executionId);
    }

    public function markStarted(string $executionId, string $definitionId, string $workflowId): void
    {
        $statuses = $this->readJson('statuses.json');
        $statuses[$executionId] = ExecutionStatus::Running->value;
        $this->writeJson('statuses.json', $statuses);
    }

    public function markCompleted(string $executionId, ExecutionStatus $status): void
    {
        $statuses = $this->readJson('statuses.json');
        $statuses[$executionId] = $status->value;
        $this->writeJson('statuses.json', $statuses);
    }

    public function statusOf(string $executionId): ?ExecutionStatus
    {
        $statuses = $this->readJson('statuses.json');
        $val = $statuses[$executionId] ?? null;

        return is_string($val) ? ExecutionStatus::tryFrom($val) : null;
    }

    public function saveCorrelation(
        string $correlationId,
        string $executionId,
        string $stepId,
        string $channelPath,
        ?int $timeoutSeconds = null,
    ): void {
        $corrs = $this->readJson('correlations.json');
        $corrs[$correlationId] = [
            'correlationId' => $correlationId,
            'executionId' => $executionId,
            'stepId' => $stepId,
            'channelPath' => $channelPath,
            'timeoutSeconds' => $timeoutSeconds,
        ];
        $this->writeJson('correlations.json', $corrs);
    }

    public function findCorrelation(string $correlationId): ?PendingCorrelation
    {
        $corrs = $this->readJson('correlations.json');
        $row = $corrs[$correlationId] ?? null;
        if (!is_array($row)) {
            return null;
        }

        return new PendingCorrelation(
            correlationId: (string) $row['correlationId'],
            executionId: (string) $row['executionId'],
            stepId: (string) $row['stepId'],
            channelPath: (string) $row['channelPath'],
            expiresAt: null,
        );
    }

    public function consumeCorrelation(string $correlationId): void
    {
        $corrs = $this->readJson('correlations.json');
        unset($corrs[$correlationId]);
        $this->writeJson('correlations.json', $corrs);
    }

    public function hasPendingCorrelations(string $executionId): bool
    {
        foreach ($this->readJson('correlations.json') as $row) {
            if (is_array($row) && ($row['executionId'] ?? null) === $executionId) {
                return true;
            }
        }

        return false;
    }

    /** @return array<string, mixed> */
    private function readJson(string $file): array
    {
        $path = $this->metaDir.'/'.$file;
        if (!is_file($path)) {
            return [];
        }

        $decoded = json_decode((string) file_get_contents($path), true);

        return is_array($decoded) ? $decoded : [];
    }

    /** @param array<string, mixed> $data */
    private function writeJson(string $file, array $data): void
    {
        file_put_contents($this->metaDir.'/'.$file, json_encode($data, JSON_THROW_ON_ERROR));
    }
}

it('orchestrates nested sub-workflows, retries with retryLimit, conditional goto with skipped-step tracking, failure recovery, and ordered lifecycle events', function (): void {
    $doc = Document::make()->loadFromYaml(<<<'YAML'
        arazzo: "1.1.0"
        info: { title: Runner Control Flow, version: "1.0" }
        sourceDescriptions:
          - { name: api, url: https://api.test/openapi.yaml, type: openapi }
        workflows:
          - workflowId: parentFlow
            inputs:
              type: object
              properties:
                seed: { type: integer }
            steps:
              - stepId: invokeChild
                workflowId: childFlow
                parameters:
                  - { name: base, value: "$inputs.seed" }
              - stepId: flakyCharge
                operationId: "$sourceDescriptions.api.charge"
                successCriteria:
                  - { condition: "$statusCode == 200" }
                onFailure:
                  - name: retryTransient
                    type: retry
                    retryLimit: 2
                    retryAfter: 0
                onSuccess:
                  - name: skipAudit
                    type: goto
                    stepId: finalize
                outputs:
                  receipt: "$response.body#/receipt"
              - stepId: skippedIntermediate
                operationId: "$sourceDescriptions.api.optionalAudit"
                successCriteria:
                  - { condition: "$statusCode == 200" }
              - stepId: finalize
                operationId: "$sourceDescriptions.api.finish"
                successCriteria:
                  - { condition: "$statusCode == 200" }
                outputs:
                  finalReceipt: "$steps.flakyCharge.outputs.receipt"
            outputs:
              total: "$steps.invokeChild.outputs.childTotal"
              receipt: "$steps.finalize.outputs.finalReceipt"

          - workflowId: childFlow
            steps:
              - stepId: childCompute
                operationId: "$sourceDescriptions.api.compute"
                successCriteria:
                  - { condition: "$statusCode == 200" }
                outputs:
                  val: "$response.body#/val"
            outputs:
              childTotal: "$steps.childCompute.outputs.val"

          - workflowId: recoveryFlow
            steps:
              - stepId: primary
                operationId: "$sourceDescriptions.api.primary"
                successCriteria:
                  - { condition: "$statusCode == 200" }
                onFailure:
                  - name: fallbackBranch
                    type: goto
                    stepId: fallback
              - stepId: fallback
                operationId: "$sourceDescriptions.api.fallback"
                successCriteria:
                  - { condition: "$statusCode == 200" }
                outputs:
                  mode: "$response.body#/mode"
            outputs:
              mode: "$steps.fallback.outputs.mode"
        YAML);

    $executor = new RunnerScriptedExecutor(static function (Step $step, WorkflowContext $ctx, int $attempt): StepExecutionOutcome {
        return match ($step->stepId) {
            'childCompute' => StepExecutionOutcome::resolved(
                200,
                ['val' => ((int) ($ctx->getInputs()['base'] ?? 0)) * 10],
                ['val' => ((int) ($ctx->getInputs()['base'] ?? 0)) * 10],
            ),
            'flakyCharge' => $attempt < 2
                ? StepExecutionOutcome::resolved(503, [], ['error' => 'retry me'])
                : StepExecutionOutcome::resolved(200, ['receipt' => 'rcpt-ok'], ['receipt' => 'rcpt-ok']),
            'finalize' => StepExecutionOutcome::resolved(200, [], ['done' => true]),
            'primary' => StepExecutionOutcome::resolved(500, [], ['error' => 'down']),
            'fallback' => StepExecutionOutcome::resolved(200, ['mode' => 'degraded'], ['mode' => 'degraded']),
            default => StepExecutionOutcome::resolved(200, [], []),
        };
    });

    $events = [];
    $dispatcher = new SimpleEventDispatcher();
    foreach ([RunStartedEvent::class, StepExecutedEvent::class, RunCompletedEvent::class] as $cls) {
        $dispatcher->subscribe($cls, static function (object $e) use (&$events): void {
            $events[] = $e::class;
        });
    }

    $runner = Runner::make()
        ->withExecutor($executor)
        ->withEventDispatcher($dispatcher);

    // 1. Parent workflow invokes child, retries flakyCharge once, skips skippedIntermediate via goto, finishes.
    $result = $runner->run($doc, 'parentFlow', ['seed' => 7]);

    expect($result->isSucceeded())->toBeTrue()
        ->and($result->outputs)->toBe(['total' => 70, 'receipt' => 'rcpt-ok'])
        ->and($executor->attempts['flakyCharge'])->toBe(2)
        ->and($executor->executedSteps)->not->toContain('skippedIntermediate')
        ->and($result->hasStepResult('skippedIntermediate'))->toBeFalse()
        ->and($events[0])->toBe(RunStartedEvent::class)
        ->and($events[array_key_last($events)])->toBe(RunCompletedEvent::class);

    // 2. Failure recovery branch via onFailure: goto recovers cleanly to succeeded workflow.
    $recovery = $runner->run($doc, 'recoveryFlow');
    expect($recovery->isSucceeded())->toBeTrue()
        ->and($recovery->outputs)->toBe(['mode' => 'degraded']);
});

it('suspends and resumes a durable AsyncRunner workflow across two separate process-isolated instances backed by disk', function (): void {
    $dir = sys_get_temp_dir().'/arazzo_runner_disk_'.uniqid();
    mkdir($dir, 0777, true);

    try {
        $doc = Document::make()->loadFromYaml(<<<'YAML'
            arazzo: "1.1.0"
            info: { title: Disk Restart Async Flow, version: "1.0" }
            sourceDescriptions:
              - { name: api, url: https://api.test/openapi.yaml, type: openapi }
            workflows:
              - workflowId: durableFlow
                steps:
                  - stepId: step1
                    operationId: "$sourceDescriptions.api.init"
                    successCriteria: [{ condition: "$statusCode == 200" }]
                    outputs:
                      token: "$response.body#/token"
                  - stepId: waitCallback
                    action: receive
                    channelPath: https://broker.test/hook
                    correlationId: "$inputs.corrKey"
                    dependsOn: [step1]
                    successCriteria: [{ condition: "$statusCode == 200" }]
                    outputs:
                      approvedBy: "$response.body#/approver"
                  - stepId: step3
                    operationId: "$sourceDescriptions.api.complete"
                    dependsOn: [waitCallback]
                    successCriteria: [{ condition: "$statusCode == 200" }]
            YAML);

        // --- Process 1: Start workflow, run step1, suspend at waitCallback ---
        $store1 = new DiskBackedExecutionStore($dir);
        $bridge1 = new ExecutionStoreCorrelationBridge($store1);
        $queue1 = new SyncQueueDriver();
        $defs1 = new InMemoryDefinitionStore();

        $executor1 = new RunnerScriptedExecutor(static function (Step $step, WorkflowContext $ctx) use ($bridge1): StepExecutionOutcome {
            if ($step->stepId === 'waitCallback') {
                $corr = (string) ($ctx->getInputs()['corrKey'] ?? '');
                $bridge1->create($corr, (string) $ctx->getExecutionId(), $step->stepId, (string) $step->target->channelPath);

                return StepExecutionOutcome::suspended();
            }

            return StepExecutionOutcome::resolved(200, ['token' => 't-123'], ['token' => 't-123']);
        });

        $runner1 = AsyncRunner::make()
            ->withStore($store1)
            ->withDefinitions($defs1)
            ->withQueueDriver($queue1)
            ->withExecutor($executor1);

        $execId = $runner1->start($doc, 'durableFlow', ['corrKey' => 'corr-disk-9'], executionId: 'exec-restart-1', definitionId: 'def-restart');

        while ($slot = array_shift($queue1->dispatched)) {
            /** @var ExecuteStepJob $job */
            $job = $slot['job'];
            $runner1->handleStep($job);
        }

        expect($execId)->toBe('exec-restart-1')
            ->and($store1->statusOf('exec-restart-1'))->toBe(ExecutionStatus::Running)
            ->and($store1->hasPendingCorrelations('exec-restart-1'))->toBeTrue()
            ->and($executor1->executedSteps)->toBe(['step1', 'waitCallback']);

        // --- Process 2 (simulated restart): Brand-new store/queue/runner reading only from $dir ---
        $store2 = new DiskBackedExecutionStore($dir);
        $queue2 = new SyncQueueDriver();
        $defs2 = new InMemoryDefinitionStore();
        $defs2->save($doc, 'def-restart');

        $step3SawOutputs = [];
        $executor2 = new RunnerScriptedExecutor(static function (Step $step, WorkflowContext $ctx) use (&$step3SawOutputs): StepExecutionOutcome {
            $step3SawOutputs = [
                'token' => $ctx->getStepOutputs('step1')['token'] ?? null,
                'approvedBy' => $ctx->getStepOutputs('waitCallback')['approvedBy'] ?? null,
            ];

            return StepExecutionOutcome::resolved(200, ['done' => true], ['done' => true]);
        });

        $runner2 = AsyncRunner::make()
            ->withStore($store2)
            ->withDefinitions($defs2)
            ->withQueueDriver($queue2)
            ->withExecutor($executor2);

        $runner2->resumeCorrelation('corr-disk-9', [
            'statusCode' => 200,
            'headers' => ['Content-Type' => 'application/json'],
            'body' => ['approver' => 'alice'],
        ]);

        // Correlation was consumed immediately; duplicate resume is an idempotent no-op with zero extra jobs.
        $dispatchedCount = count($queue2->dispatched);
        expect($store2->hasPendingCorrelations('exec-restart-1'))->toBeFalse();
        $runner2->resumeCorrelation('corr-disk-9', ['statusCode' => 200, 'body' => ['approver' => 'duplicate']]);
        expect($queue2->dispatched)->toHaveCount($dispatchedCount);

        while ($slot = array_shift($queue2->dispatched)) {
            /** @var ExecuteStepJob $job */
            $job = $slot['job'];
            $runner2->handleStep($job);
        }

        expect($store2->statusOf('exec-restart-1'))->toBe(ExecutionStatus::Succeeded)
            ->and($executor2->executedSteps)->toBe(['step3'])
            ->and($step3SawOutputs)->toBe([
                'token' => 't-123',
                'approvedBy' => 'alice',
            ]);
    } finally {
        foreach ([$dir.'/state', $dir.'/meta'] as $sub) {
            array_map('unlink', glob($sub.'/*') ?: []);
            @rmdir($sub);
        }
        @rmdir($dir);
    }
});
