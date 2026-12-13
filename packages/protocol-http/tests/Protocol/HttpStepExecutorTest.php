<?php

declare(strict_types=1);

namespace Alama\Arazzo\Tests\Protocol\Http\Protocol;

use Alama\Arazzo\Contracts\Data\EvaluationContext;
use Alama\Arazzo\Contracts\Exceptions\SchemaValidationException;
use Alama\Arazzo\Contracts\Interfaces\OutputExtractorInterface;
use Alama\Arazzo\Contracts\Interfaces\RequestValidatorInterface;
use Alama\Arazzo\Contracts\Interfaces\ResponseValidatorInterface;
use Alama\Arazzo\Contracts\Policy\Credential;
use Alama\Arazzo\Contracts\Policy\SourcePolicy;
use Alama\Arazzo\Contracts\Spec\ArazzoDocument;
use Alama\Arazzo\Contracts\Spec\Components;
use Alama\Arazzo\Contracts\Spec\Enum\ParameterIn;
use Alama\Arazzo\Contracts\Spec\Enum\SourceType;
use Alama\Arazzo\Contracts\Spec\Expression as SpecExpression;
use Alama\Arazzo\Contracts\Spec\Info;
use Alama\Arazzo\Contracts\Spec\Interfaces\WorkflowContextInterface;
use Alama\Arazzo\Contracts\Spec\NormalizedOpenApiOperation;
use Alama\Arazzo\Contracts\Spec\OpenApiPayload;
use Alama\Arazzo\Contracts\Spec\Parameter;
use Alama\Arazzo\Contracts\Spec\ResolvedOperation;
use Alama\Arazzo\Contracts\Spec\SourceDescription;
use Alama\Arazzo\Contracts\Spec\SourceDocument;
use Alama\Arazzo\Contracts\Spec\Step;
use Alama\Arazzo\Contracts\Spec\StepFactory;
use Alama\Arazzo\Contracts\Spec\StepFlow;
use Alama\Arazzo\Contracts\Spec\StepIo;
use Alama\Arazzo\Contracts\Spec\StepTarget;
use Alama\Arazzo\Contracts\State\WorkflowContext;
use Alama\Arazzo\Engine\Execution\IdempotencyKeyInjector;
use Alama\Arazzo\Expression\Expression;
use Alama\Arazzo\Protocol\Http\Exceptions\RateLimitExceededException;
use Alama\Arazzo\Protocol\Http\Execution\HttpStepExecutor;
use Alama\Arazzo\Protocol\Http\Execution\Interfaces\OpenApiExecutorInterface;
use Alama\Arazzo\Protocol\Http\HttpProtocol;
use Alama\Arazzo\Protocol\Http\Policy\HttpPolicy;
use Alama\Arazzo\Protocol\Http\Policy\OutboundSafetyPolicy;
use Alama\Arazzo\Protocol\Http\Policy\TransferPolicy;
use Alama\Arazzo\Protocol\Http\Resolver\OpenApiOperationHandle;
use Alama\Arazzo\Protocol\Http\Resolver\OpenApiOperationResolver;
use Alama\Arazzo\Sources\Sources;
use Alama\Arazzo\Tests\Expression\Support\TestExpression;
use cebe\openapi\spec\OpenApi;
use cebe\openapi\spec\Operation;
use GuzzleHttp\Psr7\HttpFactory;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Mockery;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

class HttpStepExecutorMockEngine extends TestExpression
{
    public function evaluate(SpecExpression $expression, EvaluationContext $context): mixed
    {
        return $expression->raw;
    }
}

class HttpStepExecutorMockOpenApiExecutor implements OpenApiExecutorInterface
{
    public function __construct(private ResponseInterface $response) {}

    public function execute(
        OpenApiOperationHandle $resolvedOperation,
        OpenApiPayload $payload,
        ?callable $requestInterceptor = null,
        ?float $timeoutSeconds = null,
        ?SourcePolicy $sourcePolicy = null,
    ): ResponseInterface {
        if ($requestInterceptor) {
            $requestInterceptor(new Request('GET', 'http://localhost/thing'));
        }

        return $this->response;
    }
}

function createMockDocumentResolver(): OpenApiOperationResolver
{
    $mock = Mockery::mock(OpenApiOperationResolver::class);
    $mock->shouldReceive('resolve')->andReturn(new OpenApiOperationHandle(
        new ResolvedOperation(
            source: new SourceDescription('test-src', 'http://example.com/openapi.json', SourceType::Openapi),
            normalized: new NormalizedOpenApiOperation(path: '/rides', method: 'get'),
            rpcProtocol: null,
            operationName: null,
            rpcMethod: null,
            graphqlOperation: null,
            interaction: null,
        ),
        new OpenApi([]),
        new Operation([]),
    ));

    return $mock;
}

