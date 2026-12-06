<?php

declare(strict_types=1);

namespace Alama\Arazzo\Tests\Execution;

use Alama\Arazzo\Contracts\Interfaces\OperationExecutorPluginInterface;
use Alama\Arazzo\Contracts\Spec\ArazzoDocument;
use Alama\Arazzo\Contracts\Spec\Components;
use Alama\Arazzo\Contracts\Spec\Enum\ExecutionStatus;
use Alama\Arazzo\Contracts\Spec\Enum\ExpressionType;
use Alama\Arazzo\Contracts\Spec\Enum\ParameterIn;
use Alama\Arazzo\Contracts\Spec\Expression as SpecExpression;
use Alama\Arazzo\Contracts\Spec\Info;
use Alama\Arazzo\Contracts\Spec\Parameter;
use Alama\Arazzo\Contracts\Spec\Selector;
use Alama\Arazzo\Contracts\Spec\Step;
use Alama\Arazzo\Contracts\Spec\StepExecutionOutcome;
use Alama\Arazzo\Contracts\Spec\StepFactory;
use Alama\Arazzo\Contracts\Spec\StepFlow;
use Alama\Arazzo\Contracts\Spec\StepIo;
use Alama\Arazzo\Contracts\Spec\StepTarget;
use Alama\Arazzo\Contracts\Spec\Workflow;
use Alama\Arazzo\Contracts\State\WorkflowContext;
use Alama\Arazzo\Engine\Exceptions\ExecutionException;
use Alama\Arazzo\Expression\Expression;
use Alama\Arazzo\Runner\Data\WorkflowExecutionResult;
use Alama\Arazzo\Runner\Exceptions\StepBudgetExceededException;
use Alama\Arazzo\Runner\Exceptions\WorkflowCycleException;
use Alama\Arazzo\Runner\Exceptions\WorkflowDepthExceededException;
use Alama\Arazzo\Runner\Execution\SubWorkflowStepExecutor;
use Alama\Arazzo\Runner\Policy\ExecutionPolicy;
use Alama\Arazzo\Runner\Runner;
use Alama\Arazzo\Runner\Sync\WorkflowExecutor;
use Alama\Arazzo\Tests\Support\Fx;
use Mockery;

function nestedExecutorDocument(): ArazzoDocument
{
    $fetchUser = Fx::wf('fetch-user', [
        Fx::step('load', 'load-op', outputs: ['name' => new SpecExpression('{$response.body#/name}')]),
    ], inputs: ['type' => 'object', 'properties' => ['userId' => []]]);

    $main = Fx::wf('main', [
        StepFactory::workflow(
            'enrich',
            null,
            new StepFlow(),
            new StepIo(
                parameters: [new Parameter('userId', ParameterIn::Query, new SpecExpression('{$inputs.uid}'))],
                outputs: ['userName' => new SpecExpression('{$steps.enrich.outputs.name}')],
            ),
            'fetch-user',
        ),
    ]);

    return new ArazzoDocument(
        arazzo: '1.0.1',
        info: new Info('T', null, null, '1'),
        sourceDescriptions: [],
        workflows: [$main, $fetchUser],
        components: new Components([], [], [], []),
        specificationExtensions: [],
    );
}

it('supports steps targeting a workflowId and not plain operation steps', function (): void {
    $executor = new SubWorkflowStepExecutor(
        Mockery::mock(WorkflowExecutor::class),
        Expression::make(),
    );

    $document = nestedExecutorDocument();

    expect($executor->supports($document->firstWorkflow()->firstStep(), $document))->toBeTrue()
        ->and($executor->supports(Fx::step('plain', 'op'), $document))->toBeFalse()
        ->and($executor->supports(new Step(
            'async', null, new StepTarget(action: 'send', channelPath: 'https://broker/x'), new StepFlow(), new StepIo(),
        ), $document))->toBeFalse();
});

