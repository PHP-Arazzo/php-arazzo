<?php

declare(strict_types=1);

use Alama\Arazzo\Contracts\Attributes\AsCriterionPlugin;
use Alama\Arazzo\Contracts\Attributes\AsExpressionPlugin;
use Alama\Arazzo\Contracts\Attributes\AsProtocolPlugin;
use Alama\Arazzo\Contracts\Attributes\AsSelectorPlugin;
use Alama\Arazzo\Contracts\Attributes\AsValidationRulePlugin;
use Alama\Arazzo\Contracts\Dependency\DependencyAnalyzer;
use Alama\Arazzo\Contracts\Dependency\DependencyGraph;
use Alama\Arazzo\Contracts\Discovery\PluginDiscovery;
use Alama\Arazzo\Contracts\Discovery\PluginInstantiator;
use Alama\Arazzo\Contracts\Exceptions\PluginInstantiationException;
use Alama\Arazzo\Contracts\Spec\Enum\ParameterIn;
use Alama\Arazzo\Contracts\Spec\Enum\StepStatus;
use Alama\Arazzo\Contracts\Spec\Parameter;
use Alama\Arazzo\Contracts\Spec\Step;
use Alama\Arazzo\Contracts\Spec\StepFlow;
use Alama\Arazzo\Contracts\Spec\StepIo;
use Alama\Arazzo\Contracts\Spec\StepTarget;
use Alama\Arazzo\Contracts\State\ExecutionState;
use Alama\Arazzo\Contracts\State\WorkflowContext;
use Alama\Arazzo\Contracts\Validation\Error;
use Alama\Arazzo\Contracts\Validation\ErrorCollector;
use Alama\Arazzo\Contracts\Validation\Severity;
use Alama\Arazzo\Contracts\Validation\ValidatorPolicy;
use Alama\Arazzo\Contracts\Validation\Warning;

#[Attribute(Attribute::TARGET_CLASS)]
final readonly class ContractsTestPluginAttribute {}

final class ContractsTestService
{
    public function __construct(public string $label) {}
}

#[ContractsTestPluginAttribute]
final class ContractsTestMakePlugin
{
    private function __construct(public string $origin) {}

    public static function make(): self
    {
        return new self('from-make');
    }
}

#[ContractsTestPluginAttribute]
final class ContractsTestInjectedPlugin
{
    public function __construct(
        public ContractsTestService $service,
        public string $suffix = 'default',
    ) {}
}

#[ContractsTestPluginAttribute]
final class ContractsTestPrivateCtorPlugin
{
    private function __construct() {}
}

it('discovers real installed composer plugin manifests across attributes and supports isolated overrides', function (): void {
    PluginDiscovery::reset();

    $validationRules = PluginDiscovery::classesWith(AsValidationRulePlugin::class);
    $selectors = PluginDiscovery::classesWith(AsSelectorPlugin::class);
    $expressions = PluginDiscovery::classesWith(AsExpressionPlugin::class);
    $criteria = PluginDiscovery::classesWith(AsCriterionPlugin::class);
    $protocols = PluginDiscovery::classesWith(AsProtocolPlugin::class);

    expect($validationRules)->not->toBeEmpty()
        ->and($selectors)->not->toBeEmpty()
        ->and($expressions)->not->toBeEmpty()
        ->and($criteria)->not->toBeEmpty()
        ->and(count($protocols))->toBeGreaterThanOrEqual(3);

    $instantiatedProtocols = PluginDiscovery::instantiate(AsProtocolPlugin::class);
    expect($instantiatedProtocols)->toHaveCount(count($protocols));

    // Verify overrideClasses + PluginInstantiator service injection + static make() precedence.
    PluginDiscovery::overrideClasses([
        ContractsTestMakePlugin::class,
        ContractsTestInjectedPlugin::class,
    ]);

    try {
        $service = new ContractsTestService('injected-svc');
        $plugins = PluginDiscovery::instantiate(ContractsTestPluginAttribute::class, [$service]);

        expect($plugins)->toHaveCount(2)
            ->and($plugins[0])->toBeInstanceOf(ContractsTestMakePlugin::class)
            ->and($plugins[0]->origin)->toBe('from-make')
            ->and($plugins[1])->toBeInstanceOf(ContractsTestInjectedPlugin::class)
            ->and($plugins[1]->service)->toBe($service)
            ->and($plugins[1]->suffix)->toBe('default');

        // Missing required service throws domain PluginInstantiationException.
        expect(fn () => PluginInstantiator::instantiate(
            ContractsTestInjectedPlugin::class,
            ContractsTestPluginAttribute::class,
        ))->toThrow(PluginInstantiationException::class);

        // Non-public constructor without static make() throws domain PluginInstantiationException.
        expect(fn () => PluginInstantiator::instantiate(
            ContractsTestPrivateCtorPlugin::class,
            ContractsTestPluginAttribute::class,
        ))->toThrow(PluginInstantiationException::class);
    } finally {
        PluginDiscovery::reset();
    }

    // After reset(), real Composer manifest scanning resumes cleanly.
    expect(PluginDiscovery::classesWith(AsProtocolPlugin::class))->toBe($protocols);
});

