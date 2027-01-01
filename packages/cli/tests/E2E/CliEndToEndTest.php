<?php

declare(strict_types=1);

use Alama\Arazzo\Arazzo;
use Alama\Arazzo\Cli\Console\Application;
use Alama\Arazzo\Contracts\Composition\TransportContext;
use Alama\Arazzo\Contracts\Interfaces\SourceFetcherInterface;
use Alama\Arazzo\Contracts\Spec\Enum\SourceType;
use Alama\Arazzo\Contracts\Spec\SourceDocument;
use Alama\Arazzo\Protocol\Http\Policy\HttpPolicy;
use Alama\Arazzo\Protocol\Http\Policy\OutboundSafetyPolicy;
use Alama\Arazzo\Protocol\Http\Policy\TransferPolicy;
use Alama\Arazzo\Protocol\Rpc\Policy\RpcOutboundSafetyPolicy;
use Alama\Arazzo\Protocol\Rpc\Protocol\RpcMessageCodec;
use Alama\Arazzo\Protocol\Soap\Policy\SoapPolicy;
use Alama\Arazzo\Sources\Policy\FetchPolicy;
use Alama\Arazzo\Sources\Sources;
use GuzzleHttp\Psr7\HttpFactory;
use GuzzleHttp\Psr7\Response;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\ApplicationTester;

final class CliE2eHttpClient implements ClientInterface
{
    /** @var list<RequestInterface> */
    public array $requests = [];

    /**
     * @param  list<ResponseInterface>  $responses
     */
    public function __construct(private array $responses = []) {}

    public function sendRequest(RequestInterface $request): ResponseInterface
    {
        $this->requests[] = $request;

        return array_shift($this->responses) ?? new Response(200, ['Content-Type' => 'application/json'], '{}');
    }
}

/**
 * @return array{exitCode: int, stdout: string, stderr: string}
 */
function runArazzoCliSubprocess(array $args, ?string $cwd = null): array
{
    $bin = realpath(__DIR__.'/../../bin/arazzo');
    expect($bin)->not->toBeFalse();

    $cmd = array_merge([PHP_BINARY, $bin], $args);
    $descriptors = [
        0 => ['pipe', 'r'],
        1 => ['pipe', 'w'],
        2 => ['pipe', 'w'],
    ];

    $process = proc_open($cmd, $descriptors, $pipes, $cwd ?? getcwd());
    expect(is_resource($process))->toBeTrue();

    fclose($pipes[0]);
    $stdout = (string) stream_get_contents($pipes[1]);
    $stderr = (string) stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);

    $exitCode = proc_close($process);

    return ['exitCode' => $exitCode, 'stdout' => $stdout, 'stderr' => $stderr];
}

