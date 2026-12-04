<?php

declare(strict_types=1);

namespace Alama\Arazzo\Tests\Execution;

use Alama\Arazzo\Contracts\Data\EvaluationContext;
use Alama\Arazzo\Contracts\Interfaces\ExpressionInterface;
use Alama\Arazzo\Contracts\Spec\ArazzoDocument;
use Alama\Arazzo\Contracts\Spec\Components;
use Alama\Arazzo\Contracts\Spec\Enum\ParameterIn;
use Alama\Arazzo\Contracts\Spec\Enum\SourceType;
use Alama\Arazzo\Contracts\Spec\Enum\SpecVersion;
use Alama\Arazzo\Contracts\Spec\Info;
use Alama\Arazzo\Contracts\Spec\OpenApiPayload;
use Alama\Arazzo\Contracts\Spec\Parameter;
use Alama\Arazzo\Contracts\Spec\PayloadReplacement;
use Alama\Arazzo\Contracts\Spec\RequestBody;
use Alama\Arazzo\Contracts\Spec\SourceDescription;
use Alama\Arazzo\Contracts\Spec\Step;
use Alama\Arazzo\Contracts\Spec\StepFactory;
use Alama\Arazzo\Contracts\Spec\StepFlow;
use Alama\Arazzo\Contracts\Spec\StepIo;
use Alama\Arazzo\Contracts\State\WorkflowContext;
use Alama\Arazzo\Engine\Exceptions\ExecutionException;
use Alama\Arazzo\Engine\Execution\RequestCompiler;
use Alama\Arazzo\Expression\Expression;
use Closure;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;

function requestCompilerDocument(): ArazzoDocument
{
    return new ArazzoDocument(
        arazzo: '1.0.0',
        info: new Info('Test', null, null, '1.0.0'),
        sourceDescriptions: [],
        workflows: [],
        components: new Components([], [], [], []),
        specificationExtensions: [],
    );
}

function requestCompilerFor(ExpressionInterface $criteriaEngine): RequestCompiler
{
    return new RequestCompiler($criteriaEngine);
}

function requestCompilerStub(): RequestCompiler
{
    return requestCompilerFor(\Mockery::mock(ExpressionInterface::class));
}

function requestCompilerStep(array $parameters, ?RequestBody $requestBody = null): Step
{
    return StepFactory::http(
        stepId: 'step-a',
        description: null,
        flow: new StepFlow(),
        io: new StepIo(parameters: $parameters, requestBody: $requestBody),
        operationId: 'op',
    );
}

it('routes each parameter into the payload bucket its location names', function (): void {
    $engine = \Mockery::mock(ExpressionInterface::class);
    $engine->shouldReceive('resolveValue')->andReturnUsing(
        static fn (string $value): string => match ($value) {
            '{$inputs.p}' => 'path-value',
            '{$inputs.q}' => 'query-value',
            '{$inputs.h}' => 'header-value',
            '{$inputs.a}' => 'auto-value',
            default => $value,
        },
    );

    $step = requestCompilerStep([
        new Parameter('p', ParameterIn::Path, '{$inputs.p}'),
        new Parameter('q', ParameterIn::Query, '{$inputs.q}'),
        new Parameter('h', ParameterIn::Header, '{$inputs.h}'),
        new Parameter('a', ParameterIn::Body, '{$inputs.a}'),
    ]);

    $result = requestCompilerFor($engine)->compile(new EvaluationContext(new WorkflowContext('def-1'), $step, requestCompilerDocument()));

    expect($result['payload']->path)->toBe(['p' => 'path-value'])
        ->and($result['payload']->query)->toBe(['q' => 'query-value'])
        ->and($result['payload']->header)->toBe(['h' => 'header-value'])
        ->and($result['payload']->auto)->toBe(['a' => 'auto-value'])
        ->and($result['payload']->body)->toBeNull();
});

it('records every resolved value under its parameter name', function (): void {
    $engine = \Mockery::mock(ExpressionInterface::class);
    $engine->shouldReceive('resolveValue')->andReturnUsing(
        static fn (string $value): string => str_replace(['{$inputs.', '}'], '', $value),
    );

    $step = requestCompilerStep([
        new Parameter('first', ParameterIn::Query, '{$inputs.first}'),
        new Parameter('second', ParameterIn::Query, '{$inputs.second}'),
    ]);

    $result = requestCompilerFor($engine)->compile(new EvaluationContext(new WorkflowContext('def-1'), $step, requestCompilerDocument()));

    expect($result['resolvedInputs'])->toBe(['first' => 'first', 'second' => 'second']);
});

