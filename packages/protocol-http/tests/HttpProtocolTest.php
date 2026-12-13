<?php

declare(strict_types=1);

use Alama\Arazzo\Contracts\Exceptions\SchemaValidationException;
use Alama\Arazzo\Contracts\Interfaces\OperationExecutorPluginInterface;
use Alama\Arazzo\Contracts\Interfaces\OutputExtractorInterface;
use Alama\Arazzo\Contracts\Interfaces\SourceFetcherInterface;
use Alama\Arazzo\Contracts\Observability\SpanInterface;
use Alama\Arazzo\Contracts\Observability\TracerInterface;
use Alama\Arazzo\Contracts\Policy\Credential;
use Alama\Arazzo\Contracts\Policy\SourcePolicy;
use Alama\Arazzo\Contracts\Spec\ArazzoDocument;
use Alama\Arazzo\Contracts\Spec\Components;
use Alama\Arazzo\Contracts\Spec\Enum\SourceType;
use Alama\Arazzo\Contracts\Spec\Info;
use Alama\Arazzo\Contracts\Spec\SourceDescription;
use Alama\Arazzo\Contracts\Spec\SourceDocument;
use Alama\Arazzo\Contracts\Spec\StepFactory;
use Alama\Arazzo\Contracts\Spec\StepFlow;
use Alama\Arazzo\Contracts\Spec\StepIo;
use Alama\Arazzo\Contracts\State\WorkflowContext;
use Alama\Arazzo\Protocol\Http\HttpProtocol;
use Alama\Arazzo\Protocol\Http\Policy\HttpPolicy;
use Alama\Arazzo\Protocol\Http\Policy\IdempotencyPolicy;
use Alama\Arazzo\Protocol\Http\Policy\OutboundSafetyPolicy;
use Alama\Arazzo\Protocol\Http\Policy\TransferPolicy;
use Alama\Arazzo\Sources\Sources;
use GuzzleHttp\Psr7\HttpFactory;
use GuzzleHttp\Psr7\Response;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Log\AbstractLogger;

it('wires executor and outputExtractor through HttpProtocol::make() without separate resolver()', function (): void {
    $http = HttpProtocol::make();

    expect($http->executor())->toBeInstanceOf(OperationExecutorPluginInterface::class)
        ->and($http->executor(strictValidation: false))->toBeInstanceOf(OperationExecutorPluginInterface::class)
        ->and(method_exists($http, 'resolver'))->toBeFalse()
        ->and($http->outputExtractor())->toBeInstanceOf(OutputExtractorInterface::class);
});