function createTestDocument(): ArazzoDocument
{
    return new ArazzoDocument(
        arazzo: '1.0.0',
        info: new Info('Test', null, 'desc', '1.0.0'),
        sourceDescriptions: [new SourceDescription('test-src', 'http://example.com/openapi.json', SourceType::Openapi)],
        workflows: [],
        components: new Components([], [], [], []),
        specificationExtensions: [],
    );
}

function httpStepExecutorDocument(): ArazzoDocument
{
    return new ArazzoDocument(
        '1.0.0',
        new Info('T', null, null, '1'),
        [new SourceDescription('test', 'test.json', SourceType::Openapi)],
        [],
        new Components([], [], [], []),
        [],
    );
}

it('supports a step with no action set', function (): void {
    $executor = new HttpStepExecutor(
        new HttpStepExecutorMockOpenApiExecutor(new Response(200)),
        createMockDocumentResolver(),
        new HttpStepExecutorMockEngine(),
        Mockery::mock(OutputExtractorInterface::class),
        Mockery::mock(ResponseValidatorInterface::class),
    );
    $step = new Step('s1', null, new StepTarget(), new StepFlow(), new StepIo());

    expect($executor->supports($step, httpStepExecutorDocument()))->toBeTrue();
});

it('does not support a step with an action set', function (): void {
    $executor = new HttpStepExecutor(
        new HttpStepExecutorMockOpenApiExecutor(new Response(200)),
        createMockDocumentResolver(),
        new HttpStepExecutorMockEngine(),
        Mockery::mock(OutputExtractorInterface::class),
        Mockery::mock(ResponseValidatorInterface::class),
    );
    $step = new Step('s1', null, new StepTarget(action: 'send'), new StepFlow(), new StepIo());

    expect($executor->supports($step, httpStepExecutorDocument()))->toBeFalse();
});

it('executes the request and returns a resolved outcome with statusCode/outputs/body', function (): void {
    $response = new Response(201, [], json_encode(['id' => 42]));
    $openApiExecutor = new HttpStepExecutorMockOpenApiExecutor($response);
    $outputExtractor = Mockery::mock(OutputExtractorInterface::class);
    $outputExtractor->shouldReceive('extractOutputs')->andReturnUsing(function (Step $step, WorkflowContextInterface $context): array {
        return ['echoedBody' => $context->getSteps()[$step->stepId]['response']['body'] ?? null];
    });
    $executor = new HttpStepExecutor(
        $openApiExecutor,
        createMockDocumentResolver(),
        new HttpStepExecutorMockEngine(),
        $outputExtractor,
        Mockery::mock(ResponseValidatorInterface::class),
        strictDefault: false,
    );

    $step = new Step('s1', null, new StepTarget(), new StepFlow(), new StepIo());
    $context = new WorkflowContext('def_1', [], [], [], 'wf_1', 'exec_1');

    $outcome = $executor->execute($step, $context, httpStepExecutorDocument(), 'exec_1');

    expect($outcome->suspended)->toBeFalse();
    expect($outcome->statusCode)->toBe(201);
    expect($outcome->responseBody)->toBe(['id' => 42]);
    expect($outcome->outputs)->toBe(['echoedBody' => ['id' => 42]]);
});

it('stores the response on the context before calling extractOutputs, fixing the stale-context ordering bug', function (): void {
    $response = new Response(200, [], json_encode(['x' => 1]));
    $openApiExecutor = new HttpStepExecutorMockOpenApiExecutor($response);
    $lastContext = null;
    $outputExtractor = Mockery::mock(OutputExtractorInterface::class);
    $outputExtractor->shouldReceive('extractOutputs')->andReturnUsing(function (Step $step, WorkflowContextInterface $context) use (&$lastContext): array {
        $lastContext = $context;

        return [];
    });
    $executor = new HttpStepExecutor(
        $openApiExecutor,
        createMockDocumentResolver(),
        new HttpStepExecutorMockEngine(),
        $outputExtractor,
        Mockery::mock(ResponseValidatorInterface::class),
        strictDefault: false,
    );

    $step = new Step('s1', null, new StepTarget(), new StepFlow(), new StepIo());
    $context = new WorkflowContext('def_1');

    $executor->execute($step, $context, httpStepExecutorDocument(), 'exec_1');

    expect($lastContext->getSteps()['s1']['response']['body'])->toBe(['x' => 1]);
});

