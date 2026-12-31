<?php

declare(strict_types=1);

namespace Alama\Arazzo\Runner\Tests\Preflight;

use Alama\Arazzo\Contracts\Interfaces\OperationExecutorPluginInterface;
use Alama\Arazzo\Contracts\Spec\Action\FailureGotoAction;
use Alama\Arazzo\Contracts\Spec\Action\SubWorkflowSuccessAction;
use Alama\Arazzo\Contracts\Spec\Action\SuccessGotoAction;
use Alama\Arazzo\Contracts\Spec\ArazzoDocument;
use Alama\Arazzo\Contracts\Spec\Components;
use Alama\Arazzo\Contracts\Spec\Enum\ExecutionStatus;
use Alama\Arazzo\Contracts\Spec\Enum\RpcProtocol;
use Alama\Arazzo\Contracts\Spec\Info;
use Alama\Arazzo\Contracts\Spec\Step;
use Alama\Arazzo\Contracts\Spec\StepExecutionOutcome;
use Alama\Arazzo\Contracts\Spec\StepFlow;
use Alama\Arazzo\Contracts\Spec\StepIo;
use Alama\Arazzo\Contracts\Spec\StepTarget;
use Alama\Arazzo\Contracts\Spec\Workflow;
use Alama\Arazzo\Contracts\State\WorkflowContext;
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

