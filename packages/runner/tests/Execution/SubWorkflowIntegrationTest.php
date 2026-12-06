<?php

declare(strict_types=1);

namespace Alama\Arazzo\Tests\Execution;

use Alama\Arazzo\Contracts\Interfaces\OperationExecutorPluginInterface;
use Alama\Arazzo\Contracts\Spec\Action\SubWorkflowSuccessAction;
use Alama\Arazzo\Contracts\Spec\ArazzoDocument;
use Alama\Arazzo\Contracts\Spec\Components;
use Alama\Arazzo\Contracts\Spec\Enum\ExecutionStatus;
use Alama\Arazzo\Contracts\Spec\Info;
use Alama\Arazzo\Contracts\Spec\Step;
use Alama\Arazzo\Contracts\Spec\StepExecutionOutcome;
use Alama\Arazzo\Contracts\Spec\StepFactory;
use Alama\Arazzo\Contracts\Spec\StepFlow;
use Alama\Arazzo\Contracts\Spec\StepIo;
use Alama\Arazzo\Contracts\Spec\Workflow;
use Alama\Arazzo\Contracts\State\WorkflowContext;
use Alama\Arazzo\Document\Document;
use Alama\Arazzo\Expression\Expression;
use Alama\Arazzo\Runner\Async\StepOutcomeHandler;
use Alama\Arazzo\Runner\Async\SubWorkflowInvoker;
use Alama\Arazzo\Runner\AsyncRunner;
use Alama\Arazzo\Runner\Data\ExecuteStepJob;
use Alama\Arazzo\Runner\Exceptions\ExecutionTimeoutException;
use Alama\Arazzo\Runner\Exceptions\PreflightFailureException;
use Alama\Arazzo\Runner\Exceptions\StepBudgetExceededException;
use Alama\Arazzo\Runner\Exceptions\WorkflowCycleException;
use Alama\Arazzo\Runner\Exceptions\WorkflowDepthExceededException;
use Alama\Arazzo\Runner\Execution\Data\RunControlFlow;
use Alama\Arazzo\Runner\Execution\Data\RunnerOptions;
use Alama\Arazzo\Runner\Policy\ExecutionPolicy;
use Alama\Arazzo\Runner\Queue\SyncQueueDriver;
use Alama\Arazzo\Runner\Registries\OperationExecutorRegistry;
use Alama\Arazzo\Runner\Runner;
use Alama\Arazzo\Runner\Store\InMemoryDefinitionStore;
use Alama\Arazzo\Runner\Store\InMemoryExecutionStore;
use Alama\Arazzo\Runner\Sync\ExecutionGraphFactory;
use Alama\Arazzo\Runner\Sync\WorkflowEngine;
use DateTimeImmutable;
use Psr\Clock\ClockInterface;

afterEach(function (): void {
    OperationExecutorRegistry::reset();
});

function parseYamlDoc(string $yaml): ArazzoDocument
{
    return Document::create()->loadFromYaml($yaml);
}

/**
 * In-memory operation executor for integration tests: records every leaf step
 * invocation with its workflowId, stepId, and workflow inputs, and optionally
 * fails specific `(stepId, attempt)` combinations.
 */
final class RecordingLeafExecutor implements OperationExecutorPluginInterface
{
    /** @var list<array{workflowId: ?string, stepId: string, inputs: array<string, mixed>, stepInputs: array<string, mixed>, callStack: list<string>}> */
    public array $calls = [];

    /** @var array<string, int> */
    private array $attempts = [];

    /**
     * @param  array<string, list<int>>  $failOnAttempts  Map of stepId => 1-based attempts that fail
     * @param  array<string, array<string, mixed>>  $outputsByStep
     */
    public function __construct(
        private readonly array $failOnAttempts = [],
        private readonly array $outputsByStep = [],
    ) {}

    public function name(): string
    {
        return 'integration-leaf';
    }

    public function priority(): int
    {
        return 0;
    }

    public function supports(Step $step, ArazzoDocument $document): bool
    {
        return !$step->isSubWorkflow();
    }

    public function execute(Step $step, WorkflowContext $context, ArazzoDocument $document, string $executionId): StepExecutionOutcome
    {
        $attempt = ($this->attempts[$step->stepId] ?? 0) + 1;
        $this->attempts[$step->stepId] = $attempt;

        $this->calls[] = [
            'workflowId' => $context->getWorkflowId(),
            'stepId' => $step->stepId,
            'inputs' => $context->getInputs(),
            'stepInputs' => $context->getSteps(),
            'callStack' => $context->getWorkflowCallStack(),
        ];

        if (in_array($attempt, $this->failOnAttempts[$step->stepId] ?? [], true)) {
            return StepExecutionOutcome::resolved(500, [], ['error' => 'forced failure'], failureCategory: 'http');
        }

        $outputs = $this->outputsByStep[$step->stepId] ?? [
            'step' => $step->stepId,
            'attempt' => $attempt,
            'echoInputs' => $context->getInputs(),
        ];

        return StepExecutionOutcome::resolved(
            statusCode: 200,
            outputs: $outputs,
            responseBody: $outputs,
            inputs: $context->getInputs(),
        );
    }

