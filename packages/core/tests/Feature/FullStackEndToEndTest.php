<?php

declare(strict_types=1);

use Alama\Arazzo\Arazzo;
use Alama\Arazzo\Contracts\Composition\TransportContext;
use Alama\Arazzo\Contracts\Interfaces\SourceFetcherInterface;
use Alama\Arazzo\Contracts\Interfaces\ValidationRuleInterface;
use Alama\Arazzo\Contracts\Spec\ArazzoDocument;
use Alama\Arazzo\Contracts\Spec\Enum\ExecutionStatus;
use Alama\Arazzo\Contracts\Spec\Enum\SourceType;
use Alama\Arazzo\Contracts\Spec\PendingCorrelation;
use Alama\Arazzo\Contracts\Spec\SourceDocument;
use Alama\Arazzo\Contracts\Validation\ErrorCollector;
use Alama\Arazzo\Contracts\Validation\SymbolTable;
use Alama\Arazzo\Document\Document;
use Alama\Arazzo\Protocol\Http\Policy\HttpPolicy;
use Alama\Arazzo\Protocol\Http\Policy\OutboundSafetyPolicy;
use Alama\Arazzo\Protocol\Http\Policy\TransferPolicy;
use Alama\Arazzo\Protocol\Rpc\Policy\RpcOutboundSafetyPolicy;
use Alama\Arazzo\Protocol\Rpc\Protocol\RpcMessageCodec;
use Alama\Arazzo\Protocol\Soap\Policy\SoapPolicy;
use Alama\Arazzo\Runner\Data\ExecuteStepJob;
use Alama\Arazzo\Runner\Execution\Defaults\ExecutionStoreCorrelationBridge;
use Alama\Arazzo\Runner\ExecutionStoreInterface;
use Alama\Arazzo\Runner\Queue\SyncQueueDriver;
use Alama\Arazzo\Runner\Store\InMemoryDefinitionStore;
use Alama\Arazzo\Runtime\State\FileStateStore;
use Alama\Arazzo\Sources\Policy\FetchPolicy;
use Alama\Arazzo\Sources\Sources;
use GuzzleHttp\Psr7\HttpFactory;
use GuzzleHttp\Psr7\Response;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

final class FullStackRecordingClient implements ClientInterface
{
    /** @var list<RequestInterface> */
    public array $requests = [];

    /** @var list<string> */
    public array $bodies = [];

    /**
     * @param  list<ResponseInterface>  $responses
     */
    public function __construct(private array $responses = []) {}

    public function sendRequest(RequestInterface $request): ResponseInterface
    {
        $this->requests[] = $request;
        $this->bodies[] = (string) $request->getBody();

        return array_shift($this->responses) ?? new Response(200, ['Content-Type' => 'application/json'], '{}');
    }
}

final class CoreDiskExecutionStore implements ExecutionStoreInterface
{
    private readonly FileStateStore $stateStore;

    private readonly string $metaDir;

    public function __construct(string $dir)
    {
        $this->stateStore = new FileStateStore($dir.'/state');
        $this->metaDir = $dir.'/meta';
        if (!is_dir($this->metaDir)) {
            mkdir($this->metaDir, 0777, true);
        }
    }

    public function saveState(string $executionId, array $state, ?int $ttlSeconds = null): void
    {
        $this->stateStore->save($executionId, $state, $ttlSeconds);
    }

    public function loadState(string $executionId): ?array
    {
        return $this->stateStore->load($executionId);
    }

    public function deleteState(string $executionId): void
    {
        $this->stateStore->delete($executionId);
    }

    public function markStarted(string $executionId, string $definitionId, string $workflowId): void
    {
        $statuses = $this->read('statuses.json');
        $statuses[$executionId] = ExecutionStatus::Running->value;
        $this->write('statuses.json', $statuses);
    }

    public function markCompleted(string $executionId, ExecutionStatus $status): void
    {
        $statuses = $this->read('statuses.json');
        $statuses[$executionId] = $status->value;
        $this->write('statuses.json', $statuses);
    }

    public function statusOf(string $executionId): ?ExecutionStatus
    {
        $val = $this->read('statuses.json')[$executionId] ?? null;

        return is_string($val) ? ExecutionStatus::tryFrom($val) : null;
    }