it('validates response schema and fails fast on failure', function (): void {
    $validator = Mockery::mock(ResponseValidatorInterface::class);
    $validator->shouldReceive('validateResponseSchema')->once()->andThrow(
        new SchemaValidationException('sync-step', [['path' => '/', 'message' => 'bad schema']]),
    );
    $outputExtractor = Mockery::mock(OutputExtractorInterface::class);
    $outputExtractor->shouldReceive('extractOutputs')->never();

    $openApiExecutor = Mockery::mock(OpenApiExecutorInterface::class);
    $openApiExecutor->shouldReceive('execute')->andReturnUsing(function ($resolved, $payload, $interceptor) {
        if ($interceptor) {
            $interceptor(new Request('GET', '/'));
        }

        return new Response(200, [], '{"bad": true}');
    });

    $executor = new HttpStepExecutor(
        $openApiExecutor,
        createMockDocumentResolver(),
        Expression::make(),
        $outputExtractor,
        $validator,
        true, // strict default
    );
    $step = StepFactory::http(
        stepId: 'sync-step',
        description: null,
        flow: new StepFlow(strictValidation: true),
        io: new StepIo(),
        operationId: 'op',
    );

    $document = httpStepExecutorDocument();

    try {
        $executor->execute($step, new WorkflowContext('wf_1'), $document, 'exec_1');
        $this->fail('Expected exception');
    } catch (SchemaValidationException $e) {
        expect($e->stepId)->toBe('sync-step');
    }
});

it('validates response schema by default when the step does not opt out', function (): void {
    $validator = Mockery::mock(ResponseValidatorInterface::class);
    $validator->shouldReceive('validateResponseSchema')->once()->andThrow(
        new SchemaValidationException('default-step', [['path' => '/', 'message' => 'bad schema']]),
    );
    $outputExtractor = Mockery::mock(OutputExtractorInterface::class);
    $outputExtractor->shouldReceive('extractOutputs')->never();

    $openApiExecutor = Mockery::mock(OpenApiExecutorInterface::class);
    $openApiExecutor->shouldReceive('execute')->andReturnUsing(function ($resolved, $payload, $interceptor) {
        if ($interceptor) {
            $interceptor(new Request('GET', '/'));
        }

        return new Response(200, [], '{"bad": true}');
    });

    $executor = new HttpStepExecutor(
        $openApiExecutor,
        createMockDocumentResolver(),
        Expression::make(),
        $outputExtractor,
        $validator,
    );
    $step = StepFactory::http(
        stepId: 'default-step',
        description: null,
        flow: new StepFlow(),
        io: new StepIo(),
        operationId: 'op',
    );

    try {
        $executor->execute($step, new WorkflowContext('wf_1'), httpStepExecutorDocument(), 'exec_1');
        $this->fail('Expected exception');
    } catch (SchemaValidationException $e) {
        expect($e->stepId)->toBe('default-step');
    }
});

it('forwards active SourcePolicy timeout and strictValidation override to executor and schema validator', function (): void {
    $capturedTimeout = null;
    $capturedPolicy = null;

    $openApiExecutor = Mockery::mock(OpenApiExecutorInterface::class);
    $openApiExecutor->shouldReceive('execute')->andReturnUsing(function ($resolved, $payload, $interceptor, $timeout, $policy) use (&$capturedTimeout, &$capturedPolicy) {
        $capturedTimeout = $timeout;
        $capturedPolicy = $policy;
        if ($interceptor) {
            $interceptor(new Request('GET', '/'));
        }

        return new Response(200, ['Content-Type' => 'application/json'], '{"ok":true}');
    });

    $validator = Mockery::mock(ResponseValidatorInterface::class);
    $validator->shouldReceive('validateResponseSchema')->never();

    $outputExtractor = Mockery::mock(OutputExtractorInterface::class);
    $outputExtractor->shouldReceive('extractOutputs')->andReturn([]);

    $executor = new HttpStepExecutor(
        $openApiExecutor,
        createMockDocumentResolver(),
        new HttpStepExecutorMockEngine(),
        $outputExtractor,
        $validator,
        strictDefault: true,
    );

    $sourcePolicy = SourcePolicy::default()
        ->withTimeoutSeconds(9.5)
        ->withStrictValidation(false);

    $context = (new WorkflowContext('wf_1'))->withActiveSourcePolicy($sourcePolicy);
    $step = StepFactory::http('policy-step', null, new StepFlow(), new StepIo(), operationId: 'op');

    $outcome = $executor->execute($step, $context, httpStepExecutorDocument(), 'exec_1');

    expect($outcome->statusCode)->toBe(200)
        ->and($capturedTimeout)->toBe(9.5)
        ->and($capturedPolicy)->toBe($sourcePolicy)
        ->and($executor->protocol())->toBe('http')
        ->and($executor->isFallback())->toBeTrue();

    // Step-level timeout (in ms) overrides SourcePolicy timeout and IdempotencyKeyInjector runs when configured
    $injectedExecutor = new HttpStepExecutor(
        $openApiExecutor,
        createMockDocumentResolver(),
        new HttpStepExecutorMockEngine(),
        $outputExtractor,
        $validator,
        strictDefault: false,
        injector: new IdempotencyKeyInjector(true, 'Idempotency-Key'),
    );
    $stepWithTimeout = StepFactory::http('t-step', null, new StepFlow(timeout: 2500), new StepIo(), operationId: 'op');
    $injectedExecutor->execute($stepWithTimeout, $context, httpStepExecutorDocument(), 'exec_1');

    expect($capturedTimeout)->toBe(2.5);
});