it('applies ValidatorPolicy severity remapping and rule enablement consistently through ErrorCollector', function (): void {
    $basePolicy = ValidatorPolicy::default();
    $customPolicy = $basePolicy
        ->withSeverity('rule.downgraded', Severity::Warning)
        ->withSeverity('rule.promoted', 'error')
        ->withDisabled('rule.muted', 'rule.temp')
        ->withEnabled('rule.temp')
        ->withStrict(false)
        ->withConformance(true);

    // Immutability check on base policy.
    expect($basePolicy->isStrict())->toBeTrue()
        ->and($basePolicy->isConformance())->toBeFalse()
        ->and($basePolicy->isDisabled('rule.muted'))->toBeFalse();

    expect($customPolicy->isStrict())->toBeFalse()
        ->and($customPolicy->isConformance())->toBeTrue()
        ->and($customPolicy->isDisabled('rule.muted'))->toBeTrue()
        ->and($customPolicy->isDisabled('rule.temp'))->toBeFalse();

    $collector = new ErrorCollector($customPolicy);
    $collector->error('rule.downgraded', 'Downgraded issue', '/workflows/0', 12);
    $collector->warning('rule.promoted', 'Promoted warning', '/workflows/0/steps/0', 20);
    $collector->add(new Error('rule.downgraded', 'Added error downgraded', '/info', 4));
    $collector->add(new Warning('rule.promoted', 'Added warning promoted', '/info', 5));
    $collector->error('rule.normal_err', 'Kept error', '/sourceDescriptions/0', 8);
    $collector->warning('rule.normal_warn', 'Kept warning', '/sourceDescriptions/0', 9);

    expect($collector->errors())->toHaveCount(3)
        ->and(array_map(static fn (Error $e): string => $e->code, $collector->errors()))->toBe([
            'rule.promoted',
            'rule.promoted',
            'rule.normal_err',
        ])
        ->and($collector->warnings())->toHaveCount(3)
        ->and(array_map(static fn (Warning $w): string => $w->code, $collector->warnings()))->toBe([
            'rule.downgraded',
            'rule.downgraded',
            'rule.normal_warn',
        ]);
});

it('builds a DependencyGraph combining explicit dependsOn and implicit step references and drives DependencyAnalyzer', function (): void {
    $stepA = new Step(
        stepId: 'auth',
        description: null,
        target: StepTarget::http(operationId: 'login'),
        flow: new StepFlow(),
        io: new StepIo(outputs: ['token' => '$response.body#/token']),
    );
    $stepB = new Step(
        stepId: 'fetchProfile',
        description: null,
        target: StepTarget::http(operationId: 'getProfile'),
        flow: new StepFlow(),
        io: new StepIo(
            parameters: [
                new Parameter(name: 'Authorization', in: ParameterIn::Header, value: 'Bearer {$steps.auth.outputs.token}'),
            ],
            outputs: ['userId' => '$response.body#/id'],
        ),
    );
    $stepC = new Step(
        stepId: 'auditInit',
        description: null,
        target: StepTarget::http(operationId: 'startAudit'),
        flow: new StepFlow(dependsOn: ['auth']),
        io: new StepIo(),
    );
    $stepD = new Step(
        stepId: 'finalize',
        description: null,
        target: StepTarget::http(operationId: 'closeSession'),
        flow: new StepFlow(dependsOn: ['auditInit']),
        io: new StepIo(
            parameters: [
                new Parameter(name: 'uid', in: ParameterIn::Query, value: '$steps.fetchProfile.outputs.userId'),
            ],
        ),
    );

    $graph = new DependencyGraph([$stepD, $stepB, $stepC, $stepA]);
    $analyzer = new DependencyAnalyzer($graph);

    expect($graph->getCycle())->toBeNull()
        ->and($graph->getUnresolvedReferences())->toBe([])
        ->and($graph->getEffectiveDependencies('fetchProfile'))->toBe(['auth'])
        ->and($graph->getEffectiveDependencies('finalize'))->toContain('auditInit')->toContain('fetchProfile');

    // Step 1: only 'auth' is runnable initially.
    $ctx = new WorkflowContext('def-dag', [], [], [], 'wf-dag', 'exec-dag');
    $runnable1 = array_map(static fn (Step $s): string => $s->stepId, $analyzer->getRunnableSteps($ctx));
    expect($runnable1)->toBe(['auth']);

    // Step 2: once 'auth' succeeds, both 'fetchProfile' and 'auditInit' become runnable.
    $ctx = $ctx->withStepStatus('auth', StepStatus::Succeeded);
    $runnable2 = array_map(static fn (Step $s): string => $s->stepId, $analyzer->getRunnableSteps($ctx));
    expect($runnable2)->toContain('fetchProfile')->toContain('auditInit')->toHaveCount(2);

    // Step 3: only when both 'fetchProfile' and 'auditInit' succeed does 'finalize' become runnable.
    $ctx = $ctx->withStepStatus('fetchProfile', StepStatus::Succeeded);
    $runnable3 = array_map(static fn (Step $s): string => $s->stepId, $analyzer->getRunnableSteps($ctx));
    expect($runnable3)->toBe(['auditInit']);

    $ctx = $ctx->withStepStatus('auditInit', StepStatus::Succeeded);
    $runnable4 = array_map(static fn (Step $s): string => $s->stepId, $analyzer->getRunnableSteps($ctx));
    expect($runnable4)->toBe(['finalize']);

    // Cycle detection check.
    $cyc1 = new Step(stepId: 'c1', description: null, target: StepTarget::http(operationId: 'op1'), flow: new StepFlow(dependsOn: ['c2']), io: new StepIo());
    $cyc2 = new Step(stepId: 'c2', description: null, target: StepTarget::http(operationId: 'op2'), flow: new StepFlow(dependsOn: ['c1']), io: new StepIo());
    $cycleGraph = new DependencyGraph([$cyc1, $cyc2]);
    expect($cycleGraph->getCycle())->toBe(['c1', 'c2', 'c1']);
});