it('resolves payload replacements into the body through the callback it hands the engine', function (): void {
    $engine = \Mockery::mock(ExpressionInterface::class);
    $engine->shouldReceive('resolveValue')
        ->once()
        ->with('{$inputs.amount}', \Mockery::on(static fn (mixed $ctx): bool => $ctx instanceof EvaluationContext && $ctx->step instanceof Step && $ctx->currentStepId === 'step-a' && $ctx->document instanceof ArazzoDocument))
        ->andReturn('100');

    // Stand in for the engine: drive the replacement the way it would, so this
    // asserts the compiler wired its own resolver into the callback position.
    $engine->shouldReceive('replacePayload')
        ->once()
        ->with(\Mockery::type(Step::class), ['amount' => 0], \Mockery::type(Closure::class), \Mockery::type(WorkflowContext::class))
        ->andReturnUsing(static function (Step $step, array $body, Closure $resolve, WorkflowContext $context): array {
            $replacement = $step->io->requestBody->replacements[0];

            return [$replacement->target => $resolve($replacement)];
        });

    $step = requestCompilerStep([], new RequestBody(
        contentType: 'application/json',
        payload: ['amount' => 0],
        replacements: [new PayloadReplacement('/amount', '{$inputs.amount}')],
    ));

    $result = requestCompilerFor($engine)->compile(new EvaluationContext(new WorkflowContext('def-1'), $step, requestCompilerDocument()));

    expect($result['payload']->body)->toBe(['/amount' => '100']);
});

it('resolves runtime expressions in payload body values before replacements', function (): void {
    $engine = \Mockery::mock(ExpressionInterface::class);
    $engine->shouldReceive('resolveValue')->andReturnUsing(
        static fn (string $value): mixed => match ($value) {
            '$inputs.name' => 'Rex',
            '$inputs.tag' => 'friendly',
            default => $value,
        },
    );
    $engine->shouldReceive('replacePayload')
        ->once()
        ->with(
            \Mockery::type(Step::class),
            [
                'name' => 'Rex',
                'status' => 'available',
                'tags' => ['friendly', 'fixed'],
                'count' => 2,
                'active' => true,
                'note' => null,
            ],
            \Mockery::type(Closure::class),
            \Mockery::type(WorkflowContext::class),
        )
        ->andReturnUsing(static fn (Step $step, array $body): array => $body);

    $step = requestCompilerStep([], new RequestBody(
        contentType: 'application/json',
        payload: [
            'name' => '$inputs.name',
            'status' => 'available',
            'tags' => ['$inputs.tag', 'fixed'],
            'count' => 2,
            'active' => true,
            'note' => null,
        ],
        replacements: [],
    ));

    $result = requestCompilerFor($engine)->compile(new EvaluationContext(new WorkflowContext('def-1'), $step, requestCompilerDocument()));

    expect($result['payload']->body)->toBe([
        'name' => 'Rex',
        'status' => 'available',
        'tags' => ['friendly', 'fixed'],
        'count' => 2,
        'active' => true,
        'note' => null,
    ]);
});

// `$bodyData === [] ? null : $bodyData` collapses an empty replacement result
// to a null body. A document with `requestBody.payload: {}` and no replacements
// reaches it for real: the engine is handed [] and hands [] straight back.
it('keeps the body null when the engine returns an empty replacement result', function (): void {
    $engine = \Mockery::mock(ExpressionInterface::class);
    $engine->shouldReceive('replacePayload')->once()->andReturn([]);

    $step = requestCompilerStep([], new RequestBody(
        contentType: 'application/json',
        payload: [],
        replacements: [],
    ));

    $result = requestCompilerFor($engine)->compile(new EvaluationContext(new WorkflowContext('def-1'), $step, requestCompilerDocument()));

    expect($result['payload']->body)->toBeNull();
});

it('builds the canonical request record from the request and the payload', function (): void {
    $request = new Request('POST', 'https://api.example.com/charges?expand=true', ['X-Trace' => 'abc'], '{"amount":100}');

    $record = requestCompilerStub()->requestRecord($request, new OpenApiPayload(
        path: ['id' => 'ch_1'],
        body: ['amount' => 100],
    ));

    expect($record['method'])->toBe('POST')
        ->and($record['url'])->toBe('https://api.example.com/charges?expand=true')
        ->and($record['query'])->toBe(['expand' => 'true'])
        ->and($record['path'])->toBe(['id' => 'ch_1'])
        // Guzzle derives Host from the URI and stores it first.
        ->and($record['headers'])->toBe(['Host' => 'api.example.com', 'X-Trace' => 'abc'])
        ->and($record['body'])->toBe(['amount' => 100]);
});