it('validates outbound request schema and fails fast without calling transport when strict', function (): void {
    $requestValidator = Mockery::mock(RequestValidatorInterface::class);
    $requestValidator->shouldReceive('validateRequest')->once()->andThrow(
        SchemaValidationException::forRequestStep('req-fail-step', [['path' => '/body/name', 'message' => "expected type 'string', got int"]]),
    );

    $openApiExecutor = Mockery::mock(OpenApiExecutorInterface::class);
    $openApiExecutor->shouldReceive('execute')->never(); // Zero transport calls!

    $responseValidator = Mockery::mock(ResponseValidatorInterface::class);
    $responseValidator->shouldReceive('validateResponseSchema')->never();

    $outputExtractor = Mockery::mock(OutputExtractorInterface::class);
    $outputExtractor->shouldReceive('extractOutputs')->never();

    $executor = new HttpStepExecutor(
        $openApiExecutor,
        createMockDocumentResolver(),
        new HttpStepExecutorMockEngine(),
        $outputExtractor,
        $responseValidator,
        strictDefault: true,
        requestValidator: $requestValidator,
    );

    $step = StepFactory::http('req-fail-step', null, new StepFlow(strictValidation: true), new StepIo(), operationId: 'op');

    try {
        $executor->execute($step, new WorkflowContext('wf_1'), httpStepExecutorDocument(), 'exec_1');
        $this->fail('Expected SchemaValidationException');
    } catch (SchemaValidationException $e) {
        expect($e->stepId)->toBe('req-fail-step')
            ->and($e->getMessage())->toContain("Request schema validation failed for step 'req-fail-step'")
            ->and($e->violations[0]['path'])->toBe('/body/name');
    }
});

it('skips outbound request validation when strictValidation is false (lenient mode)', function (): void {
    $requestValidator = Mockery::mock(RequestValidatorInterface::class);
    $requestValidator->shouldReceive('validateRequest')->never();

    $openApiExecutor = Mockery::mock(OpenApiExecutorInterface::class);
    $openApiExecutor->shouldReceive('execute')->once()->andReturn(new Response(200, [], '{}'));

    $responseValidator = Mockery::mock(ResponseValidatorInterface::class);
    $responseValidator->shouldReceive('validateResponseSchema')->never();

    $outputExtractor = Mockery::mock(OutputExtractorInterface::class);
    $outputExtractor->shouldReceive('extractOutputs')->andReturn([]);

    $executor = new HttpStepExecutor(
        $openApiExecutor,
        createMockDocumentResolver(),
        new HttpStepExecutorMockEngine(),
        $outputExtractor,
        $responseValidator,
        strictDefault: true,
        requestValidator: $requestValidator,
    );

    $step = StepFactory::http('lenient-step', null, new StepFlow(strictValidation: false), new StepIo(), operationId: 'op');

    $outcome = $executor->execute($step, new WorkflowContext('wf_1'), httpStepExecutorDocument(), 'exec_1');

    expect($outcome->statusCode)->toBe(200);
});