    public function saveCorrelation(
        string $correlationId,
        string $executionId,
        string $stepId,
        string $channelPath,
        ?int $timeoutSeconds = null,
    ): void {
        $corrs = $this->read('correlations.json');
        $corrs[$correlationId] = compact('correlationId', 'executionId', 'stepId', 'channelPath');
        $this->write('correlations.json', $corrs);
    }

    public function findCorrelation(string $correlationId): ?PendingCorrelation
    {
        $row = $this->read('correlations.json')[$correlationId] ?? null;
        if (!is_array($row)) {
            return null;
        }

        return new PendingCorrelation(
            correlationId: (string) $row['correlationId'],
            executionId: (string) $row['executionId'],
            stepId: (string) $row['stepId'],
            channelPath: (string) $row['channelPath'],
        );
    }

    public function consumeCorrelation(string $correlationId): void
    {
        $corrs = $this->read('correlations.json');
        unset($corrs[$correlationId]);
        $this->write('correlations.json', $corrs);
    }

    public function hasPendingCorrelations(string $executionId): bool
    {
        foreach ($this->read('correlations.json') as $row) {
            if (is_array($row) && ($row['executionId'] ?? null) === $executionId) {
                return true;
            }
        }

        return false;
    }

    /** @return array<string, mixed> */
    private function read(string $file): array
    {
        $path = $this->metaDir.'/'.$file;
        if (!is_file($path)) {
            return [];
        }

        $decoded = json_decode((string) file_get_contents($path), true);

        return is_array($decoded) ? $decoded : [];
    }

    /** @param array<string, mixed> $data */
    private function write(string $file, array $data): void
    {
        file_put_contents($this->metaDir.'/'.$file, json_encode($data, JSON_THROW_ON_ERROR));
    }
}

function fullStackFixtures(): array
{
    $dir = sys_get_temp_dir().'/arazzo_fullstack_'.uniqid();
    mkdir($dir, 0777, true);
    $wsdl = $dir.'/calculator.wsdl';
    $proto = $dir.'/calculator.proto';
    copy(__DIR__.'/../../../protocol-soap/tests/fixtures/calculator.wsdl', $wsdl);
    copy(__DIR__.'/../../../protocol-rpc/tests/Fixtures/calculator.proto', $proto);

    return [$dir, $wsdl, $proto];
}

function fullStackCleanup(string $dir): void
{
    foreach ([$dir.'/state', $dir.'/meta', $dir] as $d) {
        if (is_dir($d)) {
            array_map('unlink', glob($d.'/*') ?: []);
            @rmdir($d);
        }
    }
}

function fullStackProtoResult(int $result): string
{
    return (new RpcMessageCodec())->encodeBinary(
        [['name' => 'result', 'type' => 'int32', 'number' => 1, 'repeated' => false]],
        ['result' => $result],
    );
}