it('round-trips ExecutionState through JSON, WorkflowContext, and persisted hydration without dropping falsy values or skippedSteps', function (): void {
    $state = ExecutionState::start(
        executionId: 'exec-rt-1',
        definitionId: 'def-rt',
        workflowId: 'parentWf',
        inputs: [
            'zero' => 0,
            'flag' => false,
            'empty' => '',
            'nullable' => null,
            'nested' => ['items' => [1, 2, 3]],
        ],
        maxSteps: 50,
        maxWorkflowDepth: 8,
        components: ['parameters' => ['apiKey' => 'secret']],
    )
        ->withCurrentStep('stepB')
        ->withStepAttempt('stepA')
        ->withStepAttempt('stepA')
        ->withStepResult('stepA', [
            'status' => 'succeeded',
            'statusCode' => 200,
            'outputs' => ['count' => 0, 'ok' => false, 'label' => ''],
        ])
        ->spendStep()
        ->spendStep()
        ->withOutput('finalCount', 0)
        ->withOutput('active', false)
        ->withWorkflowData('childWf', [
            'inputs' => ['seed' => 0],
            'outputs' => ['done' => true],
        ])
        ->withSkippedSteps(['optionalStep1', 'optionalStep2'])
        ->withErrorEntry(['stepId' => 'stepA', 'attempt' => 1, 'message' => 'transient'])
        ->enterWorkflow('childWf');

    // 1. JSON round-trip via JsonSerializable -> fromArray().
    $json = json_encode($state, JSON_THROW_ON_ERROR);
    /** @var array<string, mixed> $decoded */
    $decoded = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
    $fromJson = ExecutionState::fromArray($decoded);

    expect($fromJson->toArray())->toBe($state->toArray())
        ->and($fromJson->attemptFor('stepA'))->toBe(2)
        ->and($fromJson->stepOutputs('stepA'))->toBe(['count' => 0, 'ok' => false, 'label' => ''])
        ->and($fromJson->getSkippedSteps())->toBe(['optionalStep1', 'optionalStep2'])
        ->and($fromJson->workflowCallStack)->toBe(['parentWf', 'childWf'])
        ->and($fromJson->hasErrors())->toBeTrue();

    // 2. ExecutionState -> WorkflowContext -> persisted array -> WorkflowContext -> ExecutionState round-trip.
    $context = $fromJson->toContext();
    expect($context->getSkippedSteps())->toBe(['optionalStep1', 'optionalStep2'])
        ->and($context->getStepsSpent())->toBe(2)
        ->and($context->getWorkflowCallStack())->toBe(['parentWf', 'childWf']);

    $rehydratedContext = WorkflowContext::fromPersisted($context->toArray(), 'exec-rt-1');
    $rebuiltState = ExecutionState::fromContext($rehydratedContext, maxSteps: 50, maxWorkflowDepth: 8);

    expect($rebuiltState->inputs)->toBe($state->inputs)
        ->and($rebuiltState->attemptFor('stepA'))->toBe(2)
        ->and($rebuiltState->getSkippedSteps())->toBe(['optionalStep1', 'optionalStep2'])
        ->and($rebuiltState->stepsSpent)->toBe(2)
        ->and($rebuiltState->workflowCallStack)->toBe(['parentWf', 'childWf'])
        ->and($rebuiltState->workflows)->toBe($state->workflows);
});
