<?php

declare(strict_types=1);

use Alama\Arazzo\Arazzo;
use Alama\Arazzo\Contracts\Composition\ObservabilityContext;
use Alama\Arazzo\Contracts\Composition\ProtocolBindings;
use Alama\Arazzo\Contracts\Composition\ProtocolContext;
use Alama\Arazzo\Contracts\Composition\ProtocolExtensionInterface;
use Alama\Arazzo\Contracts\Composition\TransportContext;
use Alama\Arazzo\Contracts\Interfaces\OperationExecutorPluginInterface;
use Alama\Arazzo\Contracts\Interfaces\SourceFetcherInterface;
use Alama\Arazzo\Contracts\Interfaces\SourceNormalizerInterface;
use Alama\Arazzo\Contracts\Spec\ArazzoDocument;
use Alama\Arazzo\Contracts\Spec\Enum\ExecutionStatus;
use Alama\Arazzo\Contracts\Spec\Enum\SourceType;
use Alama\Arazzo\Contracts\Spec\NormalizedOpenApiOperation;
use Alama\Arazzo\Contracts\Spec\ResolvedOperation;
use Alama\Arazzo\Contracts\Spec\SourceDescription;
use Alama\Arazzo\Contracts\Spec\SourceDocument;
use Alama\Arazzo\Contracts\Spec\Step;
use Alama\Arazzo\Contracts\Spec\StepExecutionOutcome;
use Alama\Arazzo\Contracts\State\WorkflowContext;
use Alama\Arazzo\Contracts\Support\Events\Dispatcher\SimpleEventDispatcher;
use Alama\Arazzo\Protocol\Http\Policy\HttpPolicy;
use Alama\Arazzo\Protocol\Http\Policy\OutboundSafetyPolicy;
use Alama\Arazzo\Protocol\Http\Policy\TransferPolicy;
use Alama\Arazzo\Protocol\Rpc\Policy\RpcOutboundSafetyPolicy;
use Alama\Arazzo\Protocol\Rpc\Protocol\RpcMessageCodec;
use Alama\Arazzo\Protocol\Soap\Policy\SoapPolicy;
use Alama\Arazzo\Runner\Data\ExecuteStepJob;
use Alama\Arazzo\Runner\Events\RunCompletedEvent;
use Alama\Arazzo\Runner\Events\RunStartedEvent;
use Alama\Arazzo\Runner\Events\StepExecutedEvent;
use Alama\Arazzo\Runner\Exceptions\PreflightFailureException;
use Alama\Arazzo\Runner\Execution\Defaults\ExecutionStoreCorrelationBridge;
use Alama\Arazzo\Runner\Queue\SyncQueueDriver;
use Alama\Arazzo\Runner\Store\InMemoryExecutionStore;
use Alama\Arazzo\Sources\Policy\FetchPolicy;
use Alama\Arazzo\Sources\Sources;
use GuzzleHttp\Psr7\HttpFactory;
use GuzzleHttp\Psr7\Response;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

/**
 * Deterministic PSR-18 client that dispatches scripted responses in FIFO order
 * and records every outgoing request for wire-level assertions.
 */
final class IntegrationRecordingClient implements ClientInterface
{
    /** @var list<RequestInterface> */
    public array $requests = [];

    /** @var list<string> */
    public array $bodies = [];

    /**
     * @param  list<ResponseInterface>  $responses
     */
    public function __construct(
        private array $responses = [],
    ) {}

    public function sendRequest(RequestInterface $request): ResponseInterface
    {
        $this->requests[] = $request;
        $this->bodies[] = (string) $request->getBody();

        return array_shift($this->responses) ?? new Response(200, ['Content-Type' => 'application/json'], '{}');
    }
}

function integrationProtobufResult(int $result): string
{
    $codec = new RpcMessageCodec();

    return $codec->encodeBinary(
        [['name' => 'result', 'type' => 'int32', 'number' => 1, 'repeated' => false]],
        ['result' => $result],
    );
}

function integrationOpenApiOperandsDoc(): SourceDocument
{
    return new SourceDocument(
        name: 'rest',
        type: SourceType::Openapi,
        canonicalUri: 'https://rest.example/openapi.json',
        content: [
            'openapi' => '3.0.3',
            'info' => ['title' => 'Operands API', 'version' => '1.0'],
            'servers' => [['url' => 'https://198.51.100.10']],
            'paths' => [
                '/operands' => [
                    'get' => [
                        'operationId' => 'getOperands',
                        'responses' => ['200' => ['description' => 'OK']],
                    ],
                ],
            ],
        ],
    );
}