it('tolerates a null captured request in the canonical record', function (): void {
    $record = requestCompilerStub()->requestRecord(null, new OpenApiPayload());

    expect($record['method'])->toBeNull()
        ->and($record['url'])->toBe('')
        ->and($record['query'])->toBe([])
        ->and($record['path'])->toBe([])
        ->and($record['headers'])->toBe([])
        ->and($record['body'])->toBe([]);
});

it('falls back to an empty body when the payload is not an array', function (): void {
    $record = requestCompilerStub()->requestRecord(null, new OpenApiPayload(body: 'raw text'));

    expect($record['body'])->toBe([]);
});

it('decodes a JSON response and reports its canonical fields', function (): void {
    $response = new Response(201, ['Content-Type' => 'application/json'], '{"id":"ch_1"}');

    $decoded = requestCompilerStub()->decodeResponse($response);

    expect($decoded['statusCode'])->toBe(201)
        ->and($decoded['contentType'])->toBe('application/json')
        ->and($decoded['body'])->toBe(['id' => 'ch_1'])
        ->and($decoded['rawBody'])->toBe('{"id":"ch_1"}')
        ->and($decoded['headers'])->toHaveKey('Content-Type');
});

it('falls back to an empty body when the response is not JSON', function (): void {
    $decoded = requestCompilerStub()->decodeResponse(new Response(500, [], 'upstream exploded'));

    expect($decoded['statusCode'])->toBe(500)
        ->and($decoded['body'])->toBe([])
        ->and($decoded['rawBody'])->toBe('upstream exploded')
        ->and($decoded['contentType'])->toBe('');
});

it('flattens multi-value headers and skips non-string keys', function (): void {
    $flat = RequestCompiler::flattenHeaders([
        'X-Multi' => ['a', 'b'],
        'X-Single' => ['only'],
        'X-Skipped' => 'not-an-array',
    ]);

    expect($flat)->toBe(['X-Multi' => 'a, b', 'X-Single' => 'only']);
});

it('forwards $document when resolving parameters, body strings, and payload replacements', function (): void {
    $document = new ArazzoDocument(
        arazzo: '1.1.0',
        info: new Info(title: 'Doc Forward', summary: null, description: null, version: '1.0.0'),
        sourceDescriptions: [
            new SourceDescription(name: 'billing', url: 'https://billing.example.com/openapi.yaml', type: SourceType::Openapi),
        ],
        workflows: [],
        components: new Components(inputs: [], parameters: [], successActions: [], failureActions: []),
        specificationExtensions: [],
        specVersion: SpecVersion::V1_1,
        self: 'https://example.com/flows/checkout.arazzo.yaml',
    );

    $step = StepFactory::http(
        'charge',
        null,
        new StepFlow(),
        new StepIo(
            parameters: [
                new Parameter('X-Self', ParameterIn::Header, '{$self}'),
            ],
            requestBody: new RequestBody(
                contentType: 'application/json',
                payload: ['sourceUrl' => '{$sourceDescriptions.billing.url}', 'doc' => 'placeholder'],
                replacements: [
                    new PayloadReplacement('/doc', '{$self}'),
                ],
            ),
        ),
        operationId: 'billing.charge',
    );

    $compiled = (new RequestCompiler(Expression::create()))->compile(new EvaluationContext(new WorkflowContext('def_1'), $step, $document));

    expect($compiled['payload']->header['X-Self'])->toBe('https://example.com/flows/checkout.arazzo.yaml')
        ->and($compiled['payload']->body)->toBe([
            'sourceUrl' => 'https://billing.example.com/openapi.yaml',
            'doc' => 'https://example.com/flows/checkout.arazzo.yaml',
        ]);
});

it('throws ExecutionException when compile() receives an EvaluationContext missing step or document', function (): void {
    $compiler = new RequestCompiler(Expression::create());
    $workflowContext = new WorkflowContext('def_1');
    $step = requestCompilerStep([]);

    expect(fn () => $compiler->compile(new EvaluationContext($workflowContext, 'step-a', requestCompilerDocument())))
        ->toThrow(ExecutionException::class, "Request compilation requires 'step' on EvaluationContext.")
        ->and(fn () => $compiler->compile(new EvaluationContext($workflowContext, $step)))
        ->toThrow(ExecutionException::class, "Request compilation requires 'document' on EvaluationContext.");
});