it('executes the child workflow and surfaces its outputs as step outputs', function (): void {
    $captured = [];
    $childExecutor = Mockery::mock(WorkflowExecutor::class);
    $childExecutor->shouldReceive('policy')->andReturn(ExecutionPolicy::default());
    $childExecutor->shouldReceive('execute')
        ->once()
        ->withArgs(function (Workflow $target, ArazzoDocument $doc, array $bound, WorkflowContext $child) use (&$captured) {
            $captured = ['workflowId' => $target->workflowId, 'bound' => $bound, 'parentId' => $child->parentRunId];

            return true;
        })
        ->andReturn(new WorkflowExecutionResult('fetch-user', ExecutionStatus::Succeeded, ['name' => 'user-42'], [], stepsSpent: 2));

    $executor = new SubWorkflowStepExecutor($childExecutor, Expression::make());

    $document = nestedExecutorDocument();
    $step = $document->firstWorkflow()->firstStep();
    $context = new WorkflowContext('def_1', ['uid' => 42], [], [], 'wf_1', 'exec_1');

    $outcome = $executor->execute($step, $context, $document, 'exec_1');

    expect($outcome->suspended)->toBeFalse()
        ->and($outcome->statusCode)->toBe(200)
        ->and($outcome->outputs)->toBe(['name' => 'user-42'])
        ->and($outcome->inputs)->toBe(['userId' => 42])
        ->and($outcome->stepsSpent)->toBe(2)
        ->and($outcome->request['url'] ?? '')->toBe('#workflows/fetch-user')
        ->and($captured['workflowId'])->toBe('fetch-user')
        ->and($captured['bound'])->toBe(['userId' => 42])
        ->and($captured['parentId'])->toBe('exec_1');
});

it('throws a typed error when the target workflow does not exist', function (): void {
    $executor = new SubWorkflowStepExecutor(Mockery::mock(WorkflowExecutor::class), Expression::make());

    $document = nestedExecutorDocument();
    $orphan = StepFactory::workflow('ghost', null, new StepFlow(), new StepIo(), 'missing-wf');

    $executor->execute($orphan, new WorkflowContext('def_1'), $document, 'exec_1');
})->throws(ExecutionException::class, "Sub-workflow 'missing-wf' not found");

it('propagates child workflow failure on the step outcome', function (): void {
    $childExecutor = Mockery::mock(WorkflowExecutor::class);
    $childExecutor->shouldReceive('policy')->andReturn(ExecutionPolicy::default());
    $childExecutor->shouldReceive('execute')
        ->once()
        ->andReturn(new WorkflowExecutionResult('fetch-user', ExecutionStatus::Failed, [], [], stepsSpent: 1));

    $executor = new SubWorkflowStepExecutor($childExecutor, Expression::make());

    $document = nestedExecutorDocument();
    $step = $document->firstWorkflow()->firstStep();
    $context = new WorkflowContext('def_1', ['uid' => 42], [], [], 'wf_1', 'exec_1');

    $outcome = $executor->execute($step, $context, $document, 'exec_1');

    expect($outcome->suspended)->toBeFalse()
        ->and($outcome->statusCode)->toBe(500)
        ->and($outcome->failureCategory)->toBe('subworkflow')
        ->and($outcome->stepsSpent)->toBe(1);
});

function recordingSubWorkflowStub(?string $failStep = null): OperationExecutorPluginInterface
{
    return new class($failStep) implements OperationExecutorPluginInterface
    {
        public int $calls = 0;

        /** @var list<string> */
        public array $executedSteps = [];

        public function __construct(private readonly ?string $failStep) {}

        public function protocol(): string
        {
            return 'subworkflow-test-stub';
        }

        public function isFallback(): bool
        {
            return false;
        }

        public function supports(Step $step, ArazzoDocument $document): bool
        {
            return !$step->isSubWorkflow();
        }

        public function preflight(Step $step, ArazzoDocument $document): void {}

        public function execute(Step $step, WorkflowContext $context, ArazzoDocument $document, string $executionId): StepExecutionOutcome
        {
            $this->calls++;
            $this->executedSteps[] = $step->stepId;

            if ($step->stepId === $this->failStep) {
                return StepExecutionOutcome::resolved(500, [], ['error' => 'boom'], failureCategory: 'http');
            }

            return StepExecutionOutcome::resolved(200, ['step' => $step->stepId, 'inputs' => $context->getInputs()], ['ok' => true]);
        }
    };
}