    /** @return list<string> */
    public function stepIds(): array
    {
        return array_column($this->calls, 'stepId');
    }
}

function drainAsyncRunner(
    ArazzoDocument $document,
    string $workflowId,
    OperationExecutorPluginInterface $leafExecutor,
    ?ExecutionPolicy $policy = null,
    array $inputs = [],
): array {
    $store = new InMemoryExecutionStore();
    $definitions = new InMemoryDefinitionStore();
    $queue = new SyncQueueDriver();

    $async = AsyncRunner::create()
        ->withStore($store)
        ->withDefinitions($definitions)
        ->withQueueDriver($queue)
        ->withExecutor($leafExecutor)
        ->withPolicy($policy ?? ExecutionPolicy::default());

    $executionId = $async->start($document, $workflowId, $inputs);

    $index = 0;
    while ($index < count($queue->dispatched)) {
        $job = $queue->dispatched[$index]['job'];
        $index++;
        assert($job instanceof ExecuteStepJob);
        $async->handleStep($job);
    }

    return [
        'executionId' => $executionId,
        'status' => $store->statusOf($executionId),
        'state' => $store->loadState($executionId),
    ];
}

it('interpolates embedded, bare, reusable, and workflow-level parameters from real YAML and exposes step inputs downstream', function (): void {
    $yaml = <<<'YAML'
arazzo: 1.0.1
info:
  title: Sub-workflow Interpolation Integration
  version: 1.0.0
sourceDescriptions:
  - name: api
    url: https://api.example.com/openapi.yaml
    type: openapi
components:
  parameters:
    reusableAuth:
      name: reusableAuth
      in: header
      value: "Token {$steps.login.outputs.token}"
workflows:
  - workflowId: parent
    parameters:
      - name: inherited
        in: header
        value: "Tenant-{$inputs.tenant}"
    steps:
      - stepId: login
        operationId: doLogin
        outputs:
          token: $response.body#/token
      - stepId: callChild
        workflowId: child
        dependsOn: [login]
        parameters:
          - name: authorization
            in: header
            value: "Bearer {$steps.login.outputs.token}"
          - name: bareToken
            in: query
            value: "$steps.login.outputs.token"
          - name: altToken
            in: query
            value: "alt-${steps.login.outputs.token}"
          - reference: "$components.parameters.reusableAuth"
      - stepId: inspectAfter
        operationId: doInspect
        dependsOn: [callChild]
        parameters:
          - name: seenAuth
            in: query
            value: "{$steps.callChild.inputs.authorization}"
    outputs:
      childAuth: $steps.callChild.outputs.receivedAuth
      seenAuth: $steps.callChild.inputs.authorization
  - workflowId: child
    steps:
      - stepId: childWork
        operationId: doChildWork
    outputs:
      receivedAuth: $inputs.authorization
      receivedBare: $inputs.bareToken
      receivedAlt: $inputs.altToken
      receivedReusable: $inputs.reusableAuth
      receivedInherited: $inputs.inherited
YAML;

    $doc = parseYamlDoc($yaml);
    $leaf = new RecordingLeafExecutor(outputsByStep: [
        'login' => ['token' => 'secret-xyz'],
        'childWork' => ['ok' => true],
        'inspectAfter' => ['done' => true],
    ]);

    $result = Runner::create()
        ->withExecutor($leaf)
        ->withPolicy(ExecutionPolicy::default()->withPreflight(false))
        ->run($doc, 'parent', ['tenant' => 'acme']);

    expect($result->isSucceeded())->toBeTrue()
        ->and($result->stepsSpent)->toBe(4) // login + childWork + callChild + inspectAfter
        ->and($leaf->calls[1]['workflowId'])->toBe('child')
        ->and($leaf->calls[1]['inputs'])->toBe([
            'inherited' => 'Tenant-acme',
            'authorization' => 'Bearer secret-xyz',
            'bareToken' => 'secret-xyz',
            'altToken' => 'alt-secret-xyz',
            'reusableAuth' => 'Token secret-xyz',
        ])
        ->and($result->outputs['childAuth'])->toBe('Bearer secret-xyz')
        ->and($result->outputs['seenAuth'])->toBe('Bearer secret-xyz');
});

