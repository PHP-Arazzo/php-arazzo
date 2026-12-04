<?php

declare(strict_types=1);

use Alama\Arazzo\Contracts\Interfaces\OperationExecutorPluginInterface;
use Alama\Arazzo\Contracts\Spec\ArazzoDocument;
use Alama\Arazzo\Contracts\Spec\Components;
use Alama\Arazzo\Contracts\Spec\Enum\OperationProtocol;
use Alama\Arazzo\Contracts\Spec\Info;
use Alama\Arazzo\Contracts\Spec\Step;
use Alama\Arazzo\Contracts\Spec\StepExecutionOutcome;
use Alama\Arazzo\Contracts\Spec\StepFlow;
use Alama\Arazzo\Contracts\Spec\StepIo;
use Alama\Arazzo\Contracts\Spec\StepTarget;
use Alama\Arazzo\Contracts\State\WorkflowContext;
use Alama\Arazzo\Runner\Registries\OperationExecutorRegistry;

class SubWorkflowProtocolPlugin implements OperationExecutorPluginInterface
{
    public function protocol(): string
    {
        return 'sub-workflow';
    }

    public function isFallback(): bool
    {
        return false;
    }

    public function supports(Step $step, ArazzoDocument $document): bool
    {
        return str_contains($step->stepId, 'sub');
    }

    public function preflight(Step $step, ArazzoDocument $document): void {}

    public function execute(Step $step, WorkflowContext $context, ArazzoDocument $document, string $executionId): StepExecutionOutcome
    {
        return StepExecutionOutcome::resolved(200, [], []);
    }
}

class GraphQlThirdPartyPlugin implements OperationExecutorPluginInterface
{
    public function protocol(): string
    {
        return 'graphql';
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
        return StepExecutionOutcome::resolved(200, [], []);
    }
}

class HttpProtocolPlugin implements OperationExecutorPluginInterface
{
    public function protocol(): string
    {
        return OperationProtocol::Http->value;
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
        return StepExecutionOutcome::resolved(200, [], []);
    }
}

class CustomHttpOverridePlugin implements OperationExecutorPluginInterface
{
    public function protocol(): string
    {
        return OperationProtocol::Http->value;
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
        return StepExecutionOutcome::resolved(200, [], []);
    }
}

function registryDocument(): ArazzoDocument
{
    return new ArazzoDocument('1.0.0', new Info('Test', null, null, '1.0.0'), [], [], new Components([], [], [], []), []);
}

it('creates isolated per-instance registries without static singleton leakage', function (): void {
    $a = OperationExecutorRegistry::create();
    $b = OperationExecutorRegistry::create();

    $a->register(new HttpProtocolPlugin());

    expect($a)->not->toBe($b)
        ->and($a->all())->toHaveCount(1)
        ->and($b->all())->toBe([]);
});

it('dispatches runner-intrinsic sub-workflow first, then specific protocols, then fallback protocols', function (): void {
    $registry = OperationExecutorRegistry::create();
    $registry->register(new HttpProtocolPlugin());
    $registry->register(new GraphQlThirdPartyPlugin());
    $registry->setSubWorkflow(new SubWorkflowProtocolPlugin());

    $subStep = new Step('sub-step', null, new StepTarget(), new StepFlow(), new StepIo());
    $graphqlStep = new Step('query-step', null, new StepTarget(), new StepFlow(), new StepIo());

    expect($registry->resolve($subStep, registryDocument())?->protocol())->toBe('sub-workflow')
        ->and($registry->resolve($graphqlStep, registryDocument())?->protocol())->toBe('graphql')
        ->and(array_map(static fn (OperationExecutorPluginInterface $p): string => $p->protocol(), $registry->all()))
        ->toBe(['sub-workflow', 'graphql', 'http']);
});

it('returns null when no plugin supports the step', function (): void {
    $registry = OperationExecutorRegistry::create();
    $step = new Step('unknown', null, new StepTarget(), new StepFlow(), new StepIo());

    expect($registry->resolve($step, registryDocument()))->toBeNull();
});

it('replaces existing plugin for the same protocol key (last-registered wins)', function (): void {
    $registry = OperationExecutorRegistry::create();
    $registry->register(new HttpProtocolPlugin());
    $override = new CustomHttpOverridePlugin();
    $registry->register($override);

    $step = new Step('plain-step', null, new StepTarget(), new StepFlow(), new StepIo());
    $resolved = $registry->resolve($step, registryDocument());

    expect($resolved)->toBe($override)
        ->and($registry->all())->toHaveCount(1);
});
