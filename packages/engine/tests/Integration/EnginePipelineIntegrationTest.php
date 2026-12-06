<?php

declare(strict_types=1);

use Alama\Arazzo\Contracts\Data\EvaluationContext;
use Alama\Arazzo\Contracts\Spec\Action\FailureEndAction;
use Alama\Arazzo\Contracts\Spec\ArazzoDocument;
use Alama\Arazzo\Contracts\Spec\Components;
use Alama\Arazzo\Contracts\Spec\Enum\InteractionMode;
use Alama\Arazzo\Contracts\Spec\Enum\ParameterIn;
use Alama\Arazzo\Contracts\Spec\Enum\StepState;
use Alama\Arazzo\Contracts\Spec\Info;
use Alama\Arazzo\Contracts\Spec\Interaction;
use Alama\Arazzo\Contracts\Spec\Parameter;
use Alama\Arazzo\Contracts\Spec\PayloadReplacement;
use Alama\Arazzo\Contracts\Spec\RequestBody;
use Alama\Arazzo\Contracts\Spec\Reusable;
use Alama\Arazzo\Contracts\Spec\Step;
use Alama\Arazzo\Contracts\Spec\StepFlow;
use Alama\Arazzo\Contracts\Spec\StepIo;
use Alama\Arazzo\Contracts\Spec\StepTarget;
use Alama\Arazzo\Contracts\Spec\Workflow;
use Alama\Arazzo\Contracts\State\ExecutionState;
use Alama\Arazzo\Contracts\State\WorkflowContext;
use Alama\Arazzo\Engine\Execution\IdempotencyKeyInjector;
use Alama\Arazzo\Engine\Execution\RequestCompiler;
use Alama\Arazzo\Engine\Execution\SchemaValidator;
use Alama\Arazzo\Engine\StepStateMachineEngine;
use Alama\Arazzo\Expression\Expression;
use Alama\Arazzo\Runtime\Infrastructure\FileLockStrategy;
use Alama\Arazzo\Runtime\Policy\ExponentialBackoffCalculator;
use Alama\Arazzo\Runtime\Policy\RetryPolicy;
use Alama\Arazzo\Runtime\State\FileStateStore;
use Alama\Arazzo\Runtime\State\StoredWorkflowStateRepository;
use Alama\Arazzo\Runtime\Telemetry\OtelTracer;
use cebe\openapi\spec\Schema;
use GuzzleHttp\Psr7\Request;

it('compiles requests end-to-end with reusable parameters, expression resolution, payload replacement, idempotency, and schema validation', function (): void {
    $expr = Expression::make();
    $compiler = new RequestCompiler($expr);

    $step = new Step(
        stepId: 'createOrder',
        description: 'Creates an order',
        target: StepTarget::http(operationId: 'orders.create'),
        flow: new StepFlow(),
        io: new StepIo(
            parameters: [
                new Reusable(reference: '$components.parameters.authHeader'),
                new Parameter(name: 'orgId', in: ParameterIn::Path, value: '$inputs.orgId'),
                new Parameter(name: 'dryRun', in: ParameterIn::Query, value: '$inputs.dryRun'),
            ],
            requestBody: new RequestBody(
                contentType: 'application/json',
                payload: [
                    'customerId' => 'placeholder',
                    'amount' => 0,
                    'currency' => 'USD',
                ],
                replacements: [
                    new PayloadReplacement(target: '/customerId', value: '$steps.fetchCustomer.outputs.id'),
                    new PayloadReplacement(target: '/amount', value: '$inputs.amount'),
                ],
            ),
        ),
    );

    $doc = new ArazzoDocument(
        arazzo: '1.1.0',
        info: new Info('Orders', null, null, '1.0'),
        sourceDescriptions: [],
        workflows: [new Workflow('orderFlow', null, null, null, [], [$step], [], [], [], [])],
        components: new Components(
            inputs: [],
            parameters: [
                'authHeader' => new Parameter(name: 'Authorization', in: ParameterIn::Header, value: 'Bearer {$inputs.token}'),
            ],
            successActions: [],
            failureActions: [],
        ),
        specificationExtensions: [],
    );

    $wfCtx = new WorkflowContext(
        definitionId: 'def-eng',
        inputs: ['orgId' => 'org-9', 'dryRun' => false, 'token' => 'tok-xyz', 'amount' => 250],
        steps: ['fetchCustomer' => ['outputs' => ['id' => 'cust-7']]],
        workflowId: 'orderFlow',
        executionId: 'exec-eng-1',
    );

    $compiled = $compiler->compile(new EvaluationContext($wfCtx, $step, $doc));
    $payload = $compiled['payload'];

    expect($payload->path)->toBe(['orgId' => 'org-9'])
        ->and($payload->query)->toBe(['dryRun' => false])
        ->and($payload->header)->toBe(['Authorization' => 'Bearer tok-xyz'])
        ->and($payload->body)->toBe([
            'customerId' => 'cust-7',
            'amount' => 250,
            'currency' => 'USD',
        ])
        ->and($payload->bodyMediaType)->toBe('application/json')
        ->and($compiled['resolvedInputs'])->toBe([
            'Authorization' => 'Bearer tok-xyz',
            'orgId' => 'org-9',
            'dryRun' => false,
        ]);

    // Validate compiled body against OpenAPI Schema via SchemaValidator.
    $orderSchema = new Schema([
        'type' => 'object',
        'required' => ['customerId', 'amount', 'currency'],
        'properties' => [
            'customerId' => ['type' => 'string'],
            'amount' => ['type' => 'integer', 'minimum' => 1],
            'currency' => ['type' => 'string', 'enum' => ['USD', 'EUR']],
        ],
    ]);
    expect(SchemaValidator::validate($orderSchema, $payload->body))->toBe([]);
    expect(SchemaValidator::validate($orderSchema, ['customerId' => 123, 'amount' => 0, 'currency' => 'GBP']))->not->toBeEmpty();

    // Inject deterministic idempotency key for mutating POST request (key-order invariant for JSON bodies).
    $injector = new IdempotencyKeyInjector(true, 'Idempotency-Key');
    $reqA = new Request('POST', 'https://orders.test/org-9', ['Content-Type' => 'application/json'], '{"b":2,"a":1}');
    $reqB = new Request('POST', 'https://orders.test/org-9', ['Content-Type' => 'application/json'], '{"a":1,"b":2}');
    $injectedA = $injector->inject($reqA, $step, $wfCtx);
    $injectedB = $injector->inject($reqB, $step, $wfCtx);

    expect($injectedA->key)->not->toBeNull()
        ->and($injectedA->header)->toBe('Idempotency-Key')
        ->and($injectedA->request->getHeaderLine('Idempotency-Key'))->toBe($injectedA->key)
        ->and($injectedB->key)->toBe($injectedA->key);

    // Non-mutating GET request does not receive an idempotency key.
    $getResult = $injector->inject(new Request('GET', 'https://orders.test/org-9'), $step, $wfCtx);
    expect($getResult->key)->toBeNull()
        ->and($getResult->request->hasHeader('Idempotency-Key'))->toBeFalse();
});