it('returns a typed failed outcome with null statusCode when OpenApiExecutor throws RateLimitExceededException', function (): void {
    $throwingExecutor = new class() implements OpenApiExecutorInterface
    {
        public function execute(
            OpenApiOperationHandle $operation,
            OpenApiPayload $payload,
            ?callable $requestInterceptor = null,
            ?float $timeoutSeconds = null,
            ?SourcePolicy $sourcePolicy = null,
        ): ResponseInterface {
            throw RateLimitExceededException::rateLimited('api.example.com', 10.0);
        }
    };

    $executor = new HttpStepExecutor(
        $throwingExecutor,
        createMockDocumentResolver(),
        new HttpStepExecutorMockEngine(),
        Mockery::mock(OutputExtractorInterface::class),
        Mockery::mock(ResponseValidatorInterface::class),
        strictDefault: false,
    );

    $step = new Step('s1', null, new StepTarget(), new StepFlow(), new StepIo());
    $context = new WorkflowContext('def_1', [], [], [], 'wf_1', 'exec_1');

    $outcome = $executor->execute($step, $context, httpStepExecutorDocument(), 'exec_1');

    expect($outcome->statusCode)->toBeNull()
        ->and($outcome->isFailed())->toBeTrue()
        ->and($outcome->failureCategory)->toBe('transport')
        ->and($outcome->exception)->toBeInstanceOf(RateLimitExceededException::class)
        ->and($outcome->responseBody['error'])->toContain('rate-limited (10 req/s exceeded)');
});

it('returns a typed failed outcome with null statusCode on network or connection errors', function (): void {
    $failingExecutor = new class() implements OpenApiExecutorInterface
    {
        public function execute(
            OpenApiOperationHandle $operation,
            OpenApiPayload $payload,
            ?callable $requestInterceptor = null,
            ?float $timeoutSeconds = null,
            ?SourcePolicy $sourcePolicy = null,
        ): ResponseInterface {
            if ($requestInterceptor !== null) {
                $requestInterceptor(new Request('GET', 'https://api.example.com/status'));
            }
            throw new \RuntimeException('Failed to connect to api.example.com port 443: Connection refused');
        }
    };

    $executor = new HttpStepExecutor(
        $failingExecutor,
        createMockDocumentResolver(),
        new HttpStepExecutorMockEngine(),
        Mockery::mock(OutputExtractorInterface::class),
        Mockery::mock(ResponseValidatorInterface::class),
        strictDefault: false,
    );

    $step = new Step('s1', null, new StepTarget(), new StepFlow(), new StepIo());
    $context = new WorkflowContext('def_1', [], [], [], 'wf_1', 'exec_1');

    $outcome = $executor->execute($step, $context, httpStepExecutorDocument(), 'exec_1');

    expect($outcome->statusCode)->toBeNull()
        ->and($outcome->isFailed())->toBeTrue()
        ->and($outcome->failureCategory)->toBe('transport')
        ->and($outcome->exception)->toBeInstanceOf(\RuntimeException::class)
        ->and($outcome->request['url'] ?? null)->toBe('https://api.example.com/status');
});

