<?php

declare(strict_types=1);

use Alama\Arazzo\Contracts\Clock\SystemClock;
use Alama\Arazzo\Contracts\Interfaces\OperationExecutorPluginInterface;
use Alama\Arazzo\Contracts\Observability\NullTracer;
use Alama\Arazzo\Contracts\Policy\SourcePolicy;
use Alama\Arazzo\Contracts\Spec\ArazzoDocument;
use Alama\Arazzo\Contracts\Spec\Components;
use Alama\Arazzo\Contracts\Spec\Enum\ExecutionStatus;
use Alama\Arazzo\Contracts\Spec\Enum\ExpressionType;
use Alama\Arazzo\Contracts\Spec\Enum\RpcProtocol;
use Alama\Arazzo\Contracts\Spec\Enum\SourceType;
use Alama\Arazzo\Contracts\Spec\Expression as SpecExpression;
use Alama\Arazzo\Contracts\Spec\GraphQlOperation;
use Alama\Arazzo\Contracts\Spec\Info;
use Alama\Arazzo\Contracts\Spec\Selector;
use Alama\Arazzo\Contracts\Spec\SourceDescription;
use Alama\Arazzo\Contracts\Spec\Step;
use Alama\Arazzo\Contracts\Spec\StepExecutionOutcome;
use Alama\Arazzo\Contracts\Spec\StepFactory;
use Alama\Arazzo\Contracts\Spec\StepFlow;
use Alama\Arazzo\Contracts\Spec\StepIo;
use Alama\Arazzo\Contracts\Spec\StepTarget;
use Alama\Arazzo\Contracts\Spec\Workflow;
use Alama\Arazzo\Contracts\State\WorkflowContext;
use Alama\Arazzo\Contracts\Support\Events\Dispatcher\SimpleEventDispatcher;
use Alama\Arazzo\Engine\Exceptions\ExecutionException;
use Alama\Arazzo\Expression\Expression;
use Alama\Arazzo\Runner\AsyncRunner;
use Alama\Arazzo\Runner\Exceptions\ExecutionError;
use Alama\Arazzo\Runner\Exceptions\InvalidSourcePolicyException;
use Alama\Arazzo\Runner\Exceptions\PreflightFailureException;
use Alama\Arazzo\Runner\Execution\Defaults\EvaluationOutputExtractor;
use Alama\Arazzo\Runner\Execution\Defaults\ExecutionStoreCorrelationBridge;
use Alama\Arazzo\Runner\Execution\Defaults\InMemoryLockManager;
use Alama\Arazzo\Runner\Execution\SourcePolicyResolver;
use Alama\Arazzo\Runner\Execution\SubWorkflowStepExecutor;
use Alama\Arazzo\Runner\Policy\ExecutionBudgets;
use Alama\Arazzo\Runner\Policy\ExecutionPolicy;
use Alama\Arazzo\Runner\Queue\SyncQueueDriver;
use Alama\Arazzo\Runner\Runner;
use Alama\Arazzo\Runner\Store\InMemoryDefinitionStore;
use Alama\Arazzo\Runner\Store\InMemoryExecutionStore;
use Alama\Arazzo\Runner\Sync\WorkflowExecutor;
use Psr\Clock\ClockInterface;
use Psr\Log\NullLogger;

it('covers InMemoryExecutionStore state, status, and correlation operations end-to-end', function (): void {
    $fixedNow = new DateTimeImmutable('2026-01-01T00:00:00Z');
    $clock = new class($fixedNow) implements ClockInterface
    {
        public function __construct(private readonly DateTimeImmutable $now) {}

        public function now(): DateTimeImmutable
        {
            return $this->now;
        }
    };

    $store = new InMemoryExecutionStore($clock);

    $store->saveState('e1', ['k' => 'v']);
    expect($store->loadState('e1'))->toBe(['k' => 'v']);
    $store->deleteState('e1');
    expect($store->loadState('e1'))->toBeNull();

    $store->saveCorrelation('c1', 'e1', 's1', 'chan/a', 60);
    $found = $store->findCorrelation('c1');
    expect($found)->not->toBeNull()
        ->and($found->expiresAt)->toEqual($fixedNow->modify('+60 seconds'))
        ->and($store->hasPendingCorrelations('e1'))->toBeTrue()
        ->and($store->hasPendingCorrelations('e2'))->toBeFalse();

    $store->consumeCorrelation('c1');
    expect($store->findCorrelation('c1'))->toBeNull()
        ->and($store->hasPendingCorrelations('e1'))->toBeFalse();
});