it('propagates HttpPolicy, SourcePolicy (isolated per source), LoggerInterface, and TracerInterface W3C traceparent end-to-end', function (): void {
    $capturedRequests = [];
    $logs = [];
    $spans = [];

    $logger = new class($logs) extends AbstractLogger
    {
        /** @param list<string> $logs */
        public function __construct(public array &$logs) {}

        public function log($level, string|Stringable $message, array $context = []): void
        {
            $this->logs[] = (string) $message;
        }
    };

    $tracer = new class($spans) implements TracerInterface
    {
        /** @param list<array{name: string, status: ?bool, ended: bool}> $spans */
        public function __construct(public array &$spans) {}

        public function startSpan(string $name, array $attributes = []): SpanInterface
        {
            $idx = count($this->spans);
            $this->spans[$idx] = ['name' => $name, 'status' => null, 'ended' => false];
            $ref = &$this->spans[$idx];

            return new class($ref) implements SpanInterface
            {
                /** @param array{name: string, status: ?bool, ended: bool} $slot */
                public function __construct(private array &$slot) {}

                public function setAttribute(string $key, bool|float|int|string $value): void {}

                public function addEvent(string $name, array $attributes = []): void {}

                public function recordException(Throwable $exception): void {}

                public function setStatus(bool $ok, ?string $description = null): void
                {
                    $this->slot['status'] = $ok;
                }

                public function end(): void
                {
                    $this->slot['ended'] = true;
                }
            };
        }

        public function injectContext(array &$carrier): void
        {
            $carrier['traceparent'] = '00-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-01';
        }

        public function extractContext(array $carrier): ?array
        {
            return null;
        }
    };

    $client = new class($capturedRequests) implements ClientInterface
    {
        /** @param list<RequestInterface> $captured */
        public function __construct(public array &$captured) {}

        public function sendRequest(RequestInterface $request): ResponseInterface
        {
            $this->captured[] = $request;
            if (str_contains((string) $request->getUri(), '/boom')) {
                throw new RuntimeException('network down');
            }

            return new Response(200, ['Content-Type' => 'application/json'], '{"ok":true}');
        }
    };

    $petstoreOpenApi = [
        'openapi' => '3.0.3',
        'info' => ['title' => 'Petstore', 'version' => '1.0'],
        'servers' => [['url' => 'https://petstore.default.test']],
        'security' => [['api_key' => []]],
        'components' => [
            'securitySchemes' => [
                'api_key' => ['type' => 'apiKey', 'in' => 'header', 'name' => 'X-API-Key'],
            ],
        ],
        'paths' => [
            '/pets' => ['get' => ['operationId' => 'listPets', 'responses' => ['200' => ['description' => 'ok']]]],
            '/boom' => ['get' => ['operationId' => 'failOp', 'responses' => ['200' => ['description' => 'ok']]]],
        ],
    ];

    $paymentsOpenApi = [
        'openapi' => '3.0.3',
        'info' => ['title' => 'Payments', 'version' => '1.0'],
        'servers' => [['url' => 'https://payments.default.test']],
        'security' => [['api_key' => []]],
        'components' => [
            'securitySchemes' => [
                'api_key' => ['type' => 'apiKey', 'in' => 'header', 'name' => 'X-API-Key'],
            ],
        ],
        'paths' => [
            '/charges' => ['get' => ['operationId' => 'listCharges', 'responses' => ['200' => ['description' => 'ok']]]],
        ],
    ];

    $sources = Sources::make()
        ->withDocument(new SourceDocument('petstore', SourceType::Openapi, 'https://petstore.test/openapi.json', $petstoreOpenApi))
        ->withDocument(new SourceDocument('payments', SourceType::Openapi, 'https://payments.test/openapi.json', $paymentsOpenApi));

    $unsafeSafety = OutboundSafetyPolicy::default()->withTransfer(TransferPolicy::default()->withAllowUnsafeClient(true));
    $http = HttpProtocol::make($client, new HttpFactory(), $sources)
        ->withPolicy(HttpPolicy::default()->withStrictValidation(false)->withSafety($unsafeSafety))
        ->withLogger($logger)
        ->withTracer($tracer);

    $executor = $http->executor();
    $doc = new ArazzoDocument(
        '1.0.1',
        new Info('Multi', null, null, '1.0'),
        [
            new SourceDescription('petstore', 'https://petstore.test/openapi.json', SourceType::Openapi),
            new SourceDescription('payments', 'https://payments.test/openapi.json', SourceType::Openapi),
        ],
        [],
        new Components([], [], [], []),
        [],
    );

    $petStep = StepFactory::http('s1', null, new StepFlow(), new StepIo(), operationId: '$sourceDescriptions.petstore.listPets');
    $petCtx = ((new WorkflowContext('wf'))->withActiveSourcePolicy(SourcePolicy::default()->withTimeoutSeconds(5.0)))->withActiveSourcePolicy(
        SourcePolicy::default()
            ->withServer('https://198.51.100.11')
            ->withTimeoutSeconds(5.0)
            ->withCredential('api_key', Credential::apiKey('petstore-key'))
            ->withHeader('X-Env', 'staging'),
    );
    $outcome1 = $executor->execute($petStep, $petCtx, $doc, 'exec-1');

    $payStep = StepFactory::http('s2', null, new StepFlow(), new StepIo(), operationId: '$sourceDescriptions.payments.listCharges');
    $payCtx = ((new WorkflowContext('wf'))->withActiveSourcePolicy(SourcePolicy::default()->withTimeoutSeconds(5.0)))->withActiveSourcePolicy(
        SourcePolicy::default()
            ->withServer('https://198.51.100.12')
            ->withTimeoutSeconds(5.0)
            ->withCredential('api_key', Credential::apiKey('payments-key')),
    );
    $outcome2 = $executor->execute($payStep, $payCtx, $doc, 'exec-1');

    // Transport failure records error span and warning log, returns typed failed outcome with null statusCode
    $failStep = StepFactory::http('s3', null, new StepFlow(), new StepIo(), operationId: '$sourceDescriptions.petstore.failOp');
    $outcome3 = $executor->execute($failStep, $petCtx, $doc, 'exec-1');

    expect($outcome1->statusCode)->toBe(200)
        ->and($outcome2->statusCode)->toBe(200)
        ->and($outcome3->statusCode)->toBeNull()
        ->and($outcome3->isFailed())->toBeTrue()
        ->and($outcome3->failureCategory)->toBe('transport')
        ->and($outcome3->exception)->toBeInstanceOf(Throwable::class)
        ->and((string) $capturedRequests[0]->getUri())->toBe('https://198.51.100.11/pets')
        ->and($capturedRequests[0]->getHeaderLine('X-API-Key'))->toBe('petstore-key')
        ->and($capturedRequests[0]->getHeaderLine('X-Env'))->toBe('staging')
        ->and($capturedRequests[0]->getHeaderLine('traceparent'))->toBe('00-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-01')
        ->and((string) $capturedRequests[1]->getUri())->toBe('https://198.51.100.12/charges')
        ->and($capturedRequests[1]->getHeaderLine('X-API-Key'))->toBe('payments-key')
        ->and($capturedRequests[1]->hasHeader('X-Env'))->toBeFalse()
        ->and($logs)->toContain('Executed HTTP operation.')
        ->and($logs)->toContain('HTTP operation failed.');

    $httpSpans = array_values(array_filter($spans, static fn (array $s): bool => $s['name'] === 'arazzo.http.request'));
    expect($httpSpans)->toHaveCount(3)
        ->and($httpSpans[0]['status'])->toBeTrue()
        ->and($httpSpans[1]['status'])->toBeTrue()
        ->and($httpSpans[2]['status'])->toBeFalse();
});

