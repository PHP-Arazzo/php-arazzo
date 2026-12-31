<?php

declare(strict_types=1);

namespace Alama\Arazzo\Runner\Tests\Preflight;

use Alama\Arazzo\Contracts\Interfaces\OperationExecutorPluginInterface;
use Alama\Arazzo\Contracts\Spec\Action\FailureAction;
use Alama\Arazzo\Contracts\Spec\Action\FailureGotoAction;
use Alama\Arazzo\Contracts\Spec\Action\RetryAction;
use Alama\Arazzo\Contracts\Spec\Action\SubWorkflowFailureAction;
use Alama\Arazzo\Contracts\Spec\Action\SubWorkflowSuccessAction;
use Alama\Arazzo\Contracts\Spec\Action\SuccessAction;
use Alama\Arazzo\Contracts\Spec\Action\SuccessEndAction;
use Alama\Arazzo\Contracts\Spec\Action\SuccessGotoAction;
use Alama\Arazzo\Contracts\Spec\ArazzoDocument;
use Alama\Arazzo\Contracts\Spec\Components;
use Alama\Arazzo\Contracts\Spec\Enum\ExecutionStatus;
use Alama\Arazzo\Contracts\Spec\Enum\RpcProtocol;
use Alama\Arazzo\Contracts\Spec\Info;
use Alama\Arazzo\Contracts\Spec\Reusable;
use Alama\Arazzo\Contracts\Spec\Step;
use Alama\Arazzo\Contracts\Spec\StepExecutionOutcome;
use Alama\Arazzo\Contracts\Spec\StepFlow;
use Alama\Arazzo\Contracts\Spec\StepIo;
use Alama\Arazzo\Contracts\Spec\StepTarget;
use Alama\Arazzo\Contracts\Spec\Workflow;
use Alama\Arazzo\Contracts\State\WorkflowContext;
use Alama\Arazzo\Runner\AsyncRunner;
use Alama\Arazzo\Runner\Exceptions\PreflightFailureException;
use Alama\Arazzo\Runner\Preflight\Preflight;
use Alama\Arazzo\Runner\Registries\OperationExecutorRegistry;
use Alama\Arazzo\Runner\Runner;

function makeWsdlTestExecutor(): OperationExecutorPluginInterface
{
    return new class() implements OperationExecutorPluginInterface
    {
        public function protocol(): string
        {
            return 'soap';
        }

        public function isFallback(): bool
        {
            return false;
        }

        public function supports(Step $step, ArazzoDocument $document): bool
        {
            return $step->target->isWsdl();
        }

        public function preflight(Step $step, ArazzoDocument $document): void {}

        public function execute(Step $step, WorkflowContext $context, ArazzoDocument $document, string $executionId): StepExecutionOutcome
        {
            return StepExecutionOutcome::resolved(200, [], ['ok' => true]);
        }
    };
}

function makeSubWorkflowTestExecutor(): OperationExecutorPluginInterface
{
    return new class() implements OperationExecutorPluginInterface
    {
        public function protocol(): string
        {
            return 'workflow';
        }

        public function isFallback(): bool
        {
            return false;
        }

        public function supports(Step $step, ArazzoDocument $document): bool
        {
            return $step->target->isWorkflow();
        }

        public function preflight(Step $step, ArazzoDocument $document): void {}

        public function execute(Step $step, WorkflowContext $context, ArazzoDocument $document, string $executionId): StepExecutionOutcome
        {
            return StepExecutionOutcome::resolved(200, [], []);
        }
    };
}

/**
 * @param  list<Workflow>  $workflows
 */
function makeScopingDoc(array $workflows, ?Components $components = null): ArazzoDocument
{
    return new ArazzoDocument(
        arazzo: '1.1.0',
        info: new Info('Scoping Test', null, null, '1.0.0'),
        sourceDescriptions: [],
        workflows: $workflows,
        components: $components ?? new Components([], [], [], []),
        specificationExtensions: [],
    );
}

/**
 * @param  list<string>  $dependsOn
 * @param  list<Step>  $steps
 * @param  list<SuccessAction|Reusable>  $successActions
 * @param  list<FailureAction|Reusable>  $failureActions
 */
function makeScopingWorkflow(
    string $workflowId,
    array $steps,
    array $dependsOn = [],
    array $successActions = [],
    array $failureActions = [],
): Workflow {
    return new Workflow(
        workflowId: $workflowId,
        summary: null,
        description: null,
        inputs: null,
        dependsOn: $dependsOn,
        steps: $steps,
        successActions: $successActions,
        failureActions: $failureActions,
        outputs: [],
        parameters: [],
    );
}