it('bridges ExecutionStoreInterface onto PendingCorrelationRegistryInterface', function (): void {
    $store = new InMemoryExecutionStore();
    $bridge = new ExecutionStoreCorrelationBridge($store);

    $bridge->create('c_bridge', 'e1', 'wait', 'channels/a', 30);
    expect($bridge->findByCorrelationId('c_bridge')?->executionId)->toBe('e1')
        ->and($bridge->existsForExecution('e1'))->toBeTrue();

    $bridge->consume('c_bridge');
    expect($bridge->findByCorrelationId('c_bridge'))->toBeNull()
        ->and($bridge->existsForExecution('e1'))->toBeFalse();
});

it('covers InMemoryLockManager tryAcquire and release', function (): void {
    $locks = new InMemoryLockManager();

    expect($locks->tryAcquire('k', 10))->toBeTrue();
    $locks->release('k');
    expect($locks->acquire('k', 10, static fn (): string => 'ok'))->toBe('ok');
});

it('extracts Selector, JSONPath, runtime Expression, and literal outputs via EvaluationOutputExtractor', function (): void {
    $engine = Expression::make();
    $extractor = new EvaluationOutputExtractor($engine);

    $step = new Step(
        's1',
        null,
        new StepTarget(),
        new StepFlow(),
        new StepIo(outputs: [
            'sel' => new Selector(null, '$.response.body.id', ExpressionType::JsonPath),
            'jp' => new SpecExpression('$.name'),
            'expr' => new SpecExpression('$inputs.greeting'),
            'lit' => 'fixed',
        ]),
    );

    $doc = new ArazzoDocument('1.0.0', new Info('T', null, null, '1'), [], [], new Components([], [], [], []), []);

    // Non-array step record and non-array response degrade cleanly to empty body.
    $bareCtx = new WorkflowContext('def', ['greeting' => 'hi'], ['s1' => 'bad']);
    expect($extractor->extractOutputs($step, $bareCtx, $doc)['lit'])->toBe('fixed');

    $noRespCtx = new WorkflowContext('def', ['greeting' => 'hi'], ['s1' => ['response' => 'bad']]);
    expect($extractor->extractOutputs($step, $noRespCtx, $doc)['expr'])->toBe('hi');

    $fullCtx = (new WorkflowContext('def', ['greeting' => 'hello']))
        ->withStepResponse('s1', ['body' => ['id' => 7, 'name' => 'Rex']]);

    $outputs = $extractor->extractOutputs($step, $fullCtx, $doc);
    expect($outputs['jp'])->toBe('Rex')
        ->and($outputs['expr'])->toBe('hello')
        ->and($outputs['lit'])->toBe('fixed');
});