it('wires IdempotencyPolicy and OutboundRateLimiter cleanly through HttpProtocol without leaking services into HttpPolicy', function (): void {
    $captured = [];
    $client = new class($captured) implements ClientInterface
    {
        /** @param list<RequestInterface> $captured */
        public function __construct(public array &$captured) {}

        public function sendRequest(RequestInterface $request): ResponseInterface
        {
            $this->captured[] = $request;

            return new Response(201, ['Content-Type' => 'application/json'], '{"id":1}');
        }
    };

    $openApi = [
        'openapi' => '3.0.3',
        'info' => ['title' => 'Orders', 'version' => '1.0'],
        'servers' => [['url' => 'https://198.51.100.13']],
        'paths' => [
            '/orders' => ['post' => ['operationId' => 'createOrder', 'responses' => ['201' => ['description' => 'created']]]],
        ],
    ];

    $sources = Sources::make()
        ->withDocument(new SourceDocument('orders', SourceType::Openapi, 'https://orders.test/openapi.json', $openApi));

    $http = HttpProtocol::make($client, new HttpFactory(), $sources)
        ->withPolicy(
            HttpPolicy::default()
                ->withStrictValidation(false)
                ->withIdempotency(IdempotencyPolicy::enabled('X-Order-Idemp'))
                ->withSafety(OutboundSafetyPolicy::default()->withTransfer(TransferPolicy::default()->withAllowUnsafeClient(true))),
        );

    $doc = new ArazzoDocument(
        arazzo: '1.0.1',
        info: new Info(title: 'Orders', summary: null, description: null, version: '1.0'),
        sourceDescriptions: [new SourceDescription(name: 'orders', url: 'https://orders.test/openapi.json', type: SourceType::Openapi)],
        workflows: [],
        components: new Components(inputs: [], parameters: [], successActions: [], failureActions: []),
        specificationExtensions: [],
    );

    $step = StepFactory::http('create', null, new StepFlow(), new StepIo(), operationId: 'createOrder');
    $outcome = $http->executor()->execute($step, ((new WorkflowContext('wf'))->withActiveSourcePolicy(SourcePolicy::default()->withTimeoutSeconds(5.0)))->withActiveSourcePolicy(SourcePolicy::default()->withTimeoutSeconds(5.0)), $doc, 'exec-1');

    expect($outcome->statusCode)->toBe(201)
        ->and($captured)->toHaveCount(1)
        ->and($captured[0]->hasHeader('X-Order-Idemp'))->toBeTrue();
});