function integrationHybridFixturesDir(): array
{
    $dir = sys_get_temp_dir().'/arazzo_int_'.uniqid();
    mkdir($dir, 0777, true);

    $wsdlPath = $dir.'/calculator.wsdl';
    copy(__DIR__.'/../../../protocol-soap/tests/fixtures/calculator.wsdl', $wsdlPath);

    $protoPath = $dir.'/calculator.proto';
    copy(__DIR__.'/../../../protocol-rpc/tests/Fixtures/calculator.proto', $protoPath);

    return [$dir, $wsdlPath, $protoPath];
}

function integrationCleanupDir(string $dir): void
{
    array_map('unlink', glob($dir.'/*') ?: []);
    @rmdir($dir);
}

it('executes a 4-protocol chained workflow (HTTP -> SOAP -> RPC -> AsyncAPI) with output hand-off and lifecycle events', function (): void {
    [$dir, $wsdlPath, $protoPath] = integrationHybridFixturesDir();

    try {
        $client = new IntegrationRecordingClient([
            // Step 1: HTTP OpenAPI GET /operands
            new Response(200, ['Content-Type' => 'application/json'], '{"a":4,"b":6}'),
            // Step 2: SOAP Add(4, 6) => 10
            new Response(
                200,
                ['Content-Type' => 'text/xml; charset=utf-8'],
                '<?xml version="1.0" encoding="UTF-8"?><soap:Envelope xmlns:soap="http://schemas.xmlsoap.org/soap/envelope/"><soap:Body><AddResponse xmlns="urn:calculator"><result>10</result></AddResponse></soap:Body></soap:Envelope>',
            ),
            // Step 3: RPC Twirp Add(10, 5) => 15
            new Response(200, ['Content-Type' => 'application/protobuf'], integrationProtobufResult(15)),
            // Step 4: AsyncAPI send audit event
            new Response(202, ['Content-Type' => 'application/json'], '{"accepted":true}'),
        ]);

        $events = [];
        $dispatcher = new SimpleEventDispatcher();
        foreach ([RunStartedEvent::class, StepExecutedEvent::class, RunCompletedEvent::class] as $eventClass) {
            $dispatcher->subscribe($eventClass, static function (object $event) use (&$events): void {
                $events[] = $event::class;
            });
        }

        $factory = new HttpFactory();
        $protoText = (string) file_get_contents($protoPath);
        $protoFetcher = new class($protoText) implements SourceFetcherInterface
        {
            public function __construct(private readonly string $protoText) {}

            public function fetch(string $urlOrPath, string $basePath = ''): string
            {
                return $this->protoText;
            }
        };
        $sources = Sources::make()->withPolicy(FetchPolicy::default()->withAllowAbsoluteLocalPaths(true))
            ->withHttpClient($client, $factory)
            ->withFetcher('https', $protoFetcher)
            ->withDocument(integrationOpenApiOperandsDoc());

        $unsafeHttpPolicy = HttpPolicy::default()->withSafety(
            OutboundSafetyPolicy::default()->withTransfer(TransferPolicy::default()->withAllowUnsafeClient(true)),
        );
        $arazzo = Arazzo::make()
            ->withTransport(TransportContext::fromPsrClient($client, $factory))
            ->withProtocolPolicy($unsafeHttpPolicy)
            ->withProtocolPolicy(SoapPolicy::default()->withBlockPrivateNetworks(false)->withAllowUnsafeClient(true))
            ->withProtocolPolicy(RpcOutboundSafetyPolicy::default()->withAllowUnsafeClient(true))
            ->withSources($sources)
            ->withObservability(ObservabilityContext::make()->withEventDispatcher($dispatcher));

        $doc = $arazzo->document()->loadFromYaml(<<<YAML
            arazzo: "1.2.0"
            info:
              title: Hybrid 4-Protocol Pipeline
              version: "1.0"
            sourceDescriptions:
              - name: rest
                url: https://rest.example/openapi.json
                type: openapi
              - name: soap
                url: {$wsdlPath}
                type: wsdl
              - name: rpc
                url: https://rpc.example/twirp/demo.calculator.CalculatorService/Add
                type: protobuf
            workflows:
              - workflowId: hybridPipeline
                steps:
                  - stepId: fetchOperands
                    timeout: 5000
                    operationId: "\$sourceDescriptions.rest.getOperands"
                    successCriteria:
                      - condition: "\$statusCode == 200"
                    outputs:
                      a: "\$response.body#/a"
                      b: "\$response.body#/b"
                  - stepId: soapAdd
                    timeout: 5000
                    operationName: "\$sourceDescriptions.soap.Add"
                    parameters:
                      - name: a
                        value: "\$steps.fetchOperands.outputs.a"
                      - name: b
                        value: "\$steps.fetchOperands.outputs.b"
                    successCriteria:
                      - condition: "\$statusCode == 200"
                      - context: "\$response.body"
                        condition: "//*[local-name()='result'] = 10"
                        type: xpath
                    outputs:
                      sum:
                        context: "\$response.body"
                        selector: "//*[local-name()='result']/text()"
                        type: xpath
                  - stepId: rpcAdd
                    timeout: 5000
                    rpcMethod: "\$sourceDescriptions.rpc.CalculatorService/Add"
                    rpcProtocol: twirp
                    parameters:
                      - name: a
                        value: "\$steps.soapAdd.outputs.sum"
                      - name: b
                        value: 5
                    successCriteria:
                      - condition: "\$statusCode == 200"
                      - context: "\$response.body"
                        condition: "$.result"
                        type: jsonpath
                    outputs:
                      total: "\$response.body#/result"
                  - stepId: publishAudit
                    timeout: 5000
                    action: send
                    channelPath: https://events.example/audit
                    requestBody:
                      contentType: application/json
                      payload:
                        total: 0
                      replacements:
                        - target: /total
                          value: "\$steps.rpcAdd.outputs.total"
                    successCriteria:
                      - condition: "\$statusCode == 202"
                outputs:
                  finalTotal: "\$steps.rpcAdd.outputs.total"
            YAML);

        $preflight = $arazzo->runner()->preflight($doc, 'hybridPipeline');
        expect($preflight->isValid())->toBeTrue()
            ->and($client->requests)->toBeEmpty();

        $result = $arazzo->runner()->run($doc, 'hybridPipeline');

        $failedSteps = array_map(
            static fn ($r): array => $r->toArray(),
            array_filter($result->stepResults, static fn ($r): bool => !$r->success),
        );

        $decodedRpcRequest = (new RpcMessageCodec())->decodeBinary(
            [
                ['name' => 'a', 'type' => 'int32', 'number' => 1, 'repeated' => false],
                ['name' => 'b', 'type' => 'int32', 'number' => 2, 'repeated' => false],
            ],
            $client->bodies[2],
        );

        expect($failedSteps)->toBe([])
            ->and($result->isSucceeded())->toBeTrue()
            ->and($result->outputs)->toBe(['finalTotal' => 15])
            ->and($client->requests)->toHaveCount(4)
            ->and((string) $client->requests[0]->getUri())->toBe('https://198.51.100.10/operands')
            ->and((string) $client->requests[1]->getUri())->toBe('http://localhost:8080/soap/calculator')
            ->and($client->bodies[1])->toContain('<a>4</a>')->toContain('<b>6</b>')
            ->and((string) $client->requests[2]->getUri())->toBe('https://rpc.example/twirp/demo.calculator.CalculatorService/Add')
            ->and($decodedRpcRequest)->toBe(['a' => 10, 'b' => 5])
            ->and((string) $client->requests[3]->getUri())->toBe('https://events.example/audit')
            ->and(json_decode($client->bodies[3], true))->toBe(['total' => 15])
            ->and($events)->toBe([
                RunStartedEvent::class,
                StepExecutedEvent::class,
                StepExecutedEvent::class,
                StepExecutedEvent::class,
                StepExecutedEvent::class,
                RunCompletedEvent::class,
            ]);
    } finally {
        integrationCleanupDir($dir);
    }
});