it('orchestrates a parent HTTP workflow invoking a child SOAP+RPC sub-workflow with transient retry and SOAP fault recovery branch', function (): void {
    [$dir, $wsdl, $proto] = fullStackFixtures();

    try {
        $restSource = new SourceDocument(
            name: 'rest',
            type: SourceType::Openapi,
            canonicalUri: 'https://rest.example/openapi.json',
            content: [
                'openapi' => '3.0.3',
                'info' => ['title' => 'Rest API', 'version' => '1.0'],
                'servers' => [['url' => 'https://198.51.100.10']],
                'paths' => [
                    '/seed' => ['get' => ['operationId' => 'getSeed', 'responses' => ['200' => ['description' => 'OK']]]],
                    '/fallback' => ['post' => ['operationId' => 'recordFallback', 'responses' => ['200' => ['description' => 'OK']]]],
                ],
            ],
        );

        $soapOk = '<?xml version="1.0" encoding="UTF-8"?><soap:Envelope xmlns:soap="http://schemas.xmlsoap.org/soap/envelope/"><soap:Body><AddResponse xmlns="urn:calculator"><result>11</result></AddResponse></soap:Body></soap:Envelope>';
        $soapFault = '<?xml version="1.0" encoding="UTF-8"?><soap:Envelope xmlns:soap="http://schemas.xmlsoap.org/soap/envelope/"><soap:Body><soap:Fault><faultcode>soap:Server</faultcode><faultstring>Overload</faultstring></soap:Fault></soap:Body></soap:Envelope>';

        $client = new FullStackRecordingClient([
            // Workflow 1: HTTP seed -> Child SOAP (503 retry, then 200 -> 11) -> Child RPC (11 + 9 = 20)
            new Response(200, ['Content-Type' => 'application/json'], '{"x":5,"y":6}'),
            new Response(503, ['Content-Type' => 'text/xml'], ''),
            new Response(200, ['Content-Type' => 'text/xml; charset=utf-8'], $soapOk),
            new Response(200, ['Content-Type' => 'application/protobuf'], fullStackProtoResult(20)),
            // Workflow 2: SOAP Fault triggers onFailure: goto -> HTTP fallback
            new Response(200, ['Content-Type' => 'text/xml; charset=utf-8'], $soapFault),
            new Response(200, ['Content-Type' => 'application/json'], '{"recovered":true,"source":"fallback"}'),
        ]);

        $factory = new HttpFactory();
        $protoText = (string) file_get_contents($proto);
        $protoFetcher = new class($protoText) implements SourceFetcherInterface
        {
            public function __construct(private readonly string $protoText) {}

            public function fetch(string $urlOrPath, string $basePath = ''): string
            {
                return $this->protoText;
            }
        };
        $unsafeHttpPolicy = HttpPolicy::default()->withSafety(
            OutboundSafetyPolicy::default()->withTransfer(TransferPolicy::default()->withAllowUnsafeClient(true)),
        );
        $arazzo = Arazzo::make()
            ->withTransport(TransportContext::fromPsrClient($client, $factory))
            ->withProtocolPolicy($unsafeHttpPolicy)
            ->withProtocolPolicy(SoapPolicy::default()->withBlockPrivateNetworks(false)->withAllowUnsafeClient(true))
            ->withProtocolPolicy(RpcOutboundSafetyPolicy::default()->withAllowUnsafeClient(true))
            ->withSources(Sources::make()->withPolicy(FetchPolicy::default()->withAllowAbsoluteLocalPaths(true))->withHttpClient($client, $factory)->withFetcher('https', $protoFetcher)->withDocument($restSource));

        $doc = $arazzo->document()->loadFromYaml(<<<YAML
            arazzo: "1.2.0"
            info: { title: Cross-Protocol Sub-Workflow & Recovery, version: "1.0" }
            sourceDescriptions:
              - { name: rest, url: https://rest.example/openapi.json, type: openapi }
              - { name: soap, url: {$wsdl}, type: wsdl }
              - { name: rpc, url: https://rpc.example/twirp/demo.calculator.CalculatorService/Add, type: protobuf }
            workflows:
              - workflowId: parentSaga
                steps:
                  - stepId: getSeed
                    timeout: 5000
                    operationId: "\$sourceDescriptions.rest.getSeed"
                    successCriteria: [{ condition: "\$statusCode == 200" }]
                    outputs: { x: "\$response.body#/x", y: "\$response.body#/y" }
                  - stepId: runMathChild
                    timeout: 5000
                    workflowId: mathChild
                    parameters:
                      - { name: a, value: "\$steps.getSeed.outputs.x" }
                      - { name: b, value: "\$steps.getSeed.outputs.y" }
                      - { name: bonus, value: "\$inputs.bonus" }
                outputs:
                  grandTotal: "\$steps.runMathChild.outputs.childResult"

              - workflowId: mathChild
                steps:
                  - stepId: soapAdd
                    timeout: 5000
                    operationName: "\$sourceDescriptions.soap.Add"
                    parameters:
                      - { name: a, value: "\$inputs.a" }
                      - { name: b, value: "\$inputs.b" }
                    successCriteria: [{ condition: "\$statusCode == 200" }]
                    onFailure:
                      - { name: retrySoap, type: retry, retryLimit: 2, retryAfter: 0 }
                    outputs:
                      sum:
                        context: "\$response.body"
                        selector: "//*[local-name()='result']/text()"
                        type: xpath
                  - stepId: rpcBonus
                    timeout: 5000
                    rpcMethod: "\$sourceDescriptions.rpc.CalculatorService/Add"
                    rpcProtocol: twirp
                    parameters:
                      - { name: a, value: "\$steps.soapAdd.outputs.sum" }
                      - { name: b, value: "\$inputs.bonus" }
                    successCriteria: [{ condition: "\$statusCode == 200" }]
                    outputs:
                      total: "\$response.body#/result"
                outputs:
                  childResult: "\$steps.rpcBonus.outputs.total"

              - workflowId: soapRecovery
                steps:
                  - stepId: riskySoap
                    timeout: 5000
                    operationName: "\$sourceDescriptions.soap.Add"
                    parameters: [{ name: a, value: 1 }, { name: b, value: 2 }]
                    successCriteria: [{ condition: "\$statusCode == 200" }]
                    onFailure:
                      - { name: recoverHttp, type: goto, stepId: httpFallback }
                  - stepId: httpFallback
                    timeout: 5000
                    operationId: "\$sourceDescriptions.rest.recordFallback"
                    successCriteria: [{ condition: "\$statusCode == 200" }]
                    outputs: { source: "\$response.body#/source" }
                outputs:
                  resolvedBy: "\$steps.httpFallback.outputs.source"
            YAML);

        // Execute parent -> child SOAP (retried!) -> child RPC.
        $saga = $arazzo->runner()->run($doc, 'parentSaga', ['bonus' => 9]);
        expect($saga->isSucceeded())->toBeTrue()
            ->and($saga->outputs)->toBe(['grandTotal' => 20])
            ->and($client->requests)->toHaveCount(4)
            ->and($client->bodies[2])->toContain('<a>5</a>')->toContain('<b>6</b>');

        // Execute SOAP Fault -> HTTP recovery branch.
        $recovered = $arazzo->runner()->run($doc, 'soapRecovery');
        expect($recovered->isSucceeded())->toBeTrue()
            ->and($recovered->outputs)->toBe(['resolvedBy' => 'fallback'])
            ->and($client->requests)->toHaveCount(6);
    } finally {
        fullStackCleanup($dir);
    }
});

it('runs full validate + inspectSources + preflight + run on one ArazzoFactory while keeping concurrent instances and Arazzo::swap() isolated', function (): void {
    [$dir, $wsdl] = fullStackFixtures();

    try {
        $restSource = new SourceDocument(
            name: 'rest',
            type: SourceType::Openapi,
            canonicalUri: 'https://rest.example/openapi.json',
            content: [
                'openapi' => '3.0.3',
                'info' => ['title' => 'Rest', 'version' => '1.0'],
                'servers' => [['url' => 'https://198.51.100.10']],
                'paths' => ['/ping' => ['get' => ['operationId' => 'ping', 'responses' => ['200' => ['description' => 'OK']]]]],
            ],
        );

        $client = new FullStackRecordingClient([
            new Response(200, ['Content-Type' => 'application/json'], '{"ok":true}'),
            new Response(
                200,
                ['Content-Type' => 'text/xml; charset=utf-8'],
                '<?xml version="1.0" encoding="UTF-8"?><soap:Envelope xmlns:soap="http://schemas.xmlsoap.org/soap/envelope/"><soap:Body><AddResponse xmlns="urn:calculator"><result>8</result></AddResponse></soap:Body></soap:Envelope>',
            ),
        ]);
        $factory = new HttpFactory();

        $strictOrgRule = new class() implements ValidationRuleInterface
        {
            public function code(): string
            {
                return 'org.require_summary';
            }

            public function check(ArazzoDocument $doc, SymbolTable $symbols, ErrorCollector $errors): void
            {
                if ($doc->info->summary === null) {
                    $errors->error($this->code(), 'info.summary required', '/info');
                }
            }
        };

        $standard = Arazzo::make()
            ->withTransport(TransportContext::fromPsrClient($client, $factory))
            ->withProtocolPolicy(HttpPolicy::default()->withSafety(
                OutboundSafetyPolicy::default()->withTransfer(TransferPolicy::default()->withAllowUnsafeClient(true)),
            ))
            ->withProtocolPolicy(SoapPolicy::default()->withBlockPrivateNetworks(false)->withAllowUnsafeClient(true))
            ->withSources(Sources::make()->withPolicy(FetchPolicy::default()->withAllowAbsoluteLocalPaths(true))->withHttpClient($client, $factory)->withDocument($restSource));

        $strictDocFacade = $standard->document()->withRule($strictOrgRule);
        $plainFactory = Arazzo::make();

        $doc = $standard->document()->loadFromYaml(<<<YAML
            arazzo: "1.2.0"
            info: { title: Full Pipeline, version: "1.0" }
            sourceDescriptions:
              - { name: rest, url: https://rest.example/openapi.json, type: openapi }
              - { name: soap, url: {$wsdl}, type: wsdl }
            workflows:
              - workflowId: pipeline
                steps:
                  - stepId: ping
                    timeout: 5000
                    operationId: "\$sourceDescriptions.rest.ping"
                    successCriteria: [{ condition: "\$statusCode == 200" }]
                  - stepId: add
                    timeout: 5000
                    operationName: "\$sourceDescriptions.soap.Add"
                    parameters: [{ name: a, in: body, value: 3 }, { name: b, in: body, value: 5 }]
                    successCriteria: [{ condition: "\$statusCode == 200" }]
                    outputs:
                      sum:
                        context: "\$response.body"
                        selector: "//*[local-name()='result']/text()"
                        type: xpath
                outputs:
                  sum: "\$steps.add.outputs.sum"
            YAML);

        // Full pipeline on $standard: inspect -> validate -> preflight -> run.
        $inspection = $standard->sources()->inspectSources($doc, $dir);
        $validation = $standard->document()->validate($doc, $inspection->knownOperations, $inspection->resolutions);
        $preflight = $standard->runner()->preflight($doc, 'pipeline');

        expect($inspection->knownOperations->has('rest', 'ping'))->toBeTrue()
            ->and($inspection->knownOperations->has('soap', 'Add'))->toBeTrue()
            ->and($validation->isValid())->toBeTrue()
            ->and($preflight->isValid())->toBeTrue();

        // Concurrent customized Document and sibling Arazzo::make() stay isolated from $standard.
        expect($strictDocFacade->validate($doc)->isValid())->toBeFalse()
            ->and($standard->document()->validate($doc)->isValid())->toBeTrue()
            ->and($plainFactory->sources())->not->toBe($standard->sources());

        // Static Arazzo facade + arazzo() helper respect swap() and clean reset().
        Arazzo::swap($standard);
        try {
            $result = arazzo()->runner()->run($doc, 'pipeline');
            expect($result->isSucceeded())->toBeTrue()
                ->and($result->outputs)->toBe(['sum' => '8']);
        } finally {
            Arazzo::reset();
        }
    } finally {
        fullStackCleanup($dir);
    }
});

it('suspends a SOAP+AsyncAPI+RPC AsyncRunner execution to disk and completes it from a brand-new Arazzo::make() instance', function (): void {
    [$dir, $wsdl, $proto] = fullStackFixtures();

    try {
        $docYaml = <<<YAML
            arazzo: "1.2.0"
            info: { title: Cross-Instance Disk Async, version: "1.0" }
            sourceDescriptions:
              - { name: soap, url: {$wsdl}, type: wsdl }
              - { name: rpc, url: https://rpc.example/twirp/demo.calculator.CalculatorService/Add, type: protobuf }
            workflows:
              - workflowId: restartable
                steps:
                  - stepId: soapInit
                    timeout: 5000
                    operationName: "\$sourceDescriptions.soap.Add"
                    parameters: [{ name: a, value: 4 }, { name: b, value: 6 }]
                    successCriteria: [{ condition: "\$statusCode == 200" }]
                    outputs:
                      soapSum:
                        context: "\$response.body"
                        selector: "//*[local-name()='result']/text()"
                        type: xpath
                  - stepId: waitWebhook
                    timeout: 5000
                    action: receive
                    channelPath: https://broker.example/resume
                    correlationId: "\$inputs.corr"
                    dependsOn: [soapInit]
                    successCriteria: [{ condition: "\$statusCode == 200" }]
                    outputs:
                      delta: "\$response.body#/delta"
                  - stepId: rpcFinish
                    timeout: 5000
                    rpcMethod: "\$sourceDescriptions.rpc.CalculatorService/Add"
                    rpcProtocol: twirp
                    dependsOn: [waitWebhook]
                    parameters:
                      - { name: a, value: "\$steps.soapInit.outputs.soapSum" }
                      - { name: b, value: "\$steps.waitWebhook.outputs.delta" }
                    successCriteria: [{ condition: "\$statusCode == 200" }]
            YAML;

        $protoText = (string) file_get_contents($proto);
        $protoFetcher = new class($protoText) implements SourceFetcherInterface
        {
            public function __construct(private readonly string $protoText) {}

            public function fetch(string $urlOrPath, string $basePath = ''): string
            {
                return $this->protoText;
            }
        };

        // --- Instance 1: Start, run SOAP, suspend at waitWebhook, persist to disk ---
        $store1 = new CoreDiskExecutionStore($dir);
        $queue1 = new SyncQueueDriver();
        $client1 = new FullStackRecordingClient([
            new Response(
                200,
                ['Content-Type' => 'text/xml; charset=utf-8'],
                '<?xml version="1.0" encoding="UTF-8"?><soap:Envelope xmlns:soap="http://schemas.xmlsoap.org/soap/envelope/"><soap:Body><AddResponse xmlns="urn:calculator"><result>10</result></AddResponse></soap:Body></soap:Envelope>',
            ),
        ]);

        $arazzo1 = Arazzo::make()
            ->withTransport(
                TransportContext::fromPsrClient($client1, new HttpFactory())
                    ->withCorrelations(new ExecutionStoreCorrelationBridge($store1)),
            )
            ->withProtocolPolicy(SoapPolicy::default()->withBlockPrivateNetworks(false)->withAllowUnsafeClient(true))
            ->withSources(Sources::make()->withPolicy(FetchPolicy::default()->withAllowAbsoluteLocalPaths(true))->withFetcher('https', $protoFetcher));

        $doc1 = $arazzo1->document()->loadFromYaml($docYaml);
        $async1 = $arazzo1->asyncRunner()->withStore($store1)->withQueueDriver($queue1);
        $async1->start($doc1, 'restartable', ['corr' => 'corr-fs-42'], executionId: 'fs-exec-1', definitionId: 'fs-def-1');

        while ($slot = array_shift($queue1->dispatched)) {
            /** @var ExecuteStepJob $job */
            $job = $slot['job'];
            $async1->handleStep($job);
        }

        expect($store1->statusOf('fs-exec-1'))->toBe(ExecutionStatus::Running)
            ->and($store1->hasPendingCorrelations('fs-exec-1'))->toBeTrue()
            ->and($client1->requests)->toHaveCount(1);

        // --- Instance 2: Brand-new Arazzo::make(), fresh store/queue/client reading strictly from disk ---
        $store2 = new CoreDiskExecutionStore($dir);
        $queue2 = new SyncQueueDriver();
        $client2 = new FullStackRecordingClient([
            new Response(200, ['Content-Type' => 'application/protobuf'], fullStackProtoResult(17)),
        ]);

        $arazzo2 = Arazzo::make()
            ->withTransport(
                TransportContext::fromPsrClient($client2, new HttpFactory())
                    ->withCorrelations(new ExecutionStoreCorrelationBridge($store2)),
            )
            ->withProtocolPolicy(RpcOutboundSafetyPolicy::default()->withAllowUnsafeClient(true))
            ->withSources(Sources::make()->withPolicy(FetchPolicy::default()->withAllowAbsoluteLocalPaths(true))->withFetcher('https', $protoFetcher));

        $doc2 = $arazzo2->document()->loadFromYaml($docYaml);
        $defs2 = new InMemoryDefinitionStore();
        $defs2->save($doc2, 'fs-def-1');

        $async2 = $arazzo2->asyncRunner()
            ->withStore($store2)
            ->withDefinitions($defs2)
            ->withQueueDriver($queue2);

        $async2->resumeCorrelation('corr-fs-42', [
            'statusCode' => 200,
            'headers' => ['Content-Type' => 'application/json'],
            'body' => ['delta' => 7],
        ]);

        while ($slot = array_shift($queue2->dispatched)) {
            /** @var ExecuteStepJob $job */
            $job = $slot['job'];
            $async2->handleStep($job);
        }

        $decodedRpc = (new RpcMessageCodec())->decodeBinary(
            [
                ['name' => 'a', 'type' => 'int32', 'number' => 1, 'repeated' => false],
                ['name' => 'b', 'type' => 'int32', 'number' => 2, 'repeated' => false],
            ],
            $client2->bodies[0],
        );

        expect($store2->statusOf('fs-exec-1'))->toBe(ExecutionStatus::Succeeded)
            ->and($client2->requests)->toHaveCount(1)
            ->and($decodedRpc)->toBe(['a' => 10, 'b' => 7]);
    } finally {
        fullStackCleanup($dir);
    }
});