it('persists and recovers WorkflowContext on disk via FileStateStore + StoredWorkflowStateRepository with FileLockStrategy exclusivity', function (): void {
    $dir = sys_get_temp_dir().'/arazzo_eng_fs_'.uniqid();
    $stateDir = $dir.'/state';
    $lockDir = $dir.'/locks';
    mkdir($stateDir, 0777, true);
    mkdir($lockDir, 0777, true);

    try {
        $store1 = new FileStateStore($stateDir);
        $repo1 = new StoredWorkflowStateRepository($store1);
        $lockA = new FileLockStrategy($lockDir);
        $lockB = new FileLockStrategy($lockDir);

        $context = new WorkflowContext(
            definitionId: 'def-disk',
            inputs: ['orderId' => 'ord-55', 'count' => 0, 'flag' => false],
            steps: [
                'step1' => [
                    'status' => 'succeeded',
                    'outputs' => ['ref' => 'r-1', 'zero' => 0],
                ],
            ],
            workflowId: 'wfDisk',
            executionId: 'exec-disk-1',
            stepsSpent: 1,
            workflowCallStack: ['wfDisk'],
            skippedSteps: ['optionalStep'],
        );

        // Acquire lockA, verify lockB sees contention via tryAcquire, save state, then release.
        $savedInsideLock = $lockA->acquire('exec-disk-1', 30, function () use ($lockB, $repo1, $context): bool {
            $contended = $lockB->tryAcquire('exec-disk-1', 30);
            $repo1->save('exec-disk-1', $context);

            return $contended;
        });

        expect($savedInsideLock)->toBeFalse();

        // After release, lockB can acquire the same lock cleanly.
        expect($lockB->tryAcquire('exec-disk-1', 30))->toBeTrue();
        $lockB->release('exec-disk-1');

        // Brand-new store & repository instances recover the exact persisted context from disk.
        $store2 = new FileStateStore($stateDir);
        $repo2 = new StoredWorkflowStateRepository($store2);
        $loaded = $repo2->load('exec-disk-1');

        expect($loaded)->toBeInstanceOf(WorkflowContext::class)
            ->and($loaded->getDefinitionId())->toBe('def-disk')
            ->and($loaded->getInputs())->toBe(['orderId' => 'ord-55', 'count' => 0, 'flag' => false])
            ->and($loaded->getStepOutputs('step1'))->toBe(['ref' => 'r-1', 'zero' => 0])
            ->and($loaded->getSkippedSteps())->toBe(['optionalStep'])
            ->and($repo2->loadStepState('exec-disk-1'))->toBe(StepState::Pending);

        // Backward-compat: legacy raw payload without version envelope hydrates cleanly.
        $store2->save('exec-legacy', $context->toArray());
        $legacyLoaded = $repo2->load('exec-legacy');
        expect($legacyLoaded)->not->toBeNull()
            ->and($legacyLoaded->getInputs())->toBe($context->getInputs());

        // Cleanup via delete removes persisted state file.
        $repo2->delete('exec-disk-1');
        expect($repo2->load('exec-disk-1'))->toBeNull();
    } finally {
        foreach ([$stateDir, $lockDir] as $sub) {
            array_map('unlink', glob($sub.'/*') ?: []);
            @rmdir($sub);
        }
        @rmdir($dir);
    }
});