it('it_throws_on_cyclic_and_too_deep_sub_workflows', function (): void {
    // 1. Direct cycle: wfA -> wfA
    $selfCycle = Fx::doc([
        Fx::wf('wfA', [StepFactory::workflow('loop', null, new StepFlow(), new StepIo(), 'wfA')]),
    ]);
    expect(fn () => Runner::make()->withExecutor(recordingSubWorkflowStub())->run($selfCycle, 'wfA'))
        ->toThrow(WorkflowCycleException::class);

    // 2. Indirect cycle: wfA -> wfB -> wfA
    $indirectCycle = Fx::doc([
        Fx::wf('wfA', [StepFactory::workflow('toB', null, new StepFlow(), new StepIo(), 'wfB')]),
        Fx::wf('wfB', [StepFactory::workflow('toA', null, new StepFlow(), new StepIo(), 'wfA')]),
    ]);
    expect(fn () => Runner::make()->withExecutor(recordingSubWorkflowStub())->run($indirectCycle, 'wfA'))
        ->toThrow(WorkflowCycleException::class);

    // 3. Direct SubWorkflowStepExecutor call with empty callStack falls back to workflowId
    $directExecutor = Mockery::mock(WorkflowExecutor::class);
    $directExecutor->shouldReceive('policy')->andReturn(ExecutionPolicy::default());
    $sub = new SubWorkflowStepExecutor($directExecutor, Expression::make());
    expect(fn () => $sub->execute(
        $selfCycle->firstWorkflow()->firstStep(),
        new WorkflowContext('def', [], workflowId: 'wfA', executionId: 'e1'),
        $selfCycle,
        'e1',
    ))->toThrow(WorkflowCycleException::class);

    // 4. Excessive workflow depth: wfA -> wfB -> wfC under maxWorkflowDepth: 2
    $deepDoc = Fx::doc([
        Fx::wf('wfA', [StepFactory::workflow('toB', null, new StepFlow(), new StepIo(), 'wfB')]),
        Fx::wf('wfB', [StepFactory::workflow('toC', null, new StepFlow(), new StepIo(), 'wfC')]),
        Fx::wf('wfC', [Fx::step('leaf', 'opLeaf')]),
    ]);
    expect(fn () => Runner::make()
        ->withExecutor(recordingSubWorkflowStub())
        ->run($deepDoc, 'wfA', [], ExecutionPolicy::default()->withMaxWorkflowDepth(2)))
        ->toThrow(WorkflowDepthExceededException::class);

    // maxWorkflowDepth: 1 forbids any sub-workflow from root
    expect(fn () => Runner::make()
        ->withExecutor(recordingSubWorkflowStub())
        ->run($deepDoc, 'wfA', [], ExecutionPolicy::default()->withMaxWorkflowDepth(1)))
        ->toThrow(WorkflowDepthExceededException::class);

    // maxWorkflowDepth: 3 permits wfA -> wfB -> wfC (3 stack frames)
    $okDeep = Runner::make()
        ->withExecutor(recordingSubWorkflowStub())
        ->run($deepDoc, 'wfA', [], ExecutionPolicy::default()->withMaxWorkflowDepth(3));
    expect($okDeep->isSucceeded())->toBeTrue()
        ->and($okDeep->stepsSpent)->toBe(3)
        ->and($okDeep->workflowCallStack)->toBe(['wfA']);

    // 5. Sequential sibling calls to the same child workflow are NOT a cycle
    $siblingDoc = Fx::doc([
        Fx::wf('parent', [
            StepFactory::workflow('first', null, new StepFlow(), new StepIo(), 'child'),
            StepFactory::workflow('second', null, new StepFlow(dependsOn: ['first']), new StepIo(), 'child'),
        ]),
        Fx::wf('child', [Fx::step('c1', 'op1')]),
    ]);
    $siblingResult = Runner::make()
        ->withExecutor(recordingSubWorkflowStub())
        ->run($siblingDoc, 'parent', [], ExecutionPolicy::default()->withMaxWorkflowDepth(2));
    expect($siblingResult->isSucceeded())->toBeTrue()
        ->and($siblingResult->stepsSpent)->toBe(4)
        ->and($siblingResult->workflowCallStack)->toBe(['parent']);
});