function makeValidWsdlStep(string $stepId = 'validStep'): Step
{
    return new Step($stepId, null, StepTarget::wsdl('ValidOp'), new StepFlow(), new StepIo());
}

function makeBrokenRpcStep(string $stepId = 'brokenStep'): Step
{
    return new Step(
        $stepId,
        null,
        StepTarget::rpc('$sourceDescriptions.calc.Svc/Broken', RpcProtocol::Twirp),
        new StepFlow(),
        new StepIo(),
    );
}

it('scopes preflight to target and reachable workflows when running sync and async', function (): void {
    $workflowA = makeScopingWorkflow('workflowA', [makeValidWsdlStep()]);
    $workflowB = makeScopingWorkflow('workflowB', [makeBrokenRpcStep()]);
    $doc = makeScopingDoc([$workflowA, $workflowB]);

    $runner = Runner::make()->withExecutor(makeWsdlTestExecutor());
    $result = $runner->run($doc, 'workflowA');

    expect($result->status)->toBe(ExecutionStatus::Succeeded)
        ->and($runner->preflight($doc, 'workflowA')->isValid())->toBeTrue()
        ->and($runner->preflight($doc)->isValid())->toBeFalse()
        ->and($runner->preflight($doc)->errors[0]->path)->toBe('/workflows/workflowB/steps/brokenStep');

    $asyncRunner = AsyncRunner::make()->withExecutor(makeWsdlTestExecutor());
    expect($asyncRunner->start($doc, 'workflowA'))->toBeString();
});

it('validates reachable subworkflows via step workflowId', function (): void {
    $workflowA = makeScopingWorkflow('workflowA', [
        new Step('callB', null, StepTarget::workflow('workflowB'), new StepFlow(), new StepIo()),
    ]);
    $workflowB = makeScopingWorkflow('workflowB', [makeBrokenRpcStep('bStep')]);
    $doc = makeScopingDoc([$workflowA, $workflowB]);

    $registry = OperationExecutorRegistry::make();
    $registry->register(makeWsdlTestExecutor());
    $registry->register(makeSubWorkflowTestExecutor());
    $preflight = new Preflight($registry);

    $result = $preflight->validateWorkflow($doc, $workflowA);
    expect($result->isValid())->toBeFalse()
        ->and($result->errors)->toHaveCount(1)
        ->and($result->errors[0]->code)->toBe('preflight.no_executor')
        ->and($result->errors[0]->path)->toBe('/workflows/workflowB/steps/bStep');
});

it('validates reachable workflows via workflow and step dependsOn forms including dotted ids', function (): void {
    $workflowA = makeScopingWorkflow(
        'workflowA',
        [
            new Step(
                'aStep',
                null,
                StepTarget::wsdl('ValidOp'),
                new StepFlow(dependsOn: ['$workflows.workflowC.steps.cStep', '$workflows.org.order.steps.s1', '$workflows.']),
                new StepIo(),
            ),
        ],
        dependsOn: ['$workflows.workflowB'],
    );
    $workflowB = makeScopingWorkflow('workflowB', [makeBrokenRpcStep('bStep')]);
    $workflowC = makeScopingWorkflow('workflowC', [makeBrokenRpcStep('cStep')]);
    $dottedWorkflow = makeScopingWorkflow('org.order', [makeBrokenRpcStep('dStep')]);
    $doc = makeScopingDoc([$workflowA, $workflowB, $workflowC, $dottedWorkflow]);

    $registry = OperationExecutorRegistry::make();
    $registry->register(makeWsdlTestExecutor());
    $preflight = new Preflight($registry);

    $result = $preflight->validateWorkflow($doc, $workflowA);
    $paths = array_map(static fn ($e): string => $e->path, $result->errors);

    expect($result->isValid())->toBeFalse()
        ->and($result->errors)->toHaveCount(3)
        ->and($paths)->toContain('/workflows/workflowB/steps/bStep')
        ->and($paths)->toContain('/workflows/workflowC/steps/cStep')
        ->and($paths)->toContain('/workflows/org.order/steps/dStep');
});