it('applies per-source HttpPolicy overrides for strictValidation and idempotency in HttpStepExecutor', function (): void {
    $captured = [];
    $client = new class($captured) implements ClientInterface
    {
        /** @param list<RequestInterface> $captured */
        public function __construct(public array &$captured) {}

        public function sendRequest(RequestInterface $request): ResponseInterface
        {
            $this->captured[] = $request;

            // Intentionally violates declared 200 integer schema to prove strictValidation override works
            return new Response(200, ['Content-Type' => 'application/json'], '{"id":"not-an-integer"}');
        }
    };

    $openApi = static fn (string $host, string $opId): array => [
        'openapi' => '3.0.3',
        'info' => ['title' => $opId, 'version' => '1.0'],
        'servers' => [['url' => "https://{$host}"]],
        'paths' => [
            '/items' => [
                'post' => [
                    'operationId' => $opId,
                    'responses' => [
                        '200' => [
                            'description' => 'ok',
                            'content' => [
                                'application/json' => [
                                    'schema' => [
                                        'type' => 'object',
                                        'properties' => ['id' => ['type' => 'integer']],
                                    ],
                                ],
                            ],
                        ],
                    ],
                ],
            ],
        ],
    ];

    $sources = Sources::make()
        ->withDocument(new SourceDocument('lenientApi', SourceType::Openapi, 'https://lenient.test/openapi.json', $openApi('198.51.100.14', 'createLenient')))
        ->withDocument(new SourceDocument('strictApi', SourceType::Openapi, 'https://strict.test/openapi.json', $openApi('198.51.100.15', 'createStrict')));

    $unsafeSafety = OutboundSafetyPolicy::default()->withTransfer(TransferPolicy::default()->withAllowUnsafeClient(true));
    $policy = HttpPolicy::default()
        ->withStrictValidation(true)
        ->withSafety($unsafeSafety)
        ->withSourceOverride(
            'lenientApi',
            HttpPolicy::default()
                ->withStrictValidation(false)
                ->withIdempotency(IdempotencyPolicy::enabled('X-Lenient-Idemp'))
                ->withSafety($unsafeSafety),
        );

    $executor = HttpProtocol::make($client, new HttpFactory(), $sources)
        ->withPolicy($policy)
        ->executor();

    $doc = new ArazzoDocument(
        arazzo: '1.0.1',
        info: new Info(title: 'Per-Source', summary: null, description: null, version: '1.0'),
        sourceDescriptions: [
            new SourceDescription(name: 'lenientApi', url: 'https://lenient.test/openapi.json', type: SourceType::Openapi),
            new SourceDescription(name: 'strictApi', url: 'https://strict.test/openapi.json', type: SourceType::Openapi),
        ],
        workflows: [],
        components: new Components(inputs: [], parameters: [], successActions: [], failureActions: []),
        specificationExtensions: [],
    );

    $lenientStep = StepFactory::http('s1', null, new StepFlow(), new StepIo(), operationId: '$sourceDescriptions.lenientApi.createLenient');
    $lenientOutcome = $executor->execute($lenientStep, (new WorkflowContext('wf'))->withActiveSourcePolicy(SourcePolicy::default()->withTimeoutSeconds(5.0)), $doc, 'exec-1');

    expect($lenientOutcome->statusCode)->toBe(200)
        ->and($captured[0]->hasHeader('X-Lenient-Idemp'))->toBeTrue();

    $strictStep = StepFactory::http('s2', null, new StepFlow(), new StepIo(), operationId: '$sourceDescriptions.strictApi.createStrict');
    expect(fn () => $executor->execute($strictStep, (new WorkflowContext('wf'))->withActiveSourcePolicy(SourcePolicy::default()->withTimeoutSeconds(5.0)), $doc, 'exec-1'))
        ->toThrow(SchemaValidationException::class)
        ->and($captured[1]->hasHeader('X-Lenient-Idemp'))->toBeFalse();
});