it('it_propagates_child_steps_spent_to_parent_budget', function (): void {
    $threeStepChild = Fx::wf('child', [
        StepFactory::http('c1', null, new StepFlow(), new StepIo(), 'op1'),
        StepFactory::http('c2', null, new StepFlow(dependsOn: ['c1']), new StepIo(), 'op2'),
        StepFactory::http('c3', null, new StepFlow(dependsOn: ['c2']), new StepIo(), 'op3'),
    ]);

    // 1. Parent with maxSteps: 5 invoking a 3-step child twice throws StepBudgetExceededException
    $doubleCallDoc = Fx::doc([
        Fx::wf('parent', [
            StepFactory::workflow('call1', null, new StepFlow(), new StepIo(), 'child'),
            StepFactory::workflow('call2', null, new StepFlow(dependsOn: ['call1']), new StepIo(), 'child'),
        ]),
        $threeStepChild,
    ]);

    expect(fn () => Runner::make()
        ->withExecutor(recordingSubWorkflowStub())
        ->run($doubleCallDoc, 'parent', [], ExecutionPolicy::default()->withMaxSteps(5)))
        ->toThrow(StepBudgetExceededException::class);

    // 2. Exact-fit budget: 1 parent step + 3 child steps = 4 total steps
    $singleCallDoc = Fx::doc([
        Fx::wf('parent', [
            StepFactory::workflow('call1', null, new StepFlow(), new StepIo(), 'child'),
        ]),
        $threeStepChild,
    ]);

    $exactResult = Runner::make()
        ->withExecutor(recordingSubWorkflowStub())
        ->run($singleCallDoc, 'parent', [], ExecutionPolicy::default()->withMaxSteps(4));
    expect($exactResult->isSucceeded())->toBeTrue()
        ->and($exactResult->stepsSpent)->toBe(4);

    // 3. Pre-invocation guard: already-exhausted parent never invokes child HTTP steps
    $preGuardStub = recordingSubWorkflowStub();
    $preGuardDoc = Fx::doc([
        Fx::wf('parent', [
            Fx::step('p1', 'opP1'),
            StepFactory::workflow('call1', null, new StepFlow(dependsOn: ['p1']), new StepIo(), 'child'),
        ]),
        $threeStepChild,
    ]);

    expect(fn () => Runner::make()
        ->withExecutor($preGuardStub)
        ->run($preGuardDoc, 'parent', [], ExecutionPolicy::default()->withMaxSteps(1)))
        ->toThrow(StepBudgetExceededException::class);
    expect($preGuardStub->executedSteps)->toBe(['p1']);

    // 4. Failed child workflow still propagates its spent steps back to the parent
    $failedChildResult = Runner::make()
        ->withExecutor(recordingSubWorkflowStub('c2'))
        ->run($singleCallDoc, 'parent', [], ExecutionPolicy::default()->withMaxSteps(10));
    expect($failedChildResult->status)->toBe(ExecutionStatus::Failed)
        ->and($failedChildResult->stepsSpent)->toBe(3); // c1 + c2 + parent call1
});

it('it_interpolates_embedded_expressions_in_sub_workflow_parameters', function (): void {
    $captured = [];
    $childExecutor = Mockery::mock(WorkflowExecutor::class);
    $childExecutor->shouldReceive('policy')->andReturn(ExecutionPolicy::default());
    $childExecutor->shouldReceive('execute')
        ->once()
        ->withArgs(function (Workflow $target, ArazzoDocument $doc, array $bound) use (&$captured): bool {
            $captured = $bound;

            return true;
        })
        ->andReturn(new WorkflowExecutionResult('target-wf', ExecutionStatus::Succeeded, ['ok' => true], [], stepsSpent: 1));

    $step = StepFactory::workflow(
        'call-child',
        null,
        new StepFlow(),
        new StepIo(parameters: [
            new Parameter('authorization', ParameterIn::Header, 'Bearer {$steps.login.outputs.token}'),
            new Parameter('altSyntax', ParameterIn::Query, 'tok-${steps.login.outputs.token}'),
            new Parameter('bare', ParameterIn::Query, '$inputs.uid'),
            new Parameter('expr', ParameterIn::Query, new SpecExpression('{$inputs.uid}')),
            new Parameter('sel', ParameterIn::Query, new Selector(null, '$.role', ExpressionType::JsonPath)),
            new Parameter('plain', ParameterIn::Query, 7),
        ]),
        'target-wf',
    );
    $doc = Fx::doc([
        Fx::wf('main', [$step]),
        Fx::wf('target-wf', []),
    ]);

    $context = (new WorkflowContext('def', ['uid' => 'u-42'], [], [], 'main', 'exec_1'))
        ->withStepOutput('login', 'token', 'secret-123')
        ->withStepResponse('call-child', ['body' => ['role' => 'admin']]);

    $executor = new SubWorkflowStepExecutor($childExecutor, Expression::make());
    $outcome = $executor->execute($step, $context, $doc, 'exec_1');

    expect($captured)->toBe([
        'authorization' => 'Bearer secret-123',
        'altSyntax' => 'tok-secret-123',
        'bare' => 'u-42',
        'expr' => 'u-42',
        'sel' => 'admin',
        'plain' => 7,
    ])->and($outcome->inputs)->toBe($captured);
});