test('it_does_not_leak_source_policy_credentials_into_workflow_context', function (): void {
    $billingSpec = [
        'openapi' => '3.0.3',
        'info' => ['title' => 'Billing API', 'version' => '1.0'],
        'servers' => [['url' => 'https://198.51.100.31']],
        'components' => [
            'securitySchemes' => [
                'bearer_auth' => ['type' => 'http', 'scheme' => 'bearer'],
                'header_key' => ['type' => 'apiKey', 'in' => 'header', 'name' => 'X-Billing-Key'],
                'cookie_key' => ['type' => 'apiKey', 'in' => 'cookie', 'name' => 'billing_sid'],
                'query_key' => ['type' => 'apiKey', 'in' => 'query', 'name' => 'api_key'],
            ],
        ],
        'paths' => [
            '/charge' => [
                'post' => [
                    'operationId' => 'charge',
                    'security' => [[
                        'bearer_auth' => [],
                        'header_key' => [],
                        'cookie_key' => [],
                        'query_key' => [],
                    ]],
                    'parameters' => [
                        ['name' => 'plan', 'in' => 'query', 'schema' => ['type' => 'string']],
                        ['name' => 'X-Trace', 'in' => 'header', 'schema' => ['type' => 'string']],
                        ['name' => 'pref', 'in' => 'cookie', 'schema' => ['type' => 'string']],
                    ],
                    'responses' => ['200' => ['description' => 'ok']],
                ],
            ],
            '/boom' => [
                'post' => [
                    'operationId' => 'boom',
                    'security' => [[
                        'bearer_auth' => [],
                        'header_key' => [],
                        'cookie_key' => [],
                        'query_key' => [],
                    ]],
                    'responses' => ['200' => ['description' => 'ok']],
                ],
            ],
        ],
    ];

    $analyticsSpec = [
        'openapi' => '3.0.3',
        'info' => ['title' => 'Analytics API', 'version' => '1.0'],
        'servers' => [['url' => 'https://198.51.100.32']],
        'components' => [
            'securitySchemes' => [
                'analytics_bearer' => ['type' => 'http', 'scheme' => 'bearer'],
            ],
        ],
        'paths' => [
            '/track' => [
                'get' => [
                    'operationId' => 'track',
                    'security' => [['analytics_bearer' => []]],
                    'parameters' => [
                        ['name' => 'auth', 'in' => 'query', 'schema' => ['type' => 'string']],
                        ['name' => 'hdrKey', 'in' => 'query', 'schema' => ['type' => 'string']],
                        ['name' => 'cookie', 'in' => 'query', 'schema' => ['type' => 'string']],
                        ['name' => 'qKey', 'in' => 'query', 'schema' => ['type' => 'string']],
                    ],
                    'responses' => ['200' => ['description' => 'ok']],
                ],
            ],
        ],
    ];

    $sentRequests = [];
    $client = new class($sentRequests) implements ClientInterface
    {
        /** @param list<RequestInterface> $sent */
        public function __construct(public array &$sent) {}

        public function sendRequest(RequestInterface $request): ResponseInterface
        {
            $this->sent[] = $request;
            if (str_contains((string) $request->getUri(), '/boom')) {
                throw new \RuntimeException('Connection refused');
            }

            return new Response(200, ['Content-Type' => 'application/json'], '{"ok":true}');
        }
    };

    $sources = Sources::make()
        ->withDocument(new SourceDocument('billing', SourceType::Openapi, 'https://billing.test/o.yaml', $billingSpec))
        ->withDocument(new SourceDocument('analytics', SourceType::Openapi, 'https://analytics.test/o.yaml', $analyticsSpec));

    $unsafeSafety = OutboundSafetyPolicy::default()->withTransfer(TransferPolicy::default()->withAllowUnsafeClient(true));
    $executor = HttpProtocol::make($client, new HttpFactory(), $sources)
        ->withPolicy(HttpPolicy::default()->withStrictValidation(false)->withSafety($unsafeSafety))
        ->executor();

    $document = new ArazzoDocument(
        arazzo: '1.0.1',
        info: new Info('Multi-source leak check', null, null, '1.0'),
        sourceDescriptions: [
            new SourceDescription('billing', 'https://billing.test/o.yaml', SourceType::Openapi),
            new SourceDescription('analytics', 'https://analytics.test/o.yaml', SourceType::Openapi),
        ],
        workflows: [],
        components: new Components([], [], [], []),
        specificationExtensions: [],
    );

    $billingPolicy = SourcePolicy::default()
        ->withTimeoutSeconds(5.0)
        ->withCredential('bearer_auth', Credential::bearer('billing-bearer-secret'))
        ->withCredential('header_key', Credential::apiKey('billing-hdr-secret'))
        ->withCredential('cookie_key', Credential::apiKey('billing-cookie-secret'))
        ->withCredential('query_key', Credential::apiKey('billing-query-secret'))
        ->withHeader('X-Source-Secret', 'billing-static-secret');

    $analyticsPolicy = SourcePolicy::default()
        ->withTimeoutSeconds(5.0)
        ->withCredential('analytics_bearer', Credential::bearer('analytics-bearer-secret'));

    $step1 = StepFactory::http(
        stepId: 's1',
        description: null,
        flow: new StepFlow(),
        io: new StepIo(
            parameters: [
                new Parameter('plan', ParameterIn::Query, 'pro'),
                new Parameter('X-Trace', ParameterIn::Header, 'tr-1'),
                new Parameter('pref', ParameterIn::Cookie, 'dark'),
            ],
        ),
        operationId: '$sourceDescriptions.billing.charge',
    );

    $step2 = StepFactory::http(
        stepId: 's2',
        description: null,
        flow: new StepFlow(),
        io: new StepIo(
            parameters: [
                new Parameter('auth', ParameterIn::Query, new SpecExpression('{$steps.s1.request.header.Authorization}')),
                new Parameter('hdrKey', ParameterIn::Query, new SpecExpression('{$steps.s1.request.header.X-Billing-Key}')),
                new Parameter('cookie', ParameterIn::Query, new SpecExpression('{$steps.s1.request.header.Cookie}')),
                new Parameter('qKey', ParameterIn::Query, new SpecExpression('{$steps.s1.request.query.api_key}')),
            ],
        ),
        operationId: '$sourceDescriptions.analytics.track',
    );

    $context = (new WorkflowContext('def_leak', [], [], [], 'leak', 'exec_1'))
        ->withActiveSourcePolicy($billingPolicy);

    $outcome1 = $executor->execute($step1, $context, $document, 'exec_1');

    // Wire request 1 MUST carry all real SourcePolicy credentials.
    expect($outcome1->isFailed())->toBeFalse()
        ->and($sentRequests)->toHaveCount(1)
        ->and($sentRequests[0]->getHeaderLine('Authorization'))->toBe('Bearer billing-bearer-secret')
        ->and($sentRequests[0]->getHeaderLine('X-Billing-Key'))->toBe('billing-hdr-secret')
        ->and($sentRequests[0]->getHeaderLine('Cookie'))->toContain('pref=dark')
        ->and($sentRequests[0]->getHeaderLine('Cookie'))->toContain('billing_sid=billing-cookie-secret')
        ->and($sentRequests[0]->getHeaderLine('X-Source-Secret'))->toBe('billing-static-secret')
        ->and($sentRequests[0]->getHeaderLine('X-Trace'))->toBe('tr-1')
        ->and((string) $sentRequests[0]->getUri())->toBe('https://198.51.100.31/charge?plan=pro&api_key=billing-query-secret');

    // Recorded step 1 request and persisted WorkflowContext::toArray() MUST contain zero injected secrets.
    $contextAfterS1 = $context
        ->withStepRequest('s1', $outcome1->request ?? [])
        ->withStepResponse('s1', [
            'statusCode' => $outcome1->statusCode,
            'headers' => $outcome1->responseHeaders,
            'body' => $outcome1->responseBody,
        ])
        ->withActiveSourcePolicy(null);

    $serializedContext = json_encode($contextAfterS1->toArray(), JSON_THROW_ON_ERROR);
    $billingSecrets = [
        'billing-bearer-secret',
        'billing-hdr-secret',
        'billing-cookie-secret',
        'billing-query-secret',
        'billing-static-secret',
    ];

    foreach ($billingSecrets as $secret) {
        expect($serializedContext)->not->toContain($secret);
    }

    expect($outcome1->request)->not->toBeNull()
        ->and($outcome1->request['url'])->toBe('https://198.51.100.31/charge?plan=pro')
        ->and($outcome1->request['query'])->toBe(['plan' => 'pro'])
        ->and($outcome1->request['headers'])->not->toHaveKey('Authorization')
        ->and($outcome1->request['headers'])->not->toHaveKey('X-Billing-Key')
        ->and($outcome1->request['headers'])->not->toHaveKey('X-Source-Secret')
        ->and($outcome1->request['headers']['X-Trace'] ?? null)->toBe('tr-1')
        ->and($outcome1->request['headers']['Cookie'] ?? null)->toBe('pref=dark');

    // Step 2 targeting SourcePolicy B MUST NOT be able to read any SourcePolicy A secret via $steps.s1.request.*.
    $contextForS2 = $contextAfterS1->withActiveSourcePolicy($analyticsPolicy);
    $outcome2 = $executor->execute($step2, $contextForS2, $document, 'exec_1');

    expect($outcome2->isFailed())->toBeFalse()
        ->and($sentRequests)->toHaveCount(2)
        ->and($sentRequests[1]->getHeaderLine('Authorization'))->toBe('Bearer analytics-bearer-secret');

    $wire2Dump = (string) $sentRequests[1]->getUri().json_encode($sentRequests[1]->getHeaders(), JSON_THROW_ON_ERROR);
    foreach ($billingSecrets as $secret) {
        expect($wire2Dump)->not->toContain($secret);
    }

    // C1 failure path: failed StepExecutionOutcome MUST also contain zero injected SourcePolicy secrets.
    $failStep = StepFactory::http('s3', null, new StepFlow(), new StepIo(), operationId: '$sourceDescriptions.billing.boom');
    $failedOutcome = $executor->execute($failStep, $context, $document, 'exec_1');

    expect($failedOutcome->isFailed())->toBeTrue()
        ->and($failedOutcome->request)->not->toBeNull();

    $serializedFailedRequest = json_encode($failedOutcome->request, JSON_THROW_ON_ERROR);
    foreach ($billingSecrets as $secret) {
        expect($serializedFailedRequest)->not->toContain($secret);
    }
});

