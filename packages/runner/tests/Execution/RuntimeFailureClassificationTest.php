<?php

declare(strict_types=1);

use Alama\Arazzo\Contracts\Exceptions\ExpressionSyntaxException;
use Alama\Arazzo\Contracts\Spec\ArazzoDocument;
use Alama\Arazzo\Contracts\Spec\Enum\ExecutionStatus;
use Alama\Arazzo\Contracts\State\WorkflowContext;
use Alama\Arazzo\Expression\Expression;
use Alama\Arazzo\Expression\Lexer;
use Alama\Arazzo\Protocol\Http\Execution\DefaultOpenApiExecutor;
use Alama\Arazzo\Protocol\Http\Execution\HostResolver;
use Alama\Arazzo\Protocol\Http\Execution\HttpStepExecutor;
use Alama\Arazzo\Protocol\Http\Execution\ResponseSchemaValidator;
use Alama\Arazzo\Protocol\Http\Execution\StepOutputExtractor;
use Alama\Arazzo\Protocol\Http\Policy\HttpPolicy;
use Alama\Arazzo\Protocol\Http\Policy\OutboundSafetyPolicy;
use Alama\Arazzo\Protocol\Http\Policy\TransferPolicy;
use Alama\Arazzo\Runner\Events\RunFailedEvent;
use Alama\Arazzo\Runner\Events\StepFailedEvent;
use Alama\Arazzo\Runner\Sync\StepExecutor;
use Alama\Arazzo\Runner\Sync\WorkflowEngine;
use Alama\Arazzo\Runner\Sync\WorkflowExecutor;
use Alama\Arazzo\Sources\Resolver\Exceptions\UnresolvableReferenceException;
use Alama\Arazzo\Tests\Conformance\ConformanceHarness;
use Alama\Arazzo\Tests\Support\FakePsr18Client;
use Alama\Arazzo\Tests\Support\RecordingEventDispatcher;
use GuzzleHttp\Psr7\HttpFactory;
use GuzzleHttp\Psr7\Response;

require_once __DIR__.'/../../../protocol-http/tests/Protocol/HttpStepExecutorTest.php';

/**
 * Anonymous harness exposing the protected conformance plumbing so the
 * classification tests can drive the REAL pipeline end-to-end.
 */
$classificationHarness = new class() extends ConformanceHarness
{
    public function run(array $fixture): array
    {
        $this->prepare($fixture);

        return [];
    }

    public function boot(array $fixture): ArazzoDocument
    {
        return $this->prepare($fixture);
    }

    public function sourceRuntime(): object
    {
        return $this->runtime($this->sourceRegistry);
    }

    public function ev(): RecordingEventDispatcher
    {
        return $this->events;
    }

    public function client(): FakePsr18Client
    {
        return $this->http;
    }
};

function requestConstructionFixture(): array
{
    return json_decode((string) file_get_contents(
        __DIR__.'/../Conformance/fixtures/openapi-request-construction.json',
    ), true, 512, JSON_THROW_ON_ERROR);
}

it('carries the offending expression and offset on syntax errors', function (): void {
    try {
        (new Lexer())->tokenize('{unterminated');
        $this->fail('expected ExpressionSyntaxException');
    } catch (ExpressionSyntaxException $e) {
        expect($e->expression)->toBe('{unterminated')
            ->and($e->offset)->toBeGreaterThanOrEqual(0)
            ->and($e->codeId)->toBe('expr.syntax');
    }
});

it('names the source on unresolvable circular source references', function (): void {
    $e = new UnresolvableReferenceException('Circular reference detected when resolving source "api"', 'api');

    expect($e->sourceName)->toBe('api');
});

function classificationHostResolver(): HostResolver
{
    return new class() extends HostResolver
    {
        public function resolveIps(string $host): array
        {
            return ['93.184.216.34'];
        }
    };
}

function classificationHttpPolicy(): HttpPolicy
{
    return HttpPolicy::default()->withSafety(
        OutboundSafetyPolicy::default()->withTransfer(
            TransferPolicy::default()->withAllowUnsafeClient(true),
        ),
    );
}