it('covers ExecutionBudgets, ExecutionPolicy, and all SourcePolicyResolver rules', function (): void {
    $budgets = ExecutionBudgets::default()->withMaxSteps(50)->withMaxWorkflowDepth(4);
    expect($budgets->maxSteps)->toBe(50)
        ->and($budgets->maxWorkflowDepth)->toBe(4)
        ->and($budgets->withExecutionTimeout(12.5)->executionTimeout)->toBe(12.5)
        ->and($budgets->withExecutionTimeout(null)->executionTimeout)->toBeNull();

    $policy = ExecutionPolicy::default()
        ->withMaxSteps(100)
        ->withMaxWorkflowDepth(8)
        ->withStateTtlSeconds(300);
    expect($policy->maxSteps())->toBe(100)
        ->and($policy->maxWorkflowDepth())->toBe(8)
        ->and($policy->stateTtlSeconds)->toBe(300);

    expect(fn () => ExecutionBudgets::default()->withMaxSteps(0))->toThrow(ExecutionError::class)
        ->and(fn () => ExecutionBudgets::default()->withMaxWorkflowDepth(0))->toThrow(ExecutionError::class)
        ->and(fn () => ExecutionPolicy::default()->withStateTtlSeconds(0))->toThrow(ExecutionError::class);

    $resolver = new SourcePolicyResolver();

    // Duplicate URL across two sourceDescription names is rejected fail-fast.
    $dupDoc = new ArazzoDocument(
        '1.0.0',
        new Info('T', null, null, '1'),
        [
            new SourceDescription('apiA', 'https://same.example/openapi.yaml', SourceType::Openapi),
            new SourceDescription('apiB', 'https://same.example/openapi.yaml', SourceType::Openapi),
        ],
        [],
        new Components([], [], [], []),
        [],
    );
    $dupPolicy = ExecutionPolicy::default()
        ->withSourcePolicy('apiA', SourcePolicy::default())
        ->withSourcePolicy('apiB', SourcePolicy::default());
    expect(fn () => $resolver->validate($dupDoc, $dupPolicy))->toThrow(InvalidSourcePolicyException::class);

    // Resolution via $sourceDescriptions.<name>.* operationPath, qualified rpcMethod, single-source fallback, and sub-workflow null.
    $singleDoc = new ArazzoDocument(
        '1.0.0',
        new Info('T', null, null, '1'),
        [new SourceDescription('petstore', 'https://pet.example/openapi.yaml', SourceType::Openapi)],
        [],
        new Components([], [], [], []),
        [],
    );
    $petPolicy = SourcePolicy::default()->withServer('http://pet.local');
    $execPolicy = ExecutionPolicy::default()->withSourcePolicy('petstore', $petPolicy);

    $pathStep = StepFactory::http('s_path', null, new StepFlow(), new StepIo(), operationPath: '$sourceDescriptions.petstore.paths./pets.get');
    $wsdlStep = new Step('s_wsdl', null, StepTarget::wsdl('petstore.listPets'), new StepFlow(), new StepIo());
    $unqualifiedStep = StepFactory::http('s_unqual', null, new StepFlow(), new StepIo(), operationId: 'getPet');
    $subWfStep = new Step('s_sub', null, StepTarget::workflow('child'), new StepFlow(), new StepIo());

    expect($resolver->resolveForStep($pathStep, $singleDoc, $execPolicy))->toBe($petPolicy)
        ->and($resolver->resolveForStep($wsdlStep, $singleDoc, $execPolicy))->toBe($petPolicy)
        ->and($resolver->resolveForStep($unqualifiedStep, $singleDoc, $execPolicy))->toBe($petPolicy)
        ->and($resolver->resolveForStep($subWfStep, $singleDoc, $execPolicy))->toBeNull();
});