it('fails preflight across SOAP, RPC, and unclaimed protocols with zero outbound HTTP calls', function (): void {
    [$dir, $wsdlPath, $protoPath] = integrationHybridFixturesDir();

    try {
        $client = new IntegrationRecordingClient();
        $factory = new HttpFactory();

        $arazzo = Arazzo::make()
            ->withTransport(TransportContext::fromPsrClient($client, $factory));

        $missingSoapDoc = $arazzo->document()->loadFromYaml(<<<YAML
            arazzo: "1.2.0"
            info: { title: Bad SOAP, version: "1" }
            sourceDescriptions:
              - { name: soap, url: {$wsdlPath}, type: wsdl }
            workflows:
              - workflowId: wf
                steps:
                  - stepId: badSoap
                    timeout: 5000
                    operationName: "\$sourceDescriptions.soap.NonExistent"
            YAML);

        $missingRpcDoc = $arazzo->document()->loadFromYaml(<<<YAML
            arazzo: "1.2.0"
            info: { title: Bad RPC, version: "1" }
            sourceDescriptions:
              - { name: rpc, url: {$protoPath}, type: protobuf }
            workflows:
              - workflowId: wf
                steps:
                  - stepId: badRpc
                    timeout: 5000
                    rpcMethod: "\$sourceDescriptions.rpc.CalculatorService/Missing"
                    rpcProtocol: twirp
            YAML);

        $unclaimedGraphqlDoc = $arazzo->document()->loadFromYaml(<<<'YAML'
            arazzo: "1.2.0"
            info: { title: Unclaimed GraphQL, version: "1" }
            sourceDescriptions:
              - { name: gql, url: https://gql.example/schema.graphql, type: graphql }
            workflows:
              - workflowId: wf
                steps:
                  - stepId: gqlStep
                    timeout: 5000
                    graphqlOperation:
                      schema: "$sourceDescriptions.gql"
                      operation: "query Ping { ping }"
            YAML);

        $soapPreflight = $arazzo->runner()->preflight($missingSoapDoc, 'wf');
        expect($soapPreflight->isValid())->toBeFalse()
            ->and($soapPreflight->errors[0]->code)->toBe('preflight.operation_unresolvable');

        $rpcPreflight = $arazzo->runner()->preflight($missingRpcDoc, 'wf');
        expect($rpcPreflight->isValid())->toBeFalse()
            ->and($rpcPreflight->errors[0]->code)->toBe('preflight.operation_unresolvable');

        $gqlPreflight = $arazzo->runner()->preflight($unclaimedGraphqlDoc, 'wf');
        expect($gqlPreflight->isValid())->toBeFalse()
            ->and($gqlPreflight->errors[0]->code)->toBe('preflight.no_executor');

        expect(fn () => $arazzo->runner()->run($missingSoapDoc, 'wf'))->toThrow(PreflightFailureException::class);
        expect(fn () => $arazzo->runner()->run($missingRpcDoc, 'wf'))->toThrow(PreflightFailureException::class);
        expect(fn () => $arazzo->runner()->run($unclaimedGraphqlDoc, 'wf'))->toThrow(PreflightFailureException::class);
        expect($client->requests)->toBeEmpty();
    } finally {
        integrationCleanupDir($dir);
    }
});

it('memoizes raw WSDL and Protobuf fetches once per source across preflight and multi-step execution', function (): void {
    $wsdlXml = (string) file_get_contents(__DIR__.'/../../../protocol-soap/tests/fixtures/calculator.wsdl');
    $protoText = (string) file_get_contents(__DIR__.'/../../../protocol-rpc/tests/Fixtures/calculator.proto');

    $countingFetcher = new class(['mem://calc.wsdl' => $wsdlXml, 'https://rpc.example/calc.proto' => $protoText]) implements SourceFetcherInterface
    {
        /** @var array<string, int> */
        public array $hits = [];

        /** @param array<string, string> $blobs */
        public function __construct(private readonly array $blobs) {}

        public function fetch(string $urlOrPath, string $basePath = ''): string
        {
            $this->hits[$urlOrPath] = ($this->hits[$urlOrPath] ?? 0) + 1;

            return $this->blobs[$urlOrPath] ?? throw new RuntimeException("Unknown {$urlOrPath}");
        }
    };

    $soapResponse = '<?xml version="1.0" encoding="UTF-8"?><soap:Envelope xmlns:soap="http://schemas.xmlsoap.org/soap/envelope/"><soap:Body><AddResponse xmlns="urn:calculator"><result>3</result></AddResponse></soap:Body></soap:Envelope>';
    $client = new IntegrationRecordingClient([
        new Response(200, ['Content-Type' => 'text/xml; charset=utf-8'], $soapResponse),
        new Response(200, ['Content-Type' => 'text/xml; charset=utf-8'], $soapResponse),
        new Response(200, ['Content-Type' => 'application/protobuf'], integrationProtobufResult(7)),
        new Response(200, ['Content-Type' => 'application/protobuf'], integrationProtobufResult(9)),
    ]);

    $factory = new HttpFactory();
    $sources = Sources::make()->withPolicy(FetchPolicy::default()->withAllowAbsoluteLocalPaths(true))
        ->withPolicy(FetchPolicy::default()->withAllowedSchemes(['mem', 'http', 'https', 'file']))
        ->withFetcher('mem', $countingFetcher)
        ->withFetcher('https', $countingFetcher);

    $arazzo = Arazzo::make()
        ->withTransport(TransportContext::fromPsrClient($client, $factory))
        ->withProtocolPolicy(SoapPolicy::default()->withBlockPrivateNetworks(false)->withAllowUnsafeClient(true))
        ->withProtocolPolicy(RpcOutboundSafetyPolicy::default()->withAllowUnsafeClient(true))
        ->withSources($sources);

    $doc = $arazzo->document()->loadFromYaml(<<<'YAML'
        arazzo: "1.2.0"
        info: { title: Memoized Multi-Step, version: "1" }
        sourceDescriptions:
          - { name: soap, url: "mem://calc.wsdl", type: wsdl }
          - { name: rpc, url: "https://rpc.example/calc.proto", type: protobuf }
        workflows:
          - workflowId: repeated
            steps:
              - stepId: soap1
                timeout: 5000
                operationName: "$sourceDescriptions.soap.Add"
                parameters: [{ name: a, value: 1 }, { name: b, value: 2 }]
                successCriteria: [{ condition: "$statusCode == 200" }]
              - stepId: soap2
                timeout: 5000
                operationName: "$sourceDescriptions.soap.Add"
                parameters: [{ name: a, value: 1 }, { name: b, value: 2 }]
                successCriteria: [{ condition: "$statusCode == 200" }]
              - stepId: rpc1
                timeout: 5000
                rpcMethod: "$sourceDescriptions.rpc.CalculatorService/Add"
                rpcProtocol: twirp
                parameters: [{ name: a, value: 3 }, { name: b, value: 4 }]
                successCriteria: [{ condition: "$statusCode == 200" }]
              - stepId: rpc2
                timeout: 5000
                rpcMethod: "$sourceDescriptions.rpc.CalculatorService/Add"
                rpcProtocol: twirp
                parameters: [{ name: a, value: 4 }, { name: b, value: 5 }]
                successCriteria: [{ condition: "$statusCode == 200" }]
        YAML);

    // Inspect sources + preflight + execute all 4 steps on the same ArazzoFactory instance.
    $inspection = $arazzo->sources()->inspectSources($doc);
    $preflight = $arazzo->runner()->preflight($doc, 'repeated');
    $result = $arazzo->runner()->run($doc, 'repeated');

    expect($inspection->knownOperations->has('soap', 'Add'))->toBeTrue()
        ->and($inspection->knownOperations->has('rpc', 'CalculatorService/Add'))->toBeTrue()
        ->and($preflight->isValid())->toBeTrue()
        ->and($result->isSucceeded())->toBeTrue()
        ->and($countingFetcher->hits)->toBe([
            'mem://calc.wsdl' => 1,
            'https://rpc.example/calc.proto' => 1,
        ]);
});

it('executes a durable AsyncRunner workflow spanning SOAP -> AsyncAPI receive suspend/resume -> RPC', function (): void {
    [$dir, $wsdlPath, $protoPath] = integrationHybridFixturesDir();

    try {
        $client = new IntegrationRecordingClient([
            // Step 1: SOAP Add
            new Response(
                200,
                ['Content-Type' => 'text/xml; charset=utf-8'],
                '<?xml version="1.0" encoding="UTF-8"?><soap:Envelope xmlns:soap="http://schemas.xmlsoap.org/soap/envelope/"><soap:Body><AddResponse xmlns="urn:calculator"><result>12</result></AddResponse></soap:Body></soap:Envelope>',
            ),
            // Step 3 (after AsyncAPI receive resume): RPC Add
            new Response(200, ['Content-Type' => 'application/protobuf'], integrationProtobufResult(20)),
        ]);

        $factory = new HttpFactory();
        $queue = new SyncQueueDriver();
        $store = new InMemoryExecutionStore();
        $protoText = (string) file_get_contents($protoPath);
        $protoFetcher = new class($protoText) implements SourceFetcherInterface
        {
            public function __construct(private readonly string $protoText) {}

            public function fetch(string $urlOrPath, string $basePath = ''): string
            {
                return $this->protoText;
            }
        };

        $arazzo = Arazzo::make()
            ->withTransport(TransportContext::fromPsrClient($client, $factory)->withCorrelations(new ExecutionStoreCorrelationBridge($store)))
            ->withProtocolPolicy(SoapPolicy::default()->withBlockPrivateNetworks(false)->withAllowUnsafeClient(true))
            ->withProtocolPolicy(RpcOutboundSafetyPolicy::default()->withAllowUnsafeClient(true))
            ->withSources(Sources::make()->withPolicy(FetchPolicy::default()->withAllowAbsoluteLocalPaths(true))->withFetcher('https', $protoFetcher));

        $asyncRunner = $arazzo->asyncRunner()
            ->withStore($store)
            ->withQueueDriver($queue);

        $doc = $arazzo->document()->loadFromYaml(<<<YAML
            arazzo: "1.2.0"
            info: { title: Durable Hybrid Async, version: "1" }
            sourceDescriptions:
              - { name: soap, url: {$wsdlPath}, type: wsdl }
              - { name: rpc, url: https://rpc.example/twirp/demo.calculator.CalculatorService/Add, type: protobuf }
            workflows:
              - workflowId: durableHybrid
                steps:
                  - stepId: soapStep
                    timeout: 5000
                    operationName: "\$sourceDescriptions.soap.Add"
                    parameters: [{ name: a, value: 5 }, { name: b, value: 7 }]
                    successCriteria: [{ condition: "\$statusCode == 200" }]
                  - stepId: waitWebhook
                    timeout: 5000
                    action: receive
                    channelPath: https://broker.example/callbacks
                    correlationId: "\$inputs.corrId"
                    dependsOn: [soapStep]
                    successCriteria: [{ condition: "\$statusCode == 200" }]
                  - stepId: rpcStep
                    timeout: 5000
                    rpcMethod: "\$sourceDescriptions.rpc.CalculatorService/Add"
                    rpcProtocol: twirp
                    dependsOn: [waitWebhook]
                    parameters:
                      - { name: a, value: 12 }
                      - { name: b, value: 8 }
                    successCriteria: [{ condition: "\$statusCode == 200" }]
            YAML);

        $executionId = $asyncRunner->start($doc, 'durableHybrid', ['corrId' => 'corr-hybrid-1'], executionId: 'durable-1');
        expect($executionId)->toBe('durable-1')
            ->and($queue->dispatched)->toHaveCount(1);

        // Drain until suspended at waitWebhook (SOAP runs, then receive suspends).
        while ($slot = array_shift($queue->dispatched)) {
            /** @var ExecuteStepJob $job */
            $job = $slot['job'];
            $asyncRunner->handleStep($job);
        }

        expect($store->statusOf('durable-1'))->toBe(ExecutionStatus::Running)
            ->and($store->hasPendingCorrelations('durable-1'))->toBeTrue()
            ->and($client->requests)->toHaveCount(1);

        // Resume the AsyncAPI correlation and drain the remaining RPC step.
        $asyncRunner->resumeCorrelation('corr-hybrid-1', [
            'statusCode' => 200,
            'headers' => ['Content-Type' => 'application/json'],
            'body' => ['approved' => true],
        ]);

        while ($slot = array_shift($queue->dispatched)) {
            /** @var ExecuteStepJob $job */
            $job = $slot['job'];
            $asyncRunner->handleStep($job);
        }

        expect($store->statusOf('durable-1'))->toBe(ExecutionStatus::Succeeded)
            ->and($client->requests)->toHaveCount(2)
            ->and((string) $client->requests[0]->getUri())->toBe('http://localhost:8080/soap/calculator')
            ->and((string) $client->requests[1]->getUri())->toBe('https://rpc.example/twirp/demo.calculator.CalculatorService/Add');

        // AsyncRunner::start() also enforces multi-protocol preflight before enqueueing any job.
        $badDoc = $arazzo->document()->loadFromYaml(<<<YAML
            arazzo: "1.2.0"
            info: { title: Bad Durable SOAP, version: "1" }
            sourceDescriptions:
              - { name: soap, url: {$wsdlPath}, type: wsdl }
            workflows:
              - workflowId: badWf
                steps:
                  - stepId: s1
                    timeout: 5000
                    operationName: "\$sourceDescriptions.soap.NoSuchOp"
            YAML);

        expect(fn () => $asyncRunner->start($badDoc, 'badWf'))->toThrow(PreflightFailureException::class);
        expect($queue->dispatched)->toBeEmpty();
    } finally {
        integrationCleanupDir($dir);
    }
});

it('plugs a custom third-party GraphQL protocol extension (normalizer + preflight + executor) end-to-end', function (): void {
    $dir = sys_get_temp_dir().'/arazzo_gql_ext_'.uniqid();
    mkdir($dir, 0777, true);
    $schemaPath = $dir.'/schema.graphql';
    file_put_contents($schemaPath, "type Query {\n  GetUser: User\n  ListOrders: [Order]\n}\n");

    try {
        $graphqlNormalizer = new class() implements SourceNormalizerInterface
        {
            public function sourceType(): SourceType
            {
                return SourceType::Graphql;
            }

            public function normalize(SourceDescription $source, string $rawContent, ?ArazzoDocument $document = null): array
            {
                if (!str_contains($rawContent, 'type Query')) {
                    throw new RuntimeException('Invalid GraphQL SDL');
                }

                preg_match_all('/^\s+([A-Za-z_][A-Za-z0-9_]*)\s*:/m', $rawContent, $matches);
                $ops = [];
                foreach ($matches[1] as $field) {
                    $resolved = new ResolvedOperation(
                        source: $source,
                        normalized: new NormalizedOpenApiOperation(
                            path: $field,
                            method: 'POST',
                            resolvedServerUrl: 'https://gql.example/graphql',
                        ),
                    );
                    $ops[$field] = $resolved;
                    $ops['$sourceDescriptions.'.$source->name.'.'.$field] = $resolved;
                }

                return $ops;
            }
        };

        $graphqlExtension = new class($graphqlNormalizer) implements ProtocolExtensionInterface
        {
            public function __construct(private readonly SourceNormalizerInterface $normalizer) {}

            public function register(ProtocolContext $context, ProtocolBindings $bindings): ProtocolBindings
            {
                $executor = new class($context, $this->normalizer) implements OperationExecutorPluginInterface
                {
                    public function __construct(
                        private readonly ProtocolContext $context,
                        private readonly SourceNormalizerInterface $normalizer,
                    ) {}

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
                        return $step->target->isGraphql();
                    }

                    public function preflight(Step $step, ArazzoDocument $document): void
                    {
                        $op = $step->target->graphqlOperation;
                        if ($op === null || !str_starts_with($op->schema, '$sourceDescriptions.')) {
                            throw new RuntimeException('Missing GraphQL source reference.');
                        }

                        $sourceName = substr($op->schema, strlen('$sourceDescriptions.'));
                        $source = $document->findSource($sourceName);
                        if ($source === null || $source->type !== SourceType::Graphql) {
                            throw new RuntimeException("Unknown GraphQL source '{$sourceName}'.");
                        }

                        $raw = $this->context->sources->fetcher->fetch($source->url);
                        $index = $this->normalizer->normalize($source, $raw, $document);

                        preg_match('/(?:query|mutation)\s+([A-Za-z_][A-Za-z0-9_]*)/', $op->operation, $m);
                        $opName = $m[1] ?? '';
                        if ($opName === '' || !isset($index[$opName])) {
                            throw new RuntimeException("Unknown GraphQL operation '{$opName}'.");
                        }
                    }

                    public function execute(Step $step, WorkflowContext $context, ArazzoDocument $document, string $executionId): StepExecutionOutcome
                    {
                        $this->preflight($step, $document);
                        $query = $step->target->graphqlOperation?->operation ?? '';
                        $request = $this->context->transport->requestFactory
                            ->createRequest('POST', 'https://gql.example/graphql')
                            ->withHeader('Content-Type', 'application/json')
                            ->withBody($this->context->transport->streamFactory->createStream(
                                (string) json_encode(['query' => $query]),
                            ));

                        $response = $this->context->transport->httpClient->sendRequest($request);
                        $decoded = json_decode((string) $response->getBody(), true);

                        return StepExecutionOutcome::resolved(
                            $response->getStatusCode(),
                            ['Content-Type' => 'application/json'],
                            is_array($decoded) ? $decoded : null,
                        );
                    }
                };

                return $bindings
                    ->withExecutor($executor)
                    ->withSourceNormalizer($this->normalizer);
            }
        };

        $client = new IntegrationRecordingClient([
            new Response(200, ['Content-Type' => 'application/json'], '{"data":{"user":{"name":"Ada"}}}'),
        ]);

        $httpFactory = new HttpFactory();
        $base = Arazzo::make()
            ->withTransport(TransportContext::fromPsrClient($client, $httpFactory))
            ->withSources(
                Sources::make()
                    ->withPolicy(FetchPolicy::default()->withAllowAbsoluteLocalPaths(true))
                    ->withHttpClient($client, $httpFactory),
            );
        $withGraphql = $base->withExtension($graphqlExtension);

        $validDoc = $withGraphql->document()->loadFromYaml(<<<YAML
            arazzo: "1.2.0"
            info: { title: GraphQL Extension Test, version: "1" }
            sourceDescriptions:
              - { name: gql, url: {$schemaPath}, type: graphql }
            workflows:
              - workflowId: fetchUser
                steps:
                  - stepId: getUser
                    timeout: 5000
                    graphqlOperation:
                      schema: "\$sourceDescriptions.gql"
                      operation: "query GetUser { GetUser { name } }"
                    successCriteria:
                      - condition: "\$statusCode == 200"
                    outputs:
                      userName: "\$response.body#/data/user/name"
                outputs:
                  name: "\$steps.getUser.outputs.userName"
            YAML);

        $badOpDoc = $withGraphql->document()->loadFromYaml(<<<YAML
            arazzo: "1.2.0"
            info: { title: GraphQL Bad Op, version: "1" }
            sourceDescriptions:
              - { name: gql, url: {$schemaPath}, type: graphql }
            workflows:
              - workflowId: badWf
                steps:
                  - stepId: badStep
                    timeout: 5000
                    graphqlOperation:
                      schema: "\$sourceDescriptions.gql"
                      operation: "query DeleteEverything { nuke }"
            YAML);

        // 1. Source inspection uses the GraphQL normalizer wired via ProtocolBindings.
        $inspection = $withGraphql->sources()->inspectSources($validDoc, $dir);
        expect($inspection->resolutions->get('gql')?->isOk())->toBeTrue()
            ->and($inspection->knownOperations->has('gql', 'GetUser'))->toBeTrue()
            ->and($inspection->knownOperations->has('gql', 'ListOrders'))->toBeTrue()
            ->and($base->sources()->findNormalizer(SourceType::Graphql))->toBeNull();

        // 2. Preflight validates against the SDL and rejects unknown GraphQL operations.
        $gqlValidPreflight = $withGraphql->runner()->preflight($validDoc, 'fetchUser');
        expect($gqlValidPreflight->errors)->toBe([])
            ->and($gqlValidPreflight->isValid())->toBeTrue()
            ->and($withGraphql->runner()->preflight($badOpDoc, 'badWf')->errors[0]->code)->toBe('preflight.operation_unresolvable')
            ->and($base->runner()->preflight($validDoc, 'fetchUser')->errors[0]->code)->toBe('preflight.no_executor');

        // 3. Full execution through Arazzo facade + arazzo() helper works end-to-end.
        Arazzo::swap($withGraphql);
        try {
            $result = arazzo()->runner()->run($validDoc, 'fetchUser');

            expect($result->isSucceeded())->toBeTrue()
                ->and($result->outputs)->toBe(['name' => 'Ada'])
                ->and($client->requests)->toHaveCount(1)
                ->and((string) $client->requests[0]->getUri())->toBe('https://gql.example/graphql')
                ->and(json_decode($client->bodies[0], true))->toBe(['query' => 'query GetUser { GetUser { name } }']);
        } finally {
            Arazzo::reset();
        }
    } finally {
        integrationCleanupDir($dir);
    }
});

it('evaluates falsy JSONPath and XPath criteria consistently across HTTP and SOAP steps via Arazzo::runner()', function (): void {
    [$dir, $wsdlPath] = integrationHybridFixturesDir();

    try {
        $client = new IntegrationRecordingClient([
            new Response(200, ['Content-Type' => 'application/json'], '{"errorCount":0,"retryable":false,"note":""}'),
            new Response(
                200,
                ['Content-Type' => 'text/xml; charset=utf-8'],
                '<?xml version="1.0" encoding="UTF-8"?><soap:Envelope xmlns:soap="http://schemas.xmlsoap.org/soap/envelope/"><soap:Body><AddResponse xmlns="urn:calculator"><result>0</result></AddResponse></soap:Body></soap:Envelope>',
            ),
        ]);

        $factory = new HttpFactory();
        $sources = Sources::make()->withPolicy(FetchPolicy::default()->withAllowAbsoluteLocalPaths(true))
            ->withHttpClient($client, $factory)
            ->withDocument(integrationOpenApiOperandsDoc());

        $configured = Arazzo::make()
            ->withTransport(TransportContext::fromPsrClient($client, $factory))
            ->withProtocolPolicy(HttpPolicy::default()->withSafety(
                OutboundSafetyPolicy::default()->withTransfer(TransferPolicy::default()->withAllowUnsafeClient(true)),
            ))
            ->withProtocolPolicy(SoapPolicy::default()->withBlockPrivateNetworks(false)->withAllowUnsafeClient(true))
            ->withSources($sources);

        Arazzo::swap($configured);

        try {
            $doc = Arazzo::document()->loadFromYaml(<<<YAML
                arazzo: "1.2.0"
                info: { title: Falsy Criteria Across Protocols, version: "1" }
                sourceDescriptions:
                  - { name: rest, url: https://rest.example/openapi.json, type: openapi }
                  - { name: soap, url: {$wsdlPath}, type: wsdl }
                workflows:
                  - workflowId: falsyCheck
                    steps:
                      - stepId: httpZero
                        timeout: 5000
                        operationId: "\$sourceDescriptions.rest.getOperands"
                        successCriteria:
                          - { context: "\$response.body", condition: "$.errorCount", type: jsonpath }
                          - { context: "\$response.body", condition: "$.retryable", type: jsonpath }
                          - { context: "\$response.body", condition: "$.note", type: jsonpath }
                      - stepId: soapZero
                        timeout: 5000
                        operationName: "\$sourceDescriptions.soap.Add"
                        parameters: [{ name: a, value: 0 }, { name: b, value: 0 }]
                        successCriteria:
                          - { context: "\$response.body", condition: "//*[local-name()='result']", type: xpath }
                          - { context: "\$response.body", condition: "//*[local-name()='result'] = 0", type: xpath }
                YAML);

            $result = Arazzo::runner()->run($doc, 'falsyCheck');

            expect($result->isSucceeded())->toBeTrue()
                ->and($result->stepResults['httpZero']->success)->toBeTrue()
                ->and($result->stepResults['soapZero']->success)->toBeTrue();
        } finally {
            Arazzo::reset();
        }
    } finally {
        integrationCleanupDir($dir);
    }
});