it('preserves raw body, content type, and transport category on synthetic failures', function () use ($classificationHarness): void {
    $fixture = requestConstructionFixture();
    $document = $classificationHarness->boot($fixture);
    $runtime = $classificationHarness->sourceRuntime();
    $documents = $runtime->document;
    $engine = Expression::make();
    $outputExtractor = new StepOutputExtractor($runtime->operations, $engine);
    $schemaValidator = new ResponseSchemaValidator($runtime->operations);

    $executor = new HttpStepExecutor(
        (new DefaultOpenApiExecutor($classificationHarness->client(), new HttpFactory(), policy: classificationHttpPolicy()))->withHostResolver(classificationHostResolver()),
        $runtime->operations,
        $engine,
        $outputExtractor,
        $schemaValidator,
    );

    $step = $document->firstWorkflow()->firstStep();
    $context = new WorkflowContext(
        definitionId: $document->firstWorkflow()->workflowId,
        inputs: $fixture['inputs'],
        workflowId: $document->firstWorkflow()->workflowId,
        executionId: 'exec_classification',
    );

    // 1. Transport failure -> synthetic 500 tagged as transport.
    // (own client so the scripted fixture response cannot be consumed first)
    $failingHttp = new FakePsr18Client();
    $failingHttp->failWith(new RuntimeException('connection refused'));

    $executor = new HttpStepExecutor(
        (new DefaultOpenApiExecutor($failingHttp, new HttpFactory(), policy: classificationHttpPolicy()))->withHostResolver(classificationHostResolver()),
        $runtime->operations,
        $engine,
        $outputExtractor,
        $schemaValidator,
    );

    $outcome = $executor->execute($step, $context, $document, 'exec_classification');

    expect($outcome->statusCode)->toBeNull()
        ->and($outcome->isFailed())->toBeTrue()
        ->and($outcome->failureCategory)->toBe('transport')
        ->and($outcome->exception)->toBeInstanceOf(RuntimeException::class)
        ->and($outcome->responseBody['error'] ?? null)->toContain('refused');

    // 2. Successful response retains the raw payload and content type.
    $ok = json_decode((string) file_get_contents(__DIR__.'/../Conformance/fixtures/goto-on-failure.json'), true);
    expect($ok)->not->toBeNull();

    $http2 = new FakePsr18Client();
    $http2->enqueue(new Response(200, ['Content-Type' => 'application/json'], '{"city":"paris"}'));

    $executor2 = new HttpStepExecutor(
        (new DefaultOpenApiExecutor($http2, new HttpFactory(), policy: classificationHttpPolicy()))->withHostResolver(classificationHostResolver()),
        $runtime->operations,
        $engine,
        $outputExtractor,
        $schemaValidator,
    );

    $outcome2 = $executor2->execute($step, $context, $document, 'exec_classification');

    expect($outcome2->rawBody)->toBe('{"city":"paris"}')
        ->and($outcome2->contentType)->toBe('application/json');
});

it('classifies unmet-criteria failures on step events while keeping execution faults distinct', function () use ($classificationHarness): void {
    $fixture = json_decode((string) file_get_contents(__DIR__.'/../Conformance/fixtures/goto-on-failure.json'), true);
    $document = $classificationHarness->boot($fixture);
    $runtime = $classificationHarness->sourceRuntime();
    $documents = $runtime->document;
    $engine = Expression::make();
    $outputExtractor = new StepOutputExtractor($runtime->operations, $engine);
    $schemaValidator = new ResponseSchemaValidator($runtime->operations);

    foreach ($fixture['responses'] as $response) {
        $classificationHarness->client()->enqueue(new Response((int) $response['status'], [], json_encode($response['body'] ?? new stdClass())));
    }

    $httpPlugin = new HttpStepExecutor(
        (new DefaultOpenApiExecutor($classificationHarness->client(), new HttpFactory(), policy: classificationHttpPolicy()))->withHostResolver(classificationHostResolver()),
        $runtime->operations,
        $engine,
        $outputExtractor,
        $schemaValidator,
        strictDefault: false,
    );

    $executor = new WorkflowExecutor(
        new StepExecutor($engine, localExecutors: [$httpPlugin]),
        new WorkflowEngine($engine),
        events: $classificationHarness->ev(),
    );

    $result = $executor->execute($document->firstWorkflow(), $document, []);

    $categories = [];
    foreach ($classificationHarness->ev()->events as $event) {
        if ($event instanceof StepFailedEvent || $event instanceof RunFailedEvent) {
            $categories[] = [$event::class, $event->category];
        }
    }

    // The goto-on-failure fixture recovers, so only a criteria step
    // failure is expected - never a run-level one.
    expect($result->status)->toBe(ExecutionStatus::Succeeded)
        ->and($categories)->toContain([StepFailedEvent::class, 'criteria'])
        ->and($categories)->not->toContain([RunFailedEvent::class, 'criteria'])
        // Defaults stay stable for consumers.
        ->and((new StepFailedEvent('e', 'w', 's', new RuntimeException('x'), new DateTimeImmutable()))->category)->toBe('execution')
        ->and((new RunFailedEvent('e', 'w', new RuntimeException('x'), new DateTimeImmutable()))->category)->toBe('execution');
});