it('creates the default Guzzle client with finite connect and total timeouts', function (): void {
    $protocol = HttpProtocol::make();
    $property = new ReflectionProperty($protocol, 'httpClient');
    $property->setAccessible(true);
    $client = $property->getValue($protocol);

    expect($client->getConfig('connect_timeout'))->toBe(TransferPolicy::DEFAULT_CONNECT_TIMEOUT)
        ->and($client->getConfig('timeout'))->toBe(TransferPolicy::DEFAULT_TOTAL_TIMEOUT);
});

it('loads distinct OpenAPI specs for the same source alias across two documents (S2)', function (): void {
    $specA = [
        'openapi' => '3.0.3',
        'info' => ['title' => 'A', 'version' => '1.0'],
        'servers' => [['url' => 'https://a.test']],
        'paths' => ['/a' => ['get' => ['operationId' => 'listA', 'responses' => ['200' => ['description' => 'ok']]]]],
    ];
    $specB = [
        'openapi' => '3.0.3',
        'info' => ['title' => 'B', 'version' => '1.0'],
        'servers' => [['url' => 'https://b.test']],
        'paths' => ['/b' => ['get' => ['operationId' => 'listB', 'responses' => ['200' => ['description' => 'ok']]]]],
    ];

    $fetcher = new class($specA, $specB) implements SourceFetcherInterface
    {
        public int $calls = 0;

        /**
         * @param  array<string, mixed>  $specA
         * @param  array<string, mixed>  $specB
         */
        public function __construct(private readonly array $specA, private readonly array $specB) {}

        public function fetch(string $urlOrPath, string $basePath): string
        {
            $this->calls++;

            return (string) json_encode(str_contains($urlOrPath, 'a.test') ? $this->specA : $this->specB);
        }
    };

    $client = new class() implements ClientInterface
    {
        /** @var list<RequestInterface> */
        public array $requests = [];

        public function sendRequest(RequestInterface $request): ResponseInterface
        {
            $this->requests[] = $request;

            return new Response(200, ['Content-Type' => 'application/json'], '{}');
        }
    };

    $sources = Sources::make()->withFetcher('https', $fetcher);
    $executor = HttpProtocol::make($client, new HttpFactory(), $sources)
        ->withPolicy(
            HttpPolicy::default()
                ->withStrictValidation(false)
                ->withSafety(OutboundSafetyPolicy::default()->withTransfer(TransferPolicy::default()->withAllowUnsafeClient(true))),
        )
        ->executor();

    $docA = new ArazzoDocument(
        arazzo: '1.0.1',
        info: new Info(title: 'Doc A', summary: null, description: null, version: '1.0'),
        sourceDescriptions: [new SourceDescription(name: 'api', url: 'https://a.test/openapi.json', type: SourceType::Openapi)],
        workflows: [],
        components: new Components(inputs: [], parameters: [], successActions: [], failureActions: []),
        specificationExtensions: [],
    );
    $docB = new ArazzoDocument(
        arazzo: '1.0.1',
        info: new Info(title: 'Doc B', summary: null, description: null, version: '1.0'),
        sourceDescriptions: [new SourceDescription(name: 'api', url: 'https://b.test/openapi.json', type: SourceType::Openapi)],
        workflows: [],
        components: new Components(inputs: [], parameters: [], successActions: [], failureActions: []),
        specificationExtensions: [],
    );

    $context = static fn (): WorkflowContext => (new WorkflowContext('wf'))
        ->withActiveSourcePolicy(SourcePolicy::default()->withTimeoutSeconds(5.0));

    $stepA = StepFactory::http('s1', null, new StepFlow(), new StepIo(), operationId: '$sourceDescriptions.api.listA');
    $stepB = StepFactory::http('s2', null, new StepFlow(), new StepIo(), operationId: '$sourceDescriptions.api.listB');

    $outcomeA = $executor->execute($stepA, $context(), $docA, 'exec-1');
    $outcomeB = $executor->execute($stepB, $context(), $docB, 'exec-1');

    expect($outcomeA->statusCode)->toBe(200)
        ->and($outcomeB->statusCode)->toBe(200)
        ->and((string) $client->requests[0]->getUri())->toBe('https://a.test/a')
        ->and((string) $client->requests[1]->getUri())->toBe('https://b.test/b')
        ->and($fetcher->calls)->toBe(2);
});