it('drives StepStateMachineEngine transitions, retry backoff policy, and OtelTracer context propagation', function (): void {
    $engine = new StepStateMachineEngine();

    $timeoutAction = new FailureEndAction('onTimeoutEnd', []);
    $cancelAction = new FailureEndAction('onCancelEnd', []);
    $interactionStep = new Step(
        stepId: 'waitApproval',
        description: null,
        target: StepTarget::interaction(new Interaction(mode: InteractionMode::Form, prompt: 'Approve?')),
        flow: new StepFlow(
            onTimeout: [$timeoutAction],
            onCancel: [$cancelAction],
            timeoutDuration: 'PT1M30S',
        ),
        io: new StepIo(),
    );

    $httpStep = new Step(
        stepId: 'callApi',
        description: null,
        target: StepTarget::http(operationId: 'ping'),
        flow: new StepFlow(),
        io: new StepIo(),
    );

    $doc = new ArazzoDocument(
        arazzo: '1.1.0',
        info: new Info('SM', null, null, '1.0'),
        sourceDescriptions: [],
        workflows: [new Workflow('wf', null, null, null, [], [$httpStep, $interactionStep], [], [], [], [])],
        components: new Components([], [], [], []),
        specificationExtensions: [],
    );
    $state = ExecutionState::start('exec-sm', 'def-sm', 'wf');

    // Standard step lifecycle: Pending -> ExecutingRequest -> EvaluatingCriteria -> Completed.
    $h1 = $engine->fire(StepState::Pending, $httpStep, $doc, $state);
    $h2 = $engine->fire($h1->to, $httpStep, $doc, $state);
    $h3 = $engine->fire($h2->to, $httpStep, $doc, $state, criteriaMet: true);
    expect($h1->to)->toBe(StepState::ExecutingRequest)
        ->and($h2->to)->toBe(StepState::EvaluatingCriteria)
        ->and($h3->to)->toBe(StepState::Completed);

    // Interaction step lifecycle: Pending -> AwaitingActorInput -> ActorInputReceived -> Completed.
    $t1 = $engine->fire(StepState::Pending, $interactionStep, $doc, $state);
    $t2 = $engine->fire($t1->to, $interactionStep, $doc, $state);
    $t3 = $engine->fire($t2->to, $interactionStep, $doc, $state, criteriaMet: true);

    expect($t1->to)->toBe(StepState::AwaitingActorInput)
        ->and($t2->to)->toBe(StepState::ActorInputReceived)
        ->and($t3->to)->toBe(StepState::Completed)
        ->and(StepStateMachineEngine::resolveTimeoutSeconds($interactionStep))->toBe(90.0);

    // Timeout and cancellation transitions carry their declared actions.
    $timedOut = $engine->timeout($interactionStep, $doc, $state, StepState::AwaitingActorInput);
    $cancelled = $engine->cancel($interactionStep, $doc, $state, StepState::AwaitingActorInput);
    expect($timedOut->to)->toBe(StepState::Failed)
        ->and($timedOut->actions)->toHaveCount(1)
        ->and($cancelled->to)->toBe(StepState::Cancelled)
        ->and($cancelled->actions)->toHaveCount(1);

    // RetryPolicy + ExponentialBackoffCalculator produce deterministic increasing delays.
    $policy = RetryPolicy::default()->withMaxAttempts(4);
    $calc = new ExponentialBackoffCalculator();
    expect($policy->maxAttempts)->toBe(4)
        ->and($calc->calculate(2.0, 1, 2.0))->toBe(2)
        ->and($calc->calculate(2.0, 2, 2.0))->toBe(4)
        ->and($calc->calculate(2.0, 3, 2.0))->toBe(8);

    // OtelTracer starts/ends spans cleanly and extracts W3C traceparent headers.
    $tracer = new OtelTracer('arazzo.integration.test');
    $span = $tracer->startSpan('engine.step.execute', ['step.id' => 'waitApproval']);
    $span->setAttribute('status', 'ok');
    $span->setStatus(true);
    $span->end();

    $traceparent = '00-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-01';
    $extracted = $tracer->extractContext([
        'traceparent' => $traceparent,
        'tracestate' => 'vendor=1',
    ]);
    expect($extracted)->toBe([
        'traceparent' => $traceparent,
        'tracestate' => 'vendor=1',
    ]);
});