it('rejects direct and 3-way cyclic YAML sub-workflows while allowing diamond non-cycles', function (): void {
    $directCycleYaml = <<<'YAML'
arazzo: 1.0.1
info: { title: Direct Cycle, version: 1.0.0 }
sourceDescriptions:
  - { name: api, url: https://api.example.com/o.yaml, type: openapi }
workflows:
  - workflowId: wfA
    steps:
      - { stepId: loop, workflowId: wfA }
YAML;

    expect(fn () => Runner::create()
        ->withExecutor(new RecordingLeafExecutor())
        ->withPolicy(ExecutionPolicy::default()->withPreflight(false))
        ->run(parseYamlDoc($directCycleYaml), 'wfA'))
        ->toThrow(WorkflowCycleException::class);

    $threeWayCycleYaml = <<<'YAML'
arazzo: 1.0.1
info: { title: 3-Way Cycle, version: 1.0.0 }
sourceDescriptions:
  - { name: api, url: https://api.example.com/o.yaml, type: openapi }
workflows:
  - workflowId: wfA
    steps: [{ stepId: toB, workflowId: wfB }]
  - workflowId: wfB
    steps: [{ stepId: toC, workflowId: wfC }]
  - workflowId: wfC
    steps: [{ stepId: backToA, workflowId: wfA }]
YAML;

    expect(fn () => Runner::create()
        ->withExecutor(new RecordingLeafExecutor())
        ->withPolicy(ExecutionPolicy::default()->withPreflight(false))
        ->run(parseYamlDoc($threeWayCycleYaml), 'wfA'))
        ->toThrow(WorkflowCycleException::class);

    // Diamond: A -> B -> D and A -> C -> D (same D invoked twice via separate branches = NOT a cycle)
    $diamondYaml = <<<'YAML'
arazzo: 1.0.1
info: { title: Diamond, version: 1.0.0 }
sourceDescriptions:
  - { name: api, url: https://api.example.com/o.yaml, type: openapi }
workflows:
  - workflowId: wfA
    steps:
      - { stepId: toB, workflowId: wfB }
      - { stepId: toC, workflowId: wfC, dependsOn: [toB] }
  - workflowId: wfB
    steps: [{ stepId: bToD, workflowId: wfD }]
  - workflowId: wfC
    steps: [{ stepId: cToD, workflowId: wfD }]
  - workflowId: wfD
    steps: [{ stepId: leaf, operationId: doLeaf }]
YAML;

    $leaf = new RecordingLeafExecutor();
    $result = Runner::create()
        ->withExecutor($leaf)
        ->withPolicy(ExecutionPolicy::default()->withPreflight(false)->withMaxWorkflowDepth(3))
        ->run(parseYamlDoc($diamondYaml), 'wfA');

    expect($result->isSucceeded())->toBeTrue()
        ->and($leaf->stepIds())->toBe(['leaf', 'leaf'])
        ->and($result->stepsSpent)->toBe(6) // (leaf+bToD+toB) + (leaf+cToD+toC)
        ->and($result->workflowCallStack)->toBe(['wfA']);
});

it('detects immediate self-cycle and ancestor cycle after cross-workflow goto transfer', function (): void {
    // wfA --goto--> wfB --subworkflow--> wfB (must throw immediately on first loop step without re-running wfB's prep step!)
    $gotoSelfCycleYaml = <<<'YAML'
arazzo: 1.0.1
info: { title: Goto then Self-Cycle, version: 1.0.0 }
sourceDescriptions:
  - { name: api, url: https://api.example.com/o.yaml, type: openapi }
workflows:
  - workflowId: wfA
    steps:
      - stepId: jump
        operationId: opJump
        onSuccess:
          - name: goB
            type: goto
            workflowId: wfB
  - workflowId: wfB
    steps:
      - stepId: prepB
        operationId: opPrepB
      - stepId: loopB
        workflowId: wfB
        dependsOn: [prepB]
YAML;

    $leaf = new RecordingLeafExecutor();
    expect(fn () => Runner::create()
        ->withExecutor($leaf)
        ->withPolicy(ExecutionPolicy::default()->withPreflight(false))
        ->run(parseYamlDoc($gotoSelfCycleYaml), 'wfA'))
        ->toThrow(WorkflowCycleException::class);

    // prepB must have run ONCE, not twice!
    expect($leaf->stepIds())->toBe(['jump', 'prepB']);

    // parent --subworkflow--> wfA --goto--> wfB --subworkflow--> parent (parent is STILL an active ancestor!)
    $gotoAncestorCycleYaml = <<<'YAML'
arazzo: 1.0.1
info: { title: Goto then Ancestor Cycle, version: 1.0.0 }
sourceDescriptions:
  - { name: api, url: https://api.example.com/o.yaml, type: openapi }
workflows:
  - workflowId: parent
    steps:
      - stepId: callA
        workflowId: wfA
  - workflowId: wfA
    steps:
      - stepId: jumpToB
        operationId: opJump
        onSuccess:
          - name: goB
            type: goto
            workflowId: wfB
  - workflowId: wfB
    steps:
      - stepId: backToParent
        workflowId: parent
YAML;

    expect(fn () => Runner::create()
        ->withExecutor(new RecordingLeafExecutor())
        ->withPolicy(ExecutionPolicy::default()->withPreflight(false))
        ->run(parseYamlDoc($gotoAncestorCycleYaml), 'parent'))
        ->toThrow(WorkflowCycleException::class);
});

it('enforces exact maxWorkflowDepth boundaries across a 4-level YAML chain', function (): void {
    $yaml = <<<'YAML'
arazzo: 1.0.1
info: { title: Depth 4, version: 1.0.0 }
sourceDescriptions:
  - { name: api, url: https://api.example.com/o.yaml, type: openapi }
workflows:
  - workflowId: L1
    steps: [{ stepId: s1, workflowId: L2 }]
  - workflowId: L2
    steps: [{ stepId: s2, workflowId: L3 }]
  - workflowId: L3
    steps: [{ stepId: s3, workflowId: L4 }]
  - workflowId: L4
    steps: [{ stepId: leaf, operationId: opLeaf }]
YAML;

    $doc = parseYamlDoc($yaml);

    foreach ([1, 2, 3] as $limit) {
        $leaf = new RecordingLeafExecutor();
        expect(fn () => Runner::create()
            ->withExecutor($leaf)
            ->withPolicy(ExecutionPolicy::default()->withPreflight(false)->withMaxWorkflowDepth($limit))
            ->run($doc, 'L1'))
            ->toThrow(WorkflowDepthExceededException::class);
        expect($leaf->calls)->toBeEmpty();
    }

    $leaf = new RecordingLeafExecutor();
    $result = Runner::create()
        ->withExecutor($leaf)
        ->withPolicy(ExecutionPolicy::default()->withPreflight(false)->withMaxWorkflowDepth(4))
        ->run($doc, 'L1');

    expect($result->isSucceeded())->toBeTrue()
        ->and($leaf->stepIds())->toBe(['leaf'])
        ->and($result->stepsSpent)->toBe(4)
        ->and($result->workflowCallStack)->toBe(['L1']);
});

it('tracks combined stepsSpent across sub-workflow onFailure retry without false cycles', function (): void {
    $yaml = <<<'YAML'
arazzo: 1.0.1
info: { title: Retry SubWorkflow, version: 1.0.0 }
sourceDescriptions:
  - { name: api, url: https://api.example.com/o.yaml, type: openapi }
workflows:
  - workflowId: parent
    steps:
      - stepId: callChild
        workflowId: child
        onFailure:
          - name: retryChild
            type: retry
            retryLimit: 2
            retryAfter: 0
  - workflowId: child
    steps:
      - stepId: c1
        operationId: op1
      - stepId: c2
        operationId: op2
        dependsOn: [c1]
YAML;

    $doc = parseYamlDoc($yaml);

    // c2 fails on attempt 1, succeeds on attempt 2: 3 steps per attempt = 6 total
    $leafOk = new RecordingLeafExecutor(failOnAttempts: ['c2' => [1]]);
    $result = Runner::create()
        ->withExecutor($leafOk)
        ->withPolicy(ExecutionPolicy::default()->withPreflight(false)->withMaxSteps(6))
        ->run($doc, 'parent');

    expect($result->isSucceeded())->toBeTrue()
        ->and($leafOk->stepIds())->toBe(['c1', 'c2', 'c1', 'c2'])
        ->and($result->stepsSpent)->toBe(6);

    // Under maxSteps: 5, attempt 2 must breach the shared budget
    $leafBudget = new RecordingLeafExecutor(failOnAttempts: ['c2' => [1]]);
    expect(fn () => Runner::create()
        ->withExecutor($leafBudget)
        ->withPolicy(ExecutionPolicy::default()->withPreflight(false)->withMaxSteps(5))
        ->run($doc, 'parent'))
        ->toThrow(StepBudgetExceededException::class);
});

it('accounts for failed child steps across onFailure goto recovery with interpolated goto parameters', function (): void {
    $yaml = <<<'YAML'
arazzo: 1.0.1
info: { title: Failure Goto Recovery, version: 1.0.0 }
sourceDescriptions:
  - { name: api, url: https://api.example.com/o.yaml, type: openapi }
workflows:
  - workflowId: parent
    steps:
      - stepId: callChild
        workflowId: child
        onFailure:
          - name: recoverGoto
            type: goto
            workflowId: recovery
            parameters:
              - name: note
                in: query
                value: "Recovered-{$inputs.reqId}"
  - workflowId: child
    steps:
      - stepId: c1
        operationId: op1
      - stepId: c2
        operationId: op2
        dependsOn: [c1]
  - workflowId: recovery
    steps:
      - stepId: fix
        operationId: opFix
    outputs:
      note: $inputs.note
YAML;

    $leaf = new RecordingLeafExecutor(failOnAttempts: ['c2' => [1]]);
    $result = Runner::create()
        ->withExecutor($leaf)
        ->withPolicy(ExecutionPolicy::default()->withPreflight(false)->withMaxSteps(10))
        ->run(parseYamlDoc($yaml), 'parent', ['reqId' => 'req-77']);

    expect($result->isSucceeded())->toBeTrue()
        ->and($leaf->stepIds())->toBe(['c1', 'c2', 'fix'])
        ->and($result->stepsSpent)->toBe(4) // c1 + c2 + parent callChild + fix
        ->and($result->outputs['note'])->toBe('Recovered-req-77');
});

it('bounds empty 0-step sub-workflows invoked in a goto loop by maxSteps', function (): void {
    $yaml = <<<'YAML'
arazzo: 1.0.1
info: { title: Empty Child Loop, version: 1.0.0 }
sourceDescriptions:
  - { name: api, url: https://api.example.com/o.yaml, type: openapi }
workflows:
  - workflowId: parent
    steps:
      - stepId: callEmpty
        workflowId: emptyChild
        onSuccess:
          - name: again
            type: goto
            stepId: callEmpty
  - workflowId: emptyChild
    steps: []
YAML;

    expect(fn () => Runner::create()
        ->withExecutor(new RecordingLeafExecutor())
        ->withPolicy(ExecutionPolicy::default()->withPreflight(false)->withMaxSteps(3))
        ->run(parseYamlDoc($yaml), 'parent'))
        ->toThrow(StepBudgetExceededException::class);
});

it('shares maxSteps across workflow dependsOn prerequisites that themselves invoke sub-workflows', function (): void {
    $yaml = <<<'YAML'
arazzo: 1.0.1
info: { title: DependsOn + SubWorkflow, version: 1.0.0 }
sourceDescriptions:
  - { name: api, url: https://api.example.com/o.yaml, type: openapi }
workflows:
  - workflowId: helper
    steps:
      - { stepId: h1, operationId: opH1 }
      - { stepId: h2, operationId: opH2, dependsOn: [h1] }
  - workflowId: setup
    steps:
      - { stepId: callHelper, workflowId: helper }
  - workflowId: worker
    steps:
      - { stepId: w1, operationId: opW1 }
      - { stepId: w2, operationId: opW2, dependsOn: [w1] }
  - workflowId: target
    dependsOn: [setup]
    steps:
      - { stepId: callWorker, workflowId: worker }
YAML;

    $doc = parseYamlDoc($yaml);

    $ok = Runner::create()
        ->withExecutor(new RecordingLeafExecutor())
        ->withPolicy(ExecutionPolicy::default()->withPreflight(false)->withMaxSteps(6))
        ->run($doc, 'target');

    expect($ok->isSucceeded())->toBeTrue()
        ->and($ok->stepsSpent)->toBe(6); // (h1+h2+callHelper) + (w1+w2+callWorker)

    expect(fn () => Runner::create()
        ->withExecutor(new RecordingLeafExecutor())
        ->withPolicy(ExecutionPolicy::default()->withPreflight(false)->withMaxSteps(5))
        ->run($doc, 'target'))
        ->toThrow(StepBudgetExceededException::class);
});

it('enforces budget, interpolation, and dependency scoping in single-step Runner::runStep() with sub-workflows', function (): void {
    $yaml = <<<'YAML'
arazzo: 1.0.1
info: { title: RunStep SubWorkflow, version: 1.0.0 }
sourceDescriptions:
  - { name: api, url: https://api.example.com/o.yaml, type: openapi }
workflows:
  - workflowId: authWf
    steps:
      - { stepId: issueToken, operationId: opAuth }
    outputs:
      token: $steps.issueToken.outputs.token
  - workflowId: orderWf
    steps:
      - { stepId: o1, operationId: opO1 }
      - { stepId: o2, operationId: opO2, dependsOn: [o1] }
    outputs:
      usedAuth: $inputs.auth
  - workflowId: main
    steps:
      - { stepId: depCall, workflowId: authWf }
      - stepId: targetCall
        workflowId: orderWf
        dependsOn: [depCall]
        parameters:
          - name: auth
            in: header
            value: "Bearer {$steps.depCall.outputs.token}"
      - { stepId: afterCall, operationId: opAfter, dependsOn: [targetCall] }
YAML;

    $doc = parseYamlDoc($yaml);
    $leaf = new RecordingLeafExecutor(outputsByStep: [
        'issueToken' => ['token' => 'tok-single-step'],
    ]);

    $result = Runner::create()
        ->withExecutor($leaf)
        ->withPolicy(ExecutionPolicy::default()->withPreflight(false)->withMaxSteps(5))
        ->runStep($doc, 'targetCall', workflowId: 'main');

    expect($result->isSucceeded())->toBeTrue()
        ->and($leaf->stepIds())->toBe(['issueToken', 'o1', 'o2'])
        ->and($result->stepsSpent)->toBe(5)
        ->and($result->stepResults['targetCall']->outputs['usedAuth'])->toBe('Bearer tok-single-step');

    expect(fn () => Runner::create()
        ->withExecutor(new RecordingLeafExecutor(outputsByStep: ['issueToken' => ['token' => 'tok-single-step']]))
        ->withPolicy(ExecutionPolicy::default()->withPreflight(false)->withMaxSteps(4))
        ->runStep($doc, 'targetCall', workflowId: 'main'))
        ->toThrow(StepBudgetExceededException::class);
});

it('maintains full sync and AsyncRunner parity on cycles, depth, shared step budget, and interpolation', function (): void {
    $yaml = <<<'YAML'
arazzo: 1.0.1
info: { title: Async Parity, version: 1.0.0 }
sourceDescriptions:
  - { name: api, url: https://api.example.com/o.yaml, type: openapi }
workflows:
  - workflowId: parent
    steps:
      - { stepId: login, operationId: opLogin }
      - stepId: call1
        workflowId: child
        dependsOn: [login]
        parameters:
          - name: auth
            in: header
            value: "Bearer {$steps.login.outputs.token}"
      - stepId: call2
        workflowId: child
        dependsOn: [call1]
        parameters:
          - name: auth
            in: header
            value: "Bearer {$steps.login.outputs.token}"
    outputs:
      lastAuth: $steps.call2.outputs.seenAuth
  - workflowId: child
    steps:
      - { stepId: c1, operationId: op1 }
      - { stepId: c2, operationId: op2, dependsOn: [c1] }
      - { stepId: c3, operationId: op3, dependsOn: [c2] }
    outputs:
      seenAuth: $inputs.auth
YAML;

    $doc = parseYamlDoc($yaml);
    $syncLeaf = new RecordingLeafExecutor(outputsByStep: ['login' => ['token' => 'async-tok']]);
    $syncPolicy = ExecutionPolicy::default()->withPreflight(false)->withMaxSteps(10);
    $syncResult = Runner::create()->withExecutor($syncLeaf)->withPolicy($syncPolicy)->run($doc, 'parent');

    $asyncLeaf = new RecordingLeafExecutor(outputsByStep: ['login' => ['token' => 'async-tok']]);
    $asyncOutcome = drainAsyncRunner($doc, 'parent', $asyncLeaf, $syncPolicy);

    expect($syncResult->isSucceeded())->toBeTrue()
        ->and($asyncOutcome['status'])->toBe(ExecutionStatus::Succeeded)
        ->and($syncResult->stepsSpent)->toBe(9) // login(1) + call1(1+3) + call2(1+3)
        ->and($asyncOutcome['state']['stepsSpent'])->toBe($syncResult->stepsSpent)
        ->and($asyncOutcome['state']['workflowCallStack'])->toBe(['parent'])
        ->and($asyncLeaf->stepIds())->toBe($syncLeaf->stepIds())
        ->and($asyncLeaf->calls[1]['inputs']['auth'])->toBe('Bearer async-tok');

    // Tight budget (maxSteps: 5) must throw StepBudgetExceededException in BOTH sync and async
    $tightPolicy = ExecutionPolicy::default()->withPreflight(false)->withMaxSteps(5);
    expect(fn () => Runner::create()
        ->withExecutor(new RecordingLeafExecutor(outputsByStep: ['login' => ['token' => 'async-tok']]))
        ->withPolicy($tightPolicy)
        ->run($doc, 'parent'))
        ->toThrow(StepBudgetExceededException::class);

    expect(fn () => drainAsyncRunner(
        $doc,
        'parent',
        new RecordingLeafExecutor(outputsByStep: ['login' => ['token' => 'async-tok']]),
        $tightPolicy,
    ))->toThrow(StepBudgetExceededException::class);

    // Cycle and depth guards also fire in AsyncRunner
    $cycleDoc = parseYamlDoc(<<<'YAML'
arazzo: 1.0.1
info: { title: Async Cycle, version: 1.0.0 }
sourceDescriptions: [{ name: api, url: https://api.example.com/o.yaml, type: openapi }]
workflows:
  - workflowId: wfA
    steps: [{ stepId: loop, workflowId: wfA }]
YAML);
    expect(fn () => drainAsyncRunner(
        $cycleDoc,
        'wfA',
        new RecordingLeafExecutor(),
        ExecutionPolicy::default()->withPreflight(false),
    ))->toThrow(WorkflowCycleException::class);

    expect(fn () => drainAsyncRunner(
        $doc,
        'parent',
        new RecordingLeafExecutor(outputsByStep: ['login' => ['token' => 't']]),
        ExecutionPolicy::default()->withPreflight(false)->withMaxWorkflowDepth(1),
    ))->toThrow(WorkflowDepthExceededException::class);
});

it('propagates parent + child stepsSpent and interpolates parameters in real StepOutcomeHandler + SubWorkflowInvoker', function (): void {
    $childWf = new Workflow('child', null, null, null, [], [
        StepFactory::http('c1', null, new StepFlow(), new StepIo(), 'op1'),
        StepFactory::http('c2', null, new StepFlow(dependsOn: ['c1']), new StepIo(), 'op2'),
    ], [], [], [], []);

    $invokeAction = new SubWorkflowSuccessAction(
        'runChild',
        'child',
        ['auth' => 'Bearer {$inputs.token}'],
        [],
    );
    $s1 = StepFactory::http('s1', null, new StepFlow(onSuccess: [$invokeAction]), new StepIo(), 'opS1');
    $s2 = StepFactory::http('s2', null, new StepFlow(dependsOn: ['s1'], onSuccess: [$invokeAction]), new StepIo(), 'opS2');
    $parentWf = new Workflow('parent', null, null, null, [], [$s1, $s2], [], [], [], []);

    $doc = new ArazzoDocument(
        arazzo: '1.0.1',
        info: new Info('Invoke Integration', null, null, '1.0.0'),
        sourceDescriptions: [],
        workflows: [$parentWf, $childWf],
        components: new Components([], [], [], []),
        specificationExtensions: [],
    );

    $runScenario = function (ExecutionPolicy $policy) use ($doc, $parentWf, $s1, $s2): array {
        $expression = Expression::create();
        $store = new InMemoryExecutionStore();
        $definitions = new InMemoryDefinitionStore();
        $defId = $definitions->save($doc);
        $queue = new SyncQueueDriver();
        $leaf = new RecordingLeafExecutor();

        $wfExecutor = (new ExecutionGraphFactory(
            Document::create(),
            $expression,
            (new RunnerOptions())->withExecutor($leaf)->withPolicy($policy),
        ))->createWorkflowExecutor();

        $invoker = new SubWorkflowInvoker($definitions, $wfExecutor, $expression);
        $handler = new StepOutcomeHandler(
            $store,
            new RunControlFlow(new WorkflowEngine($expression), $queue, policy: $policy),
            $invoker,
            $expression,
        );

        $ctx = new WorkflowContext($defId, ['token' => 'inv-tok'], workflowId: 'parent', executionId: 'e_inv');
        $handler->handle($doc, $parentWf, $s1, $ctx, 'e_inv', true);

        $stateAfterS1 = $store->loadState('e_inv');
        $nextJob = $queue->dispatched[0]['job'];
        assert($nextJob instanceof ExecuteStepJob);
        $handler->handle($doc, $parentWf, $s2, $nextJob->context, 'e_inv', true);

        return [
            'afterS1' => $stateAfterS1,
            'finalState' => $store->loadState('e_inv'),
            'status' => $store->statusOf('e_inv'),
            'leaf' => $leaf,
        ];
    };

    // Parent s1(1) + child(2) = 3; then s2(1) + child(2) = 6 total; no false cycle!
    $ok = $runScenario(ExecutionPolicy::default()->withPreflight(false)->withMaxSteps(10));
    expect($ok['status'])->toBe(ExecutionStatus::Succeeded)
        ->and($ok['afterS1']['stepsSpent'])->toBe(3)
        ->and($ok['afterS1']['workflowCallStack'])->toBe(['parent'])
        ->and($ok['finalState']['stepsSpent'])->toBe(6)
        ->and($ok['finalState']['workflowCallStack'])->toBe(['parent'])
        ->and($ok['leaf']->calls[0]['inputs']['auth'])->toBe('Bearer inv-tok');

    // Tight budget (maxSteps: 5) must throw during s2's child invocation
    expect(fn () => $runScenario(ExecutionPolicy::default()->withPreflight(false)->withMaxSteps(5)))
        ->toThrow(StepBudgetExceededException::class);
});

it('enforces cumulative executionTimeout across nested sub-workflows', function (): void {
    $yaml = <<<'YAML'
arazzo: 1.0.1
info: { title: Nested Timeout, version: 1.0.0 }
sourceDescriptions: [{ name: api, url: https://api.example.com/o.yaml, type: openapi }]
workflows:
  - workflowId: parent
    steps: [{ stepId: callChild, workflowId: child }]
  - workflowId: child
    steps:
      - { stepId: c1, operationId: op1 }
      - { stepId: c2, operationId: op2, dependsOn: [c1] }
      - { stepId: c3, operationId: op3, dependsOn: [c2] }
YAML;

    $clock = new class() implements ClockInterface
    {
        private int $ticks = 0;

        public function now(): DateTimeImmutable
        {
            $this->ticks++;

            return new DateTimeImmutable('@'.(1_700_000_000 + $this->ticks));
        }
    };

    expect(fn () => Runner::create()
        ->withExecutor(new RecordingLeafExecutor())
        ->withClock($clock)
        ->withPolicy(ExecutionPolicy::default()->withPreflight(false)->withExecutionTimeout(2.5))
        ->run(parseYamlDoc($yaml), 'parent'))
        ->toThrow(ExecutionTimeoutException::class);
});

it('blocks child execution with zero leaked leaf calls when parent step budget is already exhausted', function (): void {
    $yaml = <<<'YAML'
arazzo: 1.0.1
info: { title: Pre-invocation Guard, version: 1.0.0 }
sourceDescriptions: [{ name: api, url: https://api.example.com/o.yaml, type: openapi }]
workflows:
  - workflowId: parent
    steps:
      - { stepId: p1, operationId: opP1 }
      - { stepId: p2, operationId: opP2, dependsOn: [p1] }
      - { stepId: callChild, workflowId: child, dependsOn: [p2] }
  - workflowId: child
    steps:
      - { stepId: c1, operationId: opC1 }
YAML;

    $leaf = new RecordingLeafExecutor();
    expect(fn () => Runner::create()
        ->withExecutor($leaf)
        ->withPolicy(ExecutionPolicy::default()->withPreflight(false)->withMaxSteps(2))
        ->run(parseYamlDoc($yaml), 'parent'))
        ->toThrow(StepBudgetExceededException::class);

    expect($leaf->stepIds())->toBe(['p1', 'p2']);
});

it('validates interpolated sub-workflow parameters against child JSON Schema when preflight is enabled', function (): void {
    $yaml = <<<'YAML'
arazzo: 1.0.1
info: { title: Child Preflight Schema, version: 1.0.0 }
sourceDescriptions: [{ name: api, url: https://api.example.com/o.yaml, type: openapi }]
workflows:
  - workflowId: parent
    steps:
      - { stepId: login, operationId: opLogin }
      - stepId: callChild
        workflowId: child
        dependsOn: [login]
        parameters:
          - name: authorization
            in: header
            value: "Bearer {$steps.login.outputs.token}"
  - workflowId: child
    inputs:
      type: object
      required: [authorization]
      properties:
        authorization:
          type: string
          pattern: "^Bearer tok-"
    steps:
      - { stepId: work, operationId: opWork }
YAML;

    $doc = parseYamlDoc($yaml);

    // Valid interpolated token passes child JSON Schema preflight
    $okLeaf = new RecordingLeafExecutor(outputsByStep: ['login' => ['token' => 'tok-valid']]);
    $ok = Runner::create()->withExecutor($okLeaf)->run($doc, 'parent');
    expect($ok->isSucceeded())->toBeTrue()
        ->and($okLeaf->calls[1]['inputs']['authorization'])->toBe('Bearer tok-valid');

    // Invalid interpolated token is rejected by child preflight before child leaf runs
    $badLeaf = new RecordingLeafExecutor(outputsByStep: ['login' => ['token' => 'bad-prefix']]);
    expect(fn () => Runner::create()->withExecutor($badLeaf)->run($doc, 'parent'))
        ->toThrow(PreflightFailureException::class);
    expect($badLeaf->stepIds())->toBe(['login']);
});

it('interpolates document-scoped $sourceDescriptions and $workflows expressions in sub-workflow and goto parameters', function (): void {
    $yaml = <<<'YAML'
arazzo: 1.0.1
info: { title: Document Scoped Interpolation, version: 1.0.0 }
sourceDescriptions:
  - name: api
    url: https://api.example.com/openapi.yaml
    type: openapi
workflows:
  - workflowId: setup
    steps:
      - { stepId: init, operationId: opInit }
    outputs:
      seed: $steps.init.outputs.seed
  - workflowId: target
    dependsOn: [setup]
    steps:
      - stepId: callChild
        workflowId: child
        parameters:
          - name: targetUrl
            in: query
            value: "{$sourceDescriptions.api.url}?seed={$workflows.setup.outputs.seed}"
        onSuccess:
          - name: handoff
            type: goto
            workflowId: finalWf
            parameters:
              - name: summary
                in: query
                value: "from={$sourceDescriptions.api.url};child={$steps.callChild.outputs.echoed}"
  - workflowId: child
    steps:
      - { stepId: work, operationId: opWork }
    outputs:
      echoed: $inputs.targetUrl
  - workflowId: finalWf
    steps:
      - { stepId: finish, operationId: opFinish }
    outputs:
      summary: $inputs.summary
YAML;

    $leaf = new RecordingLeafExecutor(outputsByStep: ['init' => ['seed' => 's42']]);
    $result = Runner::create()
        ->withExecutor($leaf)
        ->withPolicy(ExecutionPolicy::default()->withPreflight(false))
        ->run(parseYamlDoc($yaml), 'target');

    expect($result->isSucceeded())->toBeTrue()
        ->and($result->stepsSpent)->toBe(4) // init + work + callChild + finish
        ->and($result->outputs['summary'])->toBe('from=https://api.example.com/openapi.yaml;child=https://api.example.com/openapi.yaml?seed=s42');
});

it('retries a failing sub-workflow step in AsyncRunner and recovers cleanly with exact stepsSpent', function (): void {
    $yaml = <<<'YAML'
arazzo: 1.0.1
info: { title: Async SubWorkflow Retry, version: 1.0.0 }
sourceDescriptions: [{ name: api, url: https://api.example.com/o.yaml, type: openapi }]
workflows:
  - workflowId: parent
    steps:
      - stepId: callChild
        workflowId: child
        onFailure:
          - name: retryChild
            type: retry
            retryLimit: 2
            retryAfter: 0
  - workflowId: child
    steps:
      - { stepId: c1, operationId: op1 }
      - { stepId: c2, operationId: op2, dependsOn: [c1] }
YAML;

    $leaf = new RecordingLeafExecutor(failOnAttempts: ['c2' => [1]]);
    $outcome = drainAsyncRunner(
        parseYamlDoc($yaml),
        'parent',
        $leaf,
        ExecutionPolicy::default()->withPreflight(false)->withMaxSteps(6),
    );

    expect($outcome['status'])->toBe(ExecutionStatus::Succeeded)
        ->and($leaf->stepIds())->toBe(['c1', 'c2', 'c1', 'c2'])
        ->and($outcome['state']['stepsSpent'])->toBe(6);
});