function makeScopingDoc(array $workflows): ArazzoDocument
{
    return new ArazzoDocument(
        arazzo: '1.1.0',
        info: new Info('Scoping Test', null, null, '1.0.0'),
        sourceDescriptions: [],
        workflows: $workflows,
        components: new Components([], [], [], []),
        specificationExtensions: [],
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

it('scopes preflight to target and reachable workflows when running a single workflow', function (): void {
    $workflowA = new Workflow('workflowA', null, null, null, [], [makeValidWsdlStep()], [], [], [], []);
    $workflowB = new Workflow('workflowB', null, null, null, [], [makeBrokenRpcStep()], [], [], [], []);
    $doc = makeScopingDoc([$workflowA, $workflowB]);

    $runner = Runner::make()->withExecutor(makeWsdlTestExecutor());

    $result = $runner->run($doc, 'workflowA');
    expect($result->status)->toBe(ExecutionStatus::Succeeded)
        ->and($runner->preflight($doc, 'workflowA')->isValid())->toBeTrue();
});

it('validates reachable subworkflows via step workflowId', function (): void {
    $workflowA = new Workflow(
        'workflowA',
        null,
        null,
        null,
        [],
        [new Step('callB', null, StepTarget::workflow('workflowB'), new StepFlow(), new StepIo())],
        [],
        [],
        [],
        [],
    );
    $workflowB = new Workflow('workflowB', null, null, null, [], [makeBrokenRpcStep('bStep')], [], [], [], []);
    $doc = makeScopingDoc([$workflowA, $workflowB]);

    $subWorkflowExecutor = new class() implements OperationExecutorPluginInterface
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

    $registry = OperationExecutorRegistry::make();
    $registry->register(makeWsdlTestExecutor());
    $registry->register($subWorkflowExecutor);
    $preflight = new Preflight($registry);

    $result = $preflight->validateWorkflow($doc, $workflowA);
    expect($result->isValid())->toBeFalse()
        ->and($result->errors)->toHaveCount(1)
        ->and($result->errors[0]->code)->toBe('preflight.no_executor')
        ->and($result->errors[0]->path)->toBe('/workflows/workflowB/steps/bStep');
});

it('validates reachable workflows via dependsOn direct and $workflows reference forms', function (): void {
    $workflowA = new Workflow('workflowA', null, null, null, ['workflowB'], [makeValidWsdlStep()], [], [], [], []);
    $workflowB = new Workflow('workflowB', null, null, null, ['$workflows.workflowC.steps.cStep'], [makeValidWsdlStep('bStep')], [], [], [], []);
    $workflowC = new Workflow('workflowC', null, null, null, [], [makeBrokenRpcStep('cStep')], [], [], [], []);
    $doc = makeScopingDoc([$workflowA, $workflowB, $workflowC]);

    $subWorkflowExecutor = new class() implements OperationExecutorPluginInterface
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

    $registry = OperationExecutorRegistry::make();
    $registry->register(makeWsdlTestExecutor());
    $registry->register($subWorkflowExecutor);
    $preflight = new Preflight($registry);

    $result = $preflight->validateWorkflow($doc, $workflowA);
    expect($result->isValid())->toBeFalse()
        ->and($result->errors)->toHaveCount(1)
        ->and($result->errors[0]->path)->toBe('/workflows/workflowC/steps/cStep');
});

it('validates reachable workflows via step and workflow goto and invoke actions', function (): void {
    $stepWithFailureGoto = new Step(
        's1',
        null,
        StepTarget::wsdl('ValidOp'),
        new StepFlow(
            onFailure: [new FailureGotoAction('goB', null, 'workflowB', [])],
        ),
        new StepIo(),
    );
    $workflowA = new Workflow(
        'workflowA',
        null,
        null,
        null,
        [],
        [$stepWithFailureGoto],
        [new SubWorkflowSuccessAction('invokeC', 'workflowC', [], [])],
        [],
        [],
        [],
    );
    $workflowB = new Workflow('workflowB', null, null, null, [], [makeBrokenRpcStep('bStep')], [], [], [], []);
    $workflowC = new Workflow('workflowC', null, null, null, [], [makeBrokenRpcStep('cStep')], [], [], [], []);
    $doc = makeScopingDoc([$workflowA, $workflowB, $workflowC]);

    $subWorkflowExecutor = new class() implements OperationExecutorPluginInterface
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

    $registry = OperationExecutorRegistry::make();
    $registry->register(makeWsdlTestExecutor());
    $registry->register($subWorkflowExecutor);
    $preflight = new Preflight($registry);

    $result = $preflight->validateWorkflow($doc, $workflowA);
    expect($result->isValid())->toBeFalse()
        ->and($result->errors)->toHaveCount(2);

    $pointers = array_map(static fn ($e): string => $e->path, $result->errors);
    expect($pointers)->toContain('/workflows/workflowB/steps/bStep')
        ->and($pointers)->toContain('/workflows/workflowC/steps/cStep');
});

it('terminates cleanly on cyclic workflow references and skips unknown workflow ids', function (): void {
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
    $workflowA = new Workflow('workflowA', null, null, null, ['workflowA', 'nonExistentWorkflow'], [$stepA], [], [], [], []);
    $workflowB = new Workflow('workflowB', null, null, null, ['workflowA'], [$stepB], [], [], [], []);
    $doc = makeScopingDoc([$workflowA, $workflowB]);

    $subWorkflowExecutor = new class() implements OperationExecutorPluginInterface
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

    $registry = OperationExecutorRegistry::make();
    $registry->register(makeWsdlTestExecutor());
    $registry->register($subWorkflowExecutor);
    $preflight = new Preflight($registry);

    $result = $preflight->validateWorkflow($doc, $workflowA);
    expect($result->isValid())->toBeFalse()
        ->and($result->errors)->toHaveCount(1)
        ->and($result->errors[0]->path)->toBe('/workflows/workflowB/steps/bStep');
});

it('still reports errors from all workflows for document-wide validate()', function (): void {
    $workflowA = new Workflow('workflowA', null, null, null, [], [makeBrokenRpcStep('aBroken')], [], [], [], []);
    $workflowB = new Workflow('workflowB', null, null, null, [], [makeBrokenRpcStep('bBroken')], [], [], [], []);
    $doc = makeScopingDoc([$workflowA, $workflowB]);

    $preflight = new Preflight(OperationExecutorRegistry::make());

    $result = $preflight->validate($doc);
    expect($result->isValid())->toBeFalse()
        ->and($result->errors)->toHaveCount(2);

    $pointers = array_map(static fn ($e): string => $e->path, $result->errors);
    expect($pointers)->toContain('/workflows/workflowA/steps/aBroken')
        ->and($pointers)->toContain('/workflows/workflowB/steps/bBroken');
});