it('validates reachable workflows via direct and reusable goto, invoke, and retry actions', function (): void {
    $components = new Components(
        successActions: [
            'gotoBroken' => new SuccessGotoAction('reusableGoB', null, 'workflowB', []),
        ],
        failureActions: [
            'retryBroken' => new RetryAction('reusableRetryC', null, 1, null, 'workflowC', []),
        ],
    );

    $stepWithActions = new Step(
        's1',
        null,
        StepTarget::wsdl('ValidOp'),
        new StepFlow(
            onSuccess: [
                new SuccessGotoAction('localStepOnly', 's1', null, []),
                new SuccessEndAction('endOk', []),
                new Reusable('$components.successActions.gotoBroken'),
            ],
            onFailure: [
                new FailureGotoAction('goD', null, 'workflowD', []),
                new Reusable('$components.failureActions.retryBroken'),
            ],
        ),
        new StepIo(),
    );
    $workflowA = makeScopingWorkflow(
        'workflowA',
        [$stepWithActions],
        successActions: [new SubWorkflowSuccessAction('invokeE', 'workflowE', [], [])],
        failureActions: [new SubWorkflowFailureAction('invokeF', 'workflowF', [], [])],
    );
    $workflowB = makeScopingWorkflow('workflowB', [makeBrokenRpcStep('bStep')]);
    $workflowC = makeScopingWorkflow('workflowC', [makeBrokenRpcStep('cStep')]);
    $workflowD = makeScopingWorkflow('workflowD', [makeBrokenRpcStep('dStep')]);
    $workflowE = makeScopingWorkflow('workflowE', [makeBrokenRpcStep('eStep')]);
    $workflowF = makeScopingWorkflow('workflowF', [makeBrokenRpcStep('fStep')]);
    $doc = makeScopingDoc([$workflowA, $workflowB, $workflowC, $workflowD, $workflowE, $workflowF], $components);

    $registry = OperationExecutorRegistry::make();
    $registry->register(makeWsdlTestExecutor());
    $preflight = new Preflight($registry);

    $result = $preflight->validateWorkflow($doc, $workflowA);
    $paths = array_map(static fn ($e): string => $e->path, $result->errors);

    expect($result->isValid())->toBeFalse()
        ->and($result->errors)->toHaveCount(5)
        ->and($paths)->toContain('/workflows/workflowB/steps/bStep')
        ->and($paths)->toContain('/workflows/workflowC/steps/cStep')
        ->and($paths)->toContain('/workflows/workflowD/steps/dStep')
        ->and($paths)->toContain('/workflows/workflowE/steps/eStep')
        ->and($paths)->toContain('/workflows/workflowF/steps/fStep');
});

it('fails Runner::run end-to-end on reachable broken workflow with cycles and skips unknown workflow ids', function (): void {
    $stepA = new Step(
        'aStep',
        null,
        StepTarget::wsdl('ValidOp'),
        new StepFlow(onSuccess: [new SuccessGotoAction('toB', null, 'workflowB', [])]),
        new StepIo(),
    );
    $stepB = new Step(
        'bStep',
        null,
        StepTarget::rpc('$sourceDescriptions.calc.Svc/Broken', RpcProtocol::Twirp),
        new StepFlow(onSuccess: [new SuccessGotoAction('toA', null, 'workflowA', [])]),
        new StepIo(),
    );
    $workflowA = makeScopingWorkflow('workflowA', [$stepA], dependsOn: ['workflowA', 'nonExistentWorkflow']);
    $workflowB = makeScopingWorkflow('workflowB', [$stepB], dependsOn: ['workflowA']);
    $doc = makeScopingDoc([$workflowA, $workflowB]);

    $runner = Runner::make()->withExecutor(makeWsdlTestExecutor());

    try {
        $runner->run($doc, 'workflowA');
        $this->fail('expected PreflightFailureException');
    } catch (PreflightFailureException $e) {
        expect($e->result->errors)->toHaveCount(1)
            ->and($e->result->errors[0]->code)->toBe('preflight.no_executor')
            ->and($e->result->errors[0]->path)->toBe('/workflows/workflowB/steps/bStep');
    }
});

it('still reports errors from all workflows for document-wide validate()', function (): void {
    $workflowA = makeScopingWorkflow('workflowA', [makeBrokenRpcStep('aBroken')]);
    $workflowB = makeScopingWorkflow('workflowB', [makeBrokenRpcStep('bBroken')]);
    $doc = makeScopingDoc([$workflowA, $workflowB]);

    $preflight = new Preflight(OperationExecutorRegistry::make());

    $result = $preflight->validate($doc);
    $paths = array_map(static fn ($e): string => $e->path, $result->errors);

    expect($result->isValid())->toBeFalse()
        ->and($result->errors)->toHaveCount(2)
        ->and($paths)->toContain('/workflows/workflowA/steps/aBroken')
        ->and($paths)->toContain('/workflows/workflowB/steps/bBroken');
});