it('resolves $sourceDescriptions.<name>.* policies across all protocol target kinds in multi-source documents without leaking', function (): void {
    $resolver = new SourcePolicyResolver();

    $multiDoc = new ArazzoDocument(
        '1.2.0',
        new Info('Multi', null, null, '1'),
        [
            new SourceDescription('rest', 'https://rest.example/openapi.yaml', SourceType::Openapi),
            new SourceDescription('soap', 'calculator.wsdl', SourceType::Wsdl),
            new SourceDescription('rpc', 'calculator.proto', SourceType::Protobuf),
            new SourceDescription('events', 'https://events.example/asyncapi.yaml', SourceType::Asyncapi),
            new SourceDescription('gql', 'https://gql.example/schema.graphql', SourceType::Graphql),
        ],
        [],
        new Components([], [], [], []),
        [],
    );

    $restPolicy = SourcePolicy::default()->withServer('https://rest.override.example');
    $soapPolicy = SourcePolicy::default()->withServer('https://soap.override.example');
    $rpcPolicy = SourcePolicy::default()->withServer('https://rpc.override.example/CalculatorService/Add');
    $eventsPolicy = SourcePolicy::default()->withServer('https://events.override.example');
    $gqlPolicy = SourcePolicy::default()->withServer('https://gql.override.example/graphql');

    $execPolicy = ExecutionPolicy::default()
        ->withSourcePolicy('rest', $restPolicy)
        ->withSourcePolicy('soap', $soapPolicy)
        ->withSourcePolicy('rpc', $rpcPolicy)
        ->withSourcePolicy('events', $eventsPolicy)
        ->withSourcePolicy('gql', $gqlPolicy);

    $restIdStep = StepFactory::http('rest_id', null, new StepFlow(), new StepIo(), operationId: '$sourceDescriptions.rest.getItem');
    $restPathStep = StepFactory::http('rest_path', null, new StepFlow(), new StepIo(), operationPath: '$sourceDescriptions.rest#/paths/~1items/get');
    $soapStep = new Step('soap_op', null, StepTarget::wsdl('$sourceDescriptions.soap.Add'), new StepFlow(), new StepIo());
    $rpcStep = new Step('rpc_op', null, StepTarget::rpc('$sourceDescriptions.rpc.CalculatorService/Add', RpcProtocol::Twirp), new StepFlow(), new StepIo());
    $asyncStep = new Step('async_op', null, StepTarget::async('send', '$sourceDescriptions.events.channels.orders'), new StepFlow(), new StepIo());
    $gqlStep = new Step('gql_op', null, StepTarget::graphql(new GraphQlOperation('$sourceDescriptions.gql', 'query { ping }')), new StepFlow(), new StepIo());
    $unknownRpcStep = new Step('unknown_rpc', null, StepTarget::rpc('$sourceDescriptions.other.CalculatorService/Add', RpcProtocol::Twirp), new StepFlow(), new StepIo());

    expect($resolver->resolveForStep($restIdStep, $multiDoc, $execPolicy))->toBe($restPolicy)
        ->and($resolver->resolveForStep($restPathStep, $multiDoc, $execPolicy))->toBe($restPolicy)
        ->and($resolver->resolveForStep($soapStep, $multiDoc, $execPolicy))->toBe($soapPolicy)
        ->and($resolver->resolveForStep($rpcStep, $multiDoc, $execPolicy))->toBe($rpcPolicy)
        ->and($resolver->resolveForStep($asyncStep, $multiDoc, $execPolicy))->toBe($eventsPolicy)
        ->and($resolver->resolveForStep($gqlStep, $multiDoc, $execPolicy))->toBe($gqlPolicy)
        ->and($resolver->resolveForStep($unknownRpcStep, $multiDoc, $execPolicy))->toBeNull();

    // Even in a single-source document, an explicit $sourceDescriptions.<other> reference must not inherit the single source's policy.
    $singleDoc = new ArazzoDocument(
        '1.2.0',
        new Info('Single', null, null, '1'),
        [new SourceDescription('rpc', 'calculator.proto', SourceType::Protobuf)],
        [],
        new Components([], [], [], []),
        [],
    );
    $singlePolicy = ExecutionPolicy::default()->withSourcePolicy('rpc', $rpcPolicy);
    expect($resolver->resolveForStep($unknownRpcStep, $singleDoc, $singlePolicy))->toBeNull()
        ->and($resolver->resolveForStep($rpcStep, $singleDoc, $singlePolicy))->toBe($rpcPolicy);
});

it('covers Runner::preflight() with workflowId inputs schema validation', function (): void {
    $doc = new ArazzoDocument(
        '1.0.0',
        new Info('T', null, null, '1'),
        [],
        [
            new Workflow(
                'wf',
                null,
                null,
                [
                    'type' => 'object',
                    'required' => ['name'],
                    'properties' => [
                        'name' => ['type' => 'string'],
                        'limit' => ['type' => 'integer', 'default' => 10],
                    ],
                ],
                [],
                [StepFactory::http('s', null, new StepFlow(), new StepIo(), 'op')],
                [],
                [],
                [],
                [],
            ),
        ],
        new Components([], [], [], []),
        [],
    );

    $ok = Runner::make()->preflight($doc, 'wf', ['name' => 'alice']);
    expect($ok->isValid())->toBeTrue()
        ->and($ok->inputs['limit'])->toBe(10);

    $bad = Runner::make()->preflight($doc, 'wf', []);
    expect($bad->isValid())->toBeFalse();
});