test('it_redacts_source_policy_credentials_even_when_custom_executor_injects_before_interceptor', function (): void {
    $spec = [
        'openapi' => '3.0.3',
        'info' => ['title' => 'Custom', 'version' => '1.0'],
        'components' => [
            'securitySchemes' => [
                'bearer_auth' => ['type' => 'http', 'scheme' => 'bearer'],
                'header_key' => ['type' => 'apiKey', 'in' => 'header', 'name' => 'X-API-Key'],
                'cookie_key' => ['type' => 'apiKey', 'in' => 'cookie', 'name' => 'sid'],
                'query_key' => ['type' => 'apiKey', 'in' => 'query', 'name' => 'api_key'],
            ],
        ],
        'paths' => [
            '/items' => [
                'get' => [
                    'operationId' => 'items',
                    'security' => [['bearer_auth' => [], 'header_key' => [], 'cookie_key' => [], 'query_key' => []]],
                    'responses' => ['200' => ['description' => 'ok']],
                ],
            ],
        ],
    ];
    $openApi = new OpenApi($spec);
    $handle = new OpenApiOperationHandle(
        new ResolvedOperation(
            source: new SourceDescription('api', 'https://api.test/o.json', SourceType::Openapi),
            normalized: new NormalizedOpenApiOperation(path: '/items', method: 'get'),
        ),
        $openApi,
        $openApi->paths['/items']->get,
    );

    $resolver = Mockery::mock(OpenApiOperationResolver::class);
    $resolver->shouldReceive('resolve')->andReturn($handle);

    $dirtyRequest = new Request(
        'GET',
        'https://api.test/items?page=1&api_key=custom-q-secret',
        [
            'Authorization' => 'Bearer custom-bearer-secret',
            'X-API-Key' => 'custom-hdr-secret',
            'Cookie' => 'theme=light; sid=custom-cookie-secret',
            'X-Keep' => 'visible',
        ],
    );

    $dirtyExecutor = new class($dirtyRequest) implements OpenApiExecutorInterface
    {
        public bool $fail = false;

        public function __construct(private readonly RequestInterface $dirtyRequest) {}

        public function execute(
            OpenApiOperationHandle $operation,
            OpenApiPayload $payload,
            ?callable $requestInterceptor = null,
            ?float $timeoutSeconds = null,
            ?SourcePolicy $sourcePolicy = null,
        ): ResponseInterface {
            if ($requestInterceptor !== null) {
                $requestInterceptor($this->dirtyRequest);
            }
            if ($this->fail) {
                throw new \RuntimeException('downstream failure');
            }

            return new Response(200, ['Content-Type' => 'application/json'], '{"ok":true}');
        }
    };

    $outputExtractor = Mockery::mock(OutputExtractorInterface::class);
    $outputExtractor->shouldReceive('extractOutputs')->andReturn([]);

    $executor = new HttpStepExecutor(
        $dirtyExecutor,
        $resolver,
        new HttpStepExecutorMockEngine(),
        $outputExtractor,
        Mockery::mock(ResponseValidatorInterface::class),
        strictDefault: false,
    );

    $policy = SourcePolicy::default()
        ->withCredential('bearer_auth', Credential::bearer('custom-bearer-secret'))
        ->withCredential('header_key', Credential::apiKey('custom-hdr-secret'))
        ->withCredential('cookie_key', Credential::apiKey('custom-cookie-secret'))
        ->withCredential('query_key', Credential::apiKey('custom-q-secret'));

    $step = StepFactory::http('s1', null, new StepFlow(), new StepIo(), operationId: 'items');
    $ctx = (new WorkflowContext('wf_1'))->withActiveSourcePolicy($policy);

    $okOutcome = $executor->execute($step, $ctx, httpStepExecutorDocument(), 'exec_1');
    $okDump = json_encode($okOutcome->request, JSON_THROW_ON_ERROR);

    expect($okDump)->not->toContain('custom-bearer-secret')
        ->and($okDump)->not->toContain('custom-hdr-secret')
        ->and($okDump)->not->toContain('custom-cookie-secret')
        ->and($okDump)->not->toContain('custom-q-secret')
        ->and($okOutcome->request['headers']['X-Keep'] ?? null)->toBe('visible')
        ->and($okOutcome->request['headers']['Cookie'] ?? null)->toBe('theme=light')
        ->and($okOutcome->request['url'])->toBe('https://api.test/items?page=1');

    $dirtyExecutor->fail = true;
    $failOutcome = $executor->execute($step, $ctx, httpStepExecutorDocument(), 'exec_1');
    $failDump = json_encode($failOutcome->request, JSON_THROW_ON_ERROR);

    expect($failOutcome->isFailed())->toBeTrue()
        ->and($failDump)->not->toContain('custom-bearer-secret')
        ->and($failDump)->not->toContain('custom-hdr-secret')
        ->and($failDump)->not->toContain('custom-cookie-secret')
        ->and($failDump)->not->toContain('custom-q-secret')
        ->and($failOutcome->request['url'])->toBe('https://api.test/items?page=1');
});
