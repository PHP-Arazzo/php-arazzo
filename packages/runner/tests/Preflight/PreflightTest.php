<?php

declare(strict_types=1);

namespace Alama\Arazzo\Runner\Tests\Preflight;

use Alama\Arazzo\Contracts\Interfaces\OperationExecutorPluginInterface;
use Alama\Arazzo\Contracts\Spec\ArazzoDocument;
use Alama\Arazzo\Contracts\Spec\Components;
use Alama\Arazzo\Contracts\Spec\Enum\ExpressionType;
use Alama\Arazzo\Contracts\Spec\Enum\ParameterIn;
use Alama\Arazzo\Contracts\Spec\Enum\RpcProtocol;
use Alama\Arazzo\Contracts\Spec\Info;
use Alama\Arazzo\Contracts\Spec\Parameter;
use Alama\Arazzo\Contracts\Spec\Selector;
use Alama\Arazzo\Contracts\Spec\Step;
use Alama\Arazzo\Contracts\Spec\StepExecutionOutcome;
use Alama\Arazzo\Contracts\Spec\StepFlow;
use Alama\Arazzo\Contracts\Spec\StepIo;
use Alama\Arazzo\Contracts\Spec\StepTarget;
use Alama\Arazzo\Contracts\Spec\Workflow;
use Alama\Arazzo\Contracts\State\WorkflowContext;
use Alama\Arazzo\Runner\Preflight\Preflight;
use Alama\Arazzo\Runner\Registries\OperationExecutorRegistry;
use RuntimeException;

it('validates targeted steps across protocols through OperationExecutorRegistry', function (): void {
    $soapExecutor = new class() implements OperationExecutorPluginInterface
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

        public function preflight(Step $step, ArazzoDocument $document): void
        {
            if ($step->target->operationName === 'BrokenOp') {
                throw new RuntimeException('WSDL operation BrokenOp not found');
            }
        }

        public function execute(Step $step, WorkflowContext $context, ArazzoDocument $document, string $executionId): StepExecutionOutcome
        {
            return StepExecutionOutcome::resolved(200, [], []);
        }
    };

    $registry = OperationExecutorRegistry::create();
    $registry->register($soapExecutor);
    $preflight = new Preflight($registry);

    $doc = new ArazzoDocument(
        arazzo: '1.1.0',
        info: new Info('Test', null, null, '1.0'),
        sourceDescriptions: [],
        workflows: [
            new Workflow(
                workflowId: 'wf1',
                summary: null,
                description: null,
                inputs: null,
                dependsOn: [],
                steps: [
                    new Step('ok-soap', null, StepTarget::wsdl('Add'), new StepFlow(), new StepIo()),
                    new Step('bad-soap', null, StepTarget::wsdl('BrokenOp'), new StepFlow(), new StepIo()),
                    new Step('missing-rpc', null, StepTarget::rpc('$sourceDescriptions.calc.Svc/Add', RpcProtocol::Twirp), new StepFlow(), new StepIo()),
                ],
                successActions: [],
                failureActions: [],
                outputs: [],
                parameters: [],
            ),
        ],
        components: new Components([], [], [], []),
        specificationExtensions: [],
    );

    $result = $preflight->validate($doc);
    expect($result->isValid())->toBeFalse()
        ->and($result->errors)->toHaveCount(2)
        ->and($result->errors[0]->code)->toBe('preflight.operation_unresolvable')
        ->and($result->errors[0]->message)->toContain('WSDL operation BrokenOp not found')
        ->and($result->errors[1]->code)->toBe('preflight.no_executor');
});

it('rejects unsupported XPath selector versions on parameters and outputs', function (): void {
    $preflight = new Preflight(OperationExecutorRegistry::create());

    $step = new Step(
        's1',
        null,
        new StepTarget(),
        new StepFlow(),
        new StepIo(
            parameters: [
                new Parameter('p1', ParameterIn::Query, new Selector(null, '//item', ExpressionType::XPath, 'xpath-30')),
            ],
            outputs: [
                'out' => new Selector(null, '//id', ExpressionType::XPath, 'xpath-20'),
            ],
        ),
    );
    $doc = new ArazzoDocument(
        arazzo: '1.0.0',
        info: new Info('Test', null, null, '1.0'),
        sourceDescriptions: [],
        workflows: [new Workflow('wf1', null, null, null, [], [$step], [], [], [], [])],
        components: new Components([], [], [], []),
        specificationExtensions: [],
    );

    $result = $preflight->validate($doc);
    expect($result->isValid())->toBeFalse()
        ->and($result->errors)->toHaveCount(2)
        ->and($result->errors[0]->code)->toBe('preflight.unsupported_selector_version');
});