it('covers all AsyncRunner builders, preflight failure, missing-state resume, and resumeCorrelation', function (): void {
    $step = new Step('wait', null, StepTarget::async('receive', 'channels/orders'), new StepFlow(), new StepIo());
    $workflow = new Workflow(
        'wf',
        null,
        null,
        [
            'type' => 'object',
            'required' => ['id'],
            'properties' => [
                'id' => ['type' => 'integer'],
                'tag' => ['type' => 'string', 'default' => 'v1'],
            ],
        ],
        [],
        [$step],
        [],
        [],
        [],
        [],
    );
    $doc = new ArazzoDocument('1.0.0', new Info('T', null, null, '1'), [], [$workflow], new Components([], [], [], []), []);

    $store = new InMemoryExecutionStore();
    $definitions = new InMemoryDefinitionStore();
    $defId = $definitions->save($doc, 'pinned-v1');
    $queue = new SyncQueueDriver();
    $engine = Expression::make();

    $failingPreflightExecutor = new class() implements OperationExecutorPluginInterface
    {
        public function protocol(): string
        {
            return 'noop';
        }

        public function isFallback(): bool
        {
            return false;
        }

        public function supports(Step $step, ArazzoDocument $document): bool
        {
            return false;
        }

        public function preflight(Step $step, ArazzoDocument $document): void {}

        public function execute(Step $step, WorkflowContext $context, ArazzoDocument $document, string $executionId): StepExecutionOutcome
        {
            return StepExecutionOutcome::resolved(200, [], []);
        }
    };

    $async = AsyncRunner::make()
        ->withStore($store)
        ->withDefinitions($definitions)
        ->withQueueDriver($queue)
        ->withLockManager(new InMemoryLockManager())
        ->withEventDispatcher(new SimpleEventDispatcher())
        ->withLogger(new NullLogger())
        ->withTracer(new NullTracer())
        ->withClock(new SystemClock())
        ->withOutputExtractor(new EvaluationOutputExtractor($engine))
        ->withExecutor(new class() implements OperationExecutorPluginInterface
        {
            public function protocol(): string
            {
                return 'noop';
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
        });

    // Missing state on resume throws ExecutionError.
    expect(fn () => $async->resume($doc, 'missing-exec'))->toThrow(ExecutionError::class);

    // Preflight failure on invalid inputs and on unsupported step executor.
    expect(fn () => $async->withExecutor($failingPreflightExecutor)->start($doc, 'wf', []))->toThrow(PreflightFailureException::class);

    // Preflight disabled skips schema validation; explicit pre-saved definitionId is reused.
    $execId = $async->withPolicy(ExecutionPolicy::default()->withPreflight(false))
        ->start($doc, 'wf', [], executionId: 'e_preflight_off', definitionId: $defId);
    expect($execId)->toBe('e_preflight_off');

    // Valid inputs populate defaults through preflight.
    $validExec = $async->start($doc, 'wf', ['id' => 42], executionId: 'e_valid', definitionId: $defId);
    expect($validExec)->toBe('e_valid');

    // resumeCorrelation completes a suspended execution end-to-end.
    $store->saveState('e_corr', [
        'definitionId' => $defId,
        'workflowId' => 'wf',
        'steps' => [],
        'inputs' => [],
        'components' => [],
    ]);
    $store->saveCorrelation('corr_ok', 'e_corr', 'wait', 'channels/orders');

    $async->resumeCorrelation('corr_ok', ['statusCode' => 200, 'body' => ['done' => true]]);

    expect($store->statusOf('e_corr'))->toBe(ExecutionStatus::Succeeded);
});

it('exposes SubWorkflowStepExecutor metadata and preflights target workflow existence', function (): void {
    $sub = new SubWorkflowStepExecutor(
        Mockery::mock(WorkflowExecutor::class),
        Expression::make(),
    );

    $doc = new ArazzoDocument('1.0.0', new Info('T', null, null, '1'), [], [], new Components([], [], [], []), []);

    expect($sub->protocol())->toBe('sub-workflow')
        ->and($sub->isFallback())->toBeFalse()
        ->and(fn () => $sub->preflight(new Step('callChild', null, StepTarget::workflow('missingChild'), new StepFlow(), new StepIo()), $doc))
        ->toThrow(ExecutionException::class);
});