function cliE2eCreateFixtures(): string
{
    $dir = sys_get_temp_dir().'/arazzo_cli_e2e_'.uniqid();
    mkdir($dir, 0777, true);

    file_put_contents($dir.'/rest.openapi.yaml', <<<'YAML'
        openapi: "3.0.3"
        info: { title: Seed API, version: "1.0" }
        servers: [{ url: https://seed.example }]
        paths:
          /seed:
            get:
              operationId: getSeed
              responses:
                "200": { description: OK }
        YAML);

    file_put_contents($dir.'/events.asyncapi.yaml', <<<'YAML'
        asyncapi: "3.0.0"
        info: { title: Audit Broker, version: "1.0" }
        servers:
          prod: { host: broker.example, protocol: https }
        channels:
          audit: { address: audit/events }
        operations:
          sendAudit:
            action: send
            channel: { $ref: "#/channels/audit" }
        YAML);

    copy(__DIR__.'/../../../protocol-soap/tests/fixtures/calculator.wsdl', $dir.'/calculator.wsdl');
    copy(__DIR__.'/../../../protocol-rpc/tests/Fixtures/calculator.proto', $dir.'/calculator.proto');

    file_put_contents($dir.'/valid-multi.arazzo.yaml', <<<'YAML'
        arazzo: "1.2.0"
        info:
          title: Multi-Protocol CLI Workflow
          version: "1.0.0"
        sourceDescriptions:
          - { name: rest, url: ./rest.openapi.yaml, type: openapi }
          - { name: soap, url: ./calculator.wsdl, type: wsdl }
          - { name: events, url: ./events.asyncapi.yaml, type: asyncapi }
        workflows:
          - workflowId: mainFlow
            summary: REST -> SOAP -> AsyncAPI
            steps:
              - stepId: fetchSeed
                timeout: 5000
                operationId: "$sourceDescriptions.rest.getSeed"
                successCriteria: [{ condition: "$statusCode == 200" }]
                outputs: { a: "$response.body#/a", b: "$response.body#/b" }
              - stepId: computeSoap
                timeout: 5000
                operationName: "$sourceDescriptions.soap.Add"
                parameters:
                  - { name: a, in: body, value: "$steps.fetchSeed.outputs.a" }
                  - { name: b, in: body, value: "$steps.fetchSeed.outputs.b" }
                successCriteria: [{ condition: "$statusCode == 200" }]
                outputs:
                  sum:
                    context: "$response.body"
                    selector: "//*[local-name()='result']/text()"
                    type: xpath
              - stepId: notifyAudit
                timeout: 5000
                action: send
                channelPath: "$sourceDescriptions.events#/channels/audit"
                dependsOn: [computeSoap]
                successCriteria: [{ condition: "$statusCode == 202" }]
            outputs:
              finalSum: "$steps.computeSoap.outputs.sum"
        YAML);

    file_put_contents($dir.'/invalid-goto.arazzo.yaml', <<<'YAML'
        arazzo: "1.0.0"
        info: { title: Broken Goto, version: "1.0" }
        sourceDescriptions:
          - { name: rest, url: ./rest.openapi.yaml, type: openapi }
        workflows:
          - workflowId: broken
            steps:
              - stepId: s1
                operationId: "$sourceDescriptions.rest.getSeed"
                onSuccess:
                  - { name: badJump, type: goto, stepId: ghostStep }
        YAML);

    file_put_contents($dir.'/bad-preflight.arazzo.yaml', <<<'YAML'
        arazzo: "1.2.0"
        info: { title: Bad Preflight, version: "1.0" }
        sourceDescriptions:
          - { name: soap, url: ./calculator.wsdl, type: wsdl }
        workflows:
          - workflowId: badSoap
            steps:
              - stepId: missingOp
                operationName: "$sourceDescriptions.soap.NoSuchOperation"
        YAML);

    return $dir;
}

function cliE2eCleanup(string $dir): void
{
    array_map('unlink', glob($dir.'/*') ?: []);
    @rmdir($dir);
}

it('executes every CLI command via real php bin/arazzo subprocess against local multi-protocol fixtures', function (): void {
    $dir = cliE2eCreateFixtures();

    try {
        // 1. validate --resolve-sources passes on valid multi-protocol document (exit 0).
        $valOk = runArazzoCliSubprocess(['validate', 'valid-multi.arazzo.yaml', '--resolve-sources'], $dir);
        expect($valOk['exitCode'])->toBe(0);

        // 2. validate rejects broken goto document (non-zero), and --policy validation.* overrides cleanly.
        $valFail = runArazzoCliSubprocess(['validate', $dir.'/invalid-goto.arazzo.yaml']);
        expect($valFail['exitCode'])->not->toBe(0);

        $valWarn = runArazzoCliSubprocess([
            'validate',
            $dir.'/invalid-goto.arazzo.yaml',
            '--policy=validation.severity.action.goto_target_resolves=warn',
            '--policy=validation.strict=false',
        ]);
        expect($valWarn['exitCode'])->toBe(0);

        // 3. list-workflows lists workflows and steps (exit 0) and works with --working-dir.
        $list = runArazzoCliSubprocess(['--working-dir='.$dir, 'list-workflows', 'valid-multi.arazzo.yaml']);
        expect($list['exitCode'])->toBe(0)
            ->and($list['stdout'])->toContain('mainFlow')
            ->and($list['stdout'])->toContain('fetchSeed')
            ->and($list['stdout'])->toContain('computeSoap')
            ->and($list['stdout'])->toContain('notifyAudit');

        // 4. explain prints topological execution order (exit 0) and rejects unknown workflow (non-zero).
        $explain = runArazzoCliSubprocess(['explain', $dir.'/valid-multi.arazzo.yaml', '--workflow=mainFlow']);
        expect($explain['exitCode'])->toBe(0)
            ->and($explain['stdout'])->toContain('mainFlow')
            ->and($explain['stdout'])->toContain('fetchSeed')
            ->and($explain['stdout'])->toContain('computeSoap')
            ->and($explain['stdout'])->toContain('notifyAudit');

        $explainBad = runArazzoCliSubprocess(['explain', $dir.'/valid-multi.arazzo.yaml', '--workflow=nope']);
        expect($explainBad['exitCode'])->not->toBe(0);

        // 5. render outputs Markdown to stdout and Mermaid to an output file (exit 0); unknown format fails.
        $renderMd = runArazzoCliSubprocess(['render', $dir.'/valid-multi.arazzo.yaml', '--format=markdown']);
        expect($renderMd['exitCode'])->toBe(0)
            ->and($renderMd['stdout'])->toContain('Multi-Protocol CLI Workflow');

        $mermaidOut = $dir.'/diagram.mmd';
        $renderMmd = runArazzoCliSubprocess([
            'render',
            $dir.'/valid-multi.arazzo.yaml',
            '--format=mermaid',
            '--workflow=mainFlow',
            '--output='.$mermaidOut,
        ]);
        expect($renderMmd['exitCode'])->toBe(0)
            ->and(is_file($mermaidOut))->toBeTrue()
            ->and((string) file_get_contents($mermaidOut))->toContain('flowchart');

        $renderBad = runArazzoCliSubprocess(['render', $dir.'/valid-multi.arazzo.yaml', '--format=pdf']);
        expect($renderBad['exitCode'])->not->toBe(0);

        // 6. run fails preflight cleanly on unknown SOAP operation without attempting network calls.
        $runBad = runArazzoCliSubprocess(['run', 'bad-preflight.arazzo.yaml'], $dir);
        expect($runBad['exitCode'])->not->toBe(0);
    } finally {
        cliE2eCleanup($dir);
    }
});

it('runs a 4-protocol workflow end-to-end through ApplicationTester including @file.json inputs and --step dependency execution', function (): void {
    $dir = cliE2eCreateFixtures();

    try {
        $rpcBytes = (new RpcMessageCodec())->encodeBinary(
            [['name' => 'result', 'type' => 'int32', 'number' => 1, 'repeated' => false]],
            ['result' => 25],
        );

        $hybridFile = $dir.'/hybrid-run.arazzo.yaml';
        file_put_contents($hybridFile, <<<YAML
            arazzo: "1.2.0"
            info: { title: CLI 4-Protocol Run, version: "1.0" }
            sourceDescriptions:
              - { name: rest, url: https://seed.example/openapi.json, type: openapi }
              - { name: soap, url: {$dir}/calculator.wsdl, type: wsdl }
              - { name: rpc, url: https://rpc.example/twirp/demo.calculator.CalculatorService/Add, type: protobuf }
            workflows:
              - workflowId: fullRun
                steps:
                  - stepId: restSeed
                    timeout: 5000
                    operationId: "\$sourceDescriptions.rest.getSeed"
                    successCriteria: [{ condition: "\$statusCode == 200" }]
                    outputs: { a: "\$response.body#/a", b: "\$response.body#/b" }
                  - stepId: soapSum
                    timeout: 5000
                    operationName: "\$sourceDescriptions.soap.Add"
                    parameters:
                      - { name: a, value: "\$steps.restSeed.outputs.a" }
                      - { name: b, value: "\$steps.restSeed.outputs.b" }
                    successCriteria: [{ condition: "\$statusCode == 200" }]
                    outputs:
                      sum:
                        context: "\$response.body"
                        selector: "//*[local-name()='result']/text()"
                        type: xpath
                  - stepId: rpcFinal
                    timeout: 5000
                    rpcMethod: "\$sourceDescriptions.rpc.CalculatorService/Add"
                    rpcProtocol: twirp
                    parameters:
                      - { name: a, value: "\$steps.soapSum.outputs.sum" }
                      - { name: b, value: "\$inputs.bonus" }
                    successCriteria: [{ condition: "\$statusCode == 200" }]
                    outputs:
                      total: "\$response.body#/result"
                  - stepId: asyncNotify
                    timeout: 5000
                    action: send
                    channelPath: https://broker.example/done
                    dependsOn: [rpcFinal]
                    successCriteria: [{ condition: "\$statusCode == 202" }]
                outputs:
                  grandTotal: "\$steps.rpcFinal.outputs.total"
            YAML);

        $inputsFile = $dir.'/inputs.json';
        file_put_contents($inputsFile, json_encode(['bonus' => 15], JSON_THROW_ON_ERROR));

        $openApiSeed = new SourceDocument(
            name: 'rest',
            type: SourceType::Openapi,
            canonicalUri: 'https://seed.example/openapi.json',
            content: [
                'openapi' => '3.0.3',
                'info' => ['title' => 'Seed', 'version' => '1.0'],
                'servers' => [['url' => 'https://198.51.100.2']],
                'paths' => ['/seed' => ['get' => ['operationId' => 'getSeed', 'responses' => ['200' => ['description' => 'OK']]]]],
            ],
        );

        $soapXml = '<?xml version="1.0" encoding="UTF-8"?><soap:Envelope xmlns:soap="http://schemas.xmlsoap.org/soap/envelope/"><soap:Body><AddResponse xmlns="urn:calculator"><result>10</result></AddResponse></soap:Body></soap:Envelope>';
        $protoText = (string) file_get_contents($dir.'/calculator.proto');
        $protoFetcher = new class($protoText) implements SourceFetcherInterface
        {
            public function __construct(private readonly string $protoText) {}

            public function fetch(string $urlOrPath, string $basePath = ''): string
            {
                return $this->protoText;
            }
        };

        // Run 1: full 4-protocol workflow via @file.json input.
        $client1 = new CliE2eHttpClient([
            new Response(200, ['Content-Type' => 'application/json'], '{"a":3,"b":7}'),
            new Response(200, ['Content-Type' => 'text/xml; charset=utf-8'], $soapXml),
            new Response(200, ['Content-Type' => 'application/protobuf'], $rpcBytes),
            new Response(202, ['Content-Type' => 'application/json'], '{"ok":true}'),
        ]);
        $factory = new HttpFactory();
        $unsafeHttpPolicy = HttpPolicy::default()->withSafety(
            OutboundSafetyPolicy::default()->withTransfer(TransferPolicy::default()->withAllowUnsafeClient(true)),
        );
        $arazzo1 = Arazzo::make()
            ->withTransport(TransportContext::fromPsrClient($client1, $factory))
            ->withProtocolPolicy($unsafeHttpPolicy)
            ->withProtocolPolicy(SoapPolicy::default()->withBlockPrivateNetworks(false)->withAllowUnsafeClient(true))
            ->withProtocolPolicy(RpcOutboundSafetyPolicy::default()->withAllowUnsafeClient(true))
            ->withSources(Sources::make()->withPolicy(FetchPolicy::default()->withAllowAbsoluteLocalPaths(true))->withHttpClient($client1, $factory)->withFetcher('https', $protoFetcher)->withDocument($openApiSeed));

        $app1 = new Application($arazzo1);
        $app1->setAutoExit(false);
        $tester1 = new ApplicationTester($app1);
        $code1 = $tester1->run([
            'command' => 'run',
            'file' => $hybridFile,
            '--workflow' => 'fullRun',
            '--input' => '@'.$inputsFile,
        ]);

        expect($code1)->toBe(Command::SUCCESS)
            ->and($tester1->getDisplay())->toContain('25')
            ->and($client1->requests)->toHaveCount(4);

        // Run 2 (isolated sibling Application): --step=rpcFinal runs transitive deps (restSeed -> soapSum -> rpcFinal) and skips asyncNotify!
        $client2 = new CliE2eHttpClient([
            new Response(200, ['Content-Type' => 'application/json'], '{"a":3,"b":7}'),
            new Response(200, ['Content-Type' => 'text/xml; charset=utf-8'], $soapXml),
            new Response(200, ['Content-Type' => 'application/protobuf'], $rpcBytes),
        ]);
        $arazzo2 = Arazzo::make()
            ->withTransport(TransportContext::fromPsrClient($client2, $factory))
            ->withProtocolPolicy($unsafeHttpPolicy)
            ->withProtocolPolicy(SoapPolicy::default()->withBlockPrivateNetworks(false)->withAllowUnsafeClient(true))
            ->withProtocolPolicy(RpcOutboundSafetyPolicy::default()->withAllowUnsafeClient(true))
            ->withSources(Sources::make()->withPolicy(FetchPolicy::default()->withAllowAbsoluteLocalPaths(true))->withHttpClient($client2, $factory)->withFetcher('https', $protoFetcher)->withDocument($openApiSeed));

        $app2 = new Application($arazzo2);
        $app2->setAutoExit(false);
        $tester2 = new ApplicationTester($app2);
        $code2 = $tester2->run([
            'command' => 'run',
            'file' => $hybridFile,
            '--workflow' => 'fullRun',
            '--step' => 'rpcFinal',
            '--input' => '{"bonus":15}',
        ]);

        expect($code2)->toBe(Command::SUCCESS)
            ->and($client2->requests)->toHaveCount(3);
    } finally {
        cliE2eCleanup($dir);
    }
});

it('handles nested relative workflows, @input files, --working-dir, and --resolve-sources failures end-to-end', function (): void {
    $root = sys_get_temp_dir().'/arazzo_cli_e2e_rel_'.uniqid();
    mkdir($root.'/workflows', 0777, true);
    mkdir($root.'/inputs', 0777, true);

    $previousCwd = getcwd() ?: '.';

    try {
        file_put_contents($root.'/workflows/openapi.yaml', <<<'YAML'
            openapi: "3.0.3"
            info: { title: Nested API, version: "1.0" }
            servers: [{ url: https://nested.example }]
            paths:
              /greet:
                get:
                  operationId: greet
                  parameters:
                    - name: username
                      in: query
                      required: true
                      schema: { type: string }
                  responses:
                    "200": { description: OK }
            YAML);

        file_put_contents($root.'/workflows/checkout.yaml', <<<'YAML'
            arazzo: "1.0.0"
            info: { title: Nested Checkout, version: "1.0" }
            sourceDescriptions:
              - { name: api, url: ./openapi.yaml, type: openapi }
            workflows:
              - workflowId: checkout
                inputs:
                  type: object
                  required: [username]
                  properties:
                    username: { type: string }
                steps:
                  - stepId: greet
                    timeout: 5000
                    operationPath: "{$sourceDescriptions.api.url}#/paths/~1greet/get"
                    parameters:
                      - { name: username, in: query, value: "$inputs.username" }
                    successCriteria: [{ condition: "$statusCode == 200" }]
            YAML);

        file_put_contents($root.'/workflows/missing-source.yaml', <<<'YAML'
            arazzo: "1.0.0"
            info: { title: Missing Source, version: "1.0" }
            sourceDescriptions:
              - { name: api, url: ./does-not-exist.yaml, type: openapi }
            workflows:
              - workflowId: wf
                steps:
                  - stepId: s1
                    timeout: 5000
                    operationId: api.op
            YAML);

        file_put_contents($root.'/inputs/data.json', '{"username": "alice"}');
        file_put_contents($root.'/inputs/invalid-schema.json', '{"username": 123}');

        // 1. Subprocess: missing @file fails cleanly with exit 1 and zero PHP warnings on stderr.
        $missingInput = runArazzoCliSubprocess(['run', 'workflows/checkout.yaml', '--input=@inputs/missing.json'], $root);
        expect($missingInput['exitCode'])->toBe(Command::FAILURE)
            ->and($missingInput['stdout'])->toContain('Input file not found or not readable: inputs/missing.json')
            ->and($missingInput['stderr'])->toBeEmpty();

        // 2. Subprocess: relative @file is read from caller CWD (reaching schema validation) with zero stderr warnings.
        $schemaFail = runArazzoCliSubprocess(['run', 'workflows/checkout.yaml', '--input=@inputs/invalid-schema.json'], $root);
        expect($schemaFail['exitCode'])->toBe(Command::FAILURE)
            ->and($schemaFail['stdout'])->toContain('string is required')
            ->and($schemaFail['stderr'])->toBeEmpty();

        // 3. Subprocess: validate --resolve-sources exits 1 on unreadable source without reporting valid.
        $badResolve = runArazzoCliSubprocess(['validate', 'workflows/missing-source.yaml', '--resolve-sources'], $root);
        expect($badResolve['exitCode'])->toBe(Command::FAILURE)
            ->and($badResolve['stdout'])->toContain('source.unreadable')
            ->and($badResolve['stdout'])->not->toContain('✔ valid')
            ->and($badResolve['stderr'])->toBeEmpty();

        // 4. Full Application via --working-dir: resolves relative @inputs/data.json + relative ./openapi.yaml and preserves working dir.
        $client = new CliE2eHttpClient([
            new Response(200, ['Content-Type' => 'application/json'], '{}'),
        ]);
        $factory = new HttpFactory();
        $app = new Application(
            Arazzo::make()
                ->withTransport(TransportContext::fromPsrClient($client, $factory))
                ->withProtocolPolicy(HttpPolicy::default()->withSafety(
                    OutboundSafetyPolicy::default()->withTransfer(TransferPolicy::default()->withAllowUnsafeClient(true)),
                )),
        );
        $app->setAutoExit(false);

        $tester = new ApplicationTester($app);
        $exitCode = $tester->run([
            'command' => 'run',
            '--working-dir' => $root,
            'file' => 'workflows/checkout.yaml',
            '--input' => '@inputs/data.json',
        ]);

        $display = preg_replace('/\x1b\[[0-9;]*[mGKH]/', '', $tester->getDisplay());

        expect($exitCode)->toBe(Command::SUCCESS)
            ->and($display)->toContain('checkout: succeeded')
            ->and($display)->toContain('✔ greet')
            ->and($client->requests)->toHaveCount(1)
            ->and((string) $client->requests[0]->getUri())->toBe('https://nested.example/greet?username=alice')
            ->and(realpath(getcwd()) ?: getcwd())->toBe(realpath($root));
    } finally {
        chdir($previousCwd);
        foreach ([$root.'/workflows', $root.'/inputs'] as $sub) {
            if (is_dir($sub)) {
                array_map('unlink', glob($sub.'/*') ?: []);
                @rmdir($sub);
            }
        }
        if (is_dir($root)) {
            @rmdir($root);
        }
    }
});
