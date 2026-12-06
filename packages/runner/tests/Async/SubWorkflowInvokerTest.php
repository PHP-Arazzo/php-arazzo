<?php

declare(strict_types=1);

use Alama\Arazzo\Contracts\Spec\Action\SubWorkflowSuccessAction;
use Alama\Arazzo\Contracts\Spec\ArazzoDocument;
use Alama\Arazzo\Contracts\Spec\Components;
use Alama\Arazzo\Contracts\Spec\Enum\ExecutionStatus;
use Alama\Arazzo\Contracts\Spec\Expression as SpecExpression;
use Alama\Arazzo\Contracts\Spec\Info;
use Alama\Arazzo\Contracts\Spec\Workflow;
use Alama\Arazzo\Contracts\State\WorkflowContext;
use Alama\Arazzo\Engine\Exceptions\ExecutionException;
use Alama\Arazzo\Expression\Expression;
use Alama\Arazzo\Runner\Async\SubWorkflowInvoker;
use Alama\Arazzo\Runner\Data\WorkflowExecutionResult;
use Alama\Arazzo\Runner\Execution\Data\SubWorkflowResult;
use Alama\Arazzo\Runner\Store\InMemoryDefinitionStore;
use Alama\Arazzo\Runner\Sync\WorkflowExecutor;

it('binds parameters, executes child workflow, returns SubWorkflowResult', function () {
    $document = new ArazzoDocument(
        arazzo: '1.0.0',
        info: new Info('test', null, null, '1.0.0'),
        sourceDescriptions: [],
        workflows: [
            new Workflow(
                workflowId: 'reconcile',
                summary: null,
                description: null,
                inputs: null,
                dependsOn: [],
                steps: [],
                successActions: [],
                failureActions: [],
                outputs: ['some_output' => 'val'],
                parameters: [],
            ),
        ],
        components: new Components([], [], [], []),
        specificationExtensions: [],
    );

    $registry = new InMemoryDefinitionStore();
    $definitionId = $registry->save($document);

    $executor = Mockery::mock(WorkflowExecutor::class);
    $executor->shouldReceive('execute')
        ->once()
        ->withArgs(function ($workflow, $doc, $boundInputs, $childCtx) {
            return $workflow->workflowId === 'reconcile'
                && $boundInputs === ['ride' => 'r-42']
                && $childCtx instanceof WorkflowContext
                && $childCtx->parentRunId !== null;
        })
        ->andReturn(new WorkflowExecutionResult('reconcile', ExecutionStatus::Succeeded, ['some_output' => 'val'], []));

    $engine = Expression::create();

    $parent = new WorkflowContext($definitionId, ['rideId' => 'r-42']);
    $action = new SubWorkflowSuccessAction(
        'call', 'reconcile',
        ['ride' => new SpecExpression('{$inputs.rideId}')],
        [],
    );

    $invoker = new SubWorkflowInvoker($registry, $executor, $engine);
    $result = $invoker->invoke($action, $parent);

    expect($result)->toBeInstanceOf(SubWorkflowResult::class)
        ->and($result->childRunId)->not->toBe($parent->getExecutionId())
        ->and($result->outputs)->toBe(['some_output' => 'val'])
        ->and($result->status)->toBe('succeeded');
});

it('throws ExecutionException when sub workflow cannot be found', function () {
    $document = new ArazzoDocument(
        arazzo: '1.0.0',
        info: new Info('test', null, null, '1.0.0'),
        sourceDescriptions: [],
        workflows: [],
        components: new Components([], [], [], []),
        specificationExtensions: [],
    );

    $registry = new InMemoryDefinitionStore();
    $definitionId = $registry->save($document);

    $executor = Mockery::mock(WorkflowExecutor::class);
    $engine = Expression::create();

    $parent = new WorkflowContext($definitionId, []);
    $action = new SubWorkflowSuccessAction(
        'call', 'not-found-workflow',
        [],
        [],
    );

    $invoker = new SubWorkflowInvoker($registry, $executor, $engine);

    expect(fn () => $invoker->invoke($action, $parent))
        ->toThrow(ExecutionException::class, "Sub-workflow 'not-found-workflow' not found in registry.");
});

it('interpolates embedded string expressions in sub-workflow action parameters', function () {
    $document = new ArazzoDocument(
        arazzo: '1.0.0',
        info: new Info('test', null, null, '1.0.0'),
        sourceDescriptions: [],
        workflows: [
            new Workflow(
                workflowId: 'notify',
                summary: null,
                description: null,
                inputs: null,
                dependsOn: [],
                steps: [],
                successActions: [],
                failureActions: [],
                outputs: [],
                parameters: [],
            ),
        ],
        components: new Components([], [], [], []),
        specificationExtensions: [],
    );

    $registry = new InMemoryDefinitionStore();
    $definitionId = $registry->save($document);

    $executor = Mockery::mock(WorkflowExecutor::class);
    $executor->shouldReceive('execute')
        ->once()
        ->withArgs(function ($workflow, $doc, $boundInputs) {
            return $workflow->workflowId === 'notify'
                && $boundInputs === [
                    'authorization' => 'Bearer tok-99',
                    'bare' => 'tok-99',
                    'plain' => 'hello',
                ];
        })
        ->andReturn(new WorkflowExecutionResult('notify', ExecutionStatus::Succeeded, [], []));

    $parent = new WorkflowContext($definitionId, ['token' => 'tok-99'], workflowId: 'parent');
    $action = new SubWorkflowSuccessAction(
        'call-notify',
        'notify',
        [
            'authorization' => 'Bearer {$inputs.token}',
            'bare' => '$inputs.token',
            'plain' => 'hello',
        ],
        [],
    );

    $invoker = new SubWorkflowInvoker($registry, $executor, Expression::create());
    $result = $invoker->invoke($action, $parent);

    expect($result->inputs)->toBe([
        'authorization' => 'Bearer tok-99',
        'bare' => 'tok-99',
        'plain' => 'hello',
    ]);
});
