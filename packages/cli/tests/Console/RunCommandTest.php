<?php

declare(strict_types=1);

use Alama\Arazzo\Arazzo;
use Alama\Arazzo\ArazzoFactory;
use Alama\Arazzo\Cli\Config\CliConfigLoader;
use Alama\Arazzo\Cli\Console\Command\RunCommand;
use Alama\Arazzo\Contracts\Composition\TransportContext;
use Alama\Arazzo\Contracts\Interfaces\SourceFetcherInterface;
use Alama\Arazzo\Contracts\Spec\Enum\ExecutionStatus;
use Alama\Arazzo\Contracts\Spec\Enum\SourceType;
use Alama\Arazzo\Contracts\Spec\SourceDocument;
use Alama\Arazzo\Document\Document;
use Alama\Arazzo\Protocol\Http\Enum\RateLimitScope;
use Alama\Arazzo\Protocol\Http\HttpProtocol;
use Alama\Arazzo\Protocol\Http\Policy\HttpPolicy;
use Alama\Arazzo\Protocol\Http\Policy\OutboundSafetyPolicy;
use Alama\Arazzo\Protocol\Http\Policy\TransferPolicy;
use Alama\Arazzo\Protocol\Rpc\Policy\RpcOutboundSafetyPolicy;
use Alama\Arazzo\Protocol\Soap\Policy\SoapPolicy;
use Alama\Arazzo\Runner\Runner;
use Alama\Arazzo\Runner\RunnerInterface;
use Alama\Arazzo\Sources\Sources;
use Alama\Arazzo\Sources\SourcesInterface;
use GuzzleHttp\Client;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\HttpFactory;
use GuzzleHttp\Psr7\Response;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Tester\CommandTester;

const PETSTORE_MINI = [
    'openapi' => '3.0.3',
    'info' => ['title' => 'Mini', 'version' => '1'],
    'servers' => [['url' => 'https://198.51.100.1']],
    'paths' => [
        '/ping' => [
            'get' => [
                'operationId' => 'ping',
                'responses' => ['200' => ['description' => 'ok']],
            ],
        ],
    ],
];

function arazzoDoc(string $tmp): void
{
    file_put_contents($tmp, <<<'YAML'
        arazzo: "1.0.0"
        info:
          title: Run CLI
          version: "1"
        sourceDescriptions:
          - name: api
            url: https://mini.example/openapi.json
            type: openapi
        workflows:
          - workflowId: pingFlow
            steps:
              - stepId: ping
                timeout: 5000
                operationPath: "{$sourceDescriptions.api.url}#/paths/~1ping/get"
                successCriteria:
                  - condition: "${response.statusCode} == 200"
        YAML);
}

function createTestSources(ClientInterface $client, RequestFactoryInterface $factory, array $openApi = PETSTORE_MINI): SourcesInterface
{
    return Sources::make()
        ->withHttpClient($client, $factory)
        ->withDocument(new SourceDocument('api', SourceType::Openapi, 'https://mini.example/openapi.json', $openApi));
}

function cliUnsafeHttpPolicy(): HttpPolicy
{
    return HttpPolicy::default()->withSafety(
        OutboundSafetyPolicy::default()->withTransfer(TransferPolicy::default()->withAllowUnsafeClient(true)),
    );
}

function createTestArazzo(ClientInterface $client, RequestFactoryInterface $factory, SourcesInterface $sources): ArazzoFactory
{
    return Arazzo::make()
        ->withTransport(TransportContext::fromPsrClient($client, $factory))
        ->withProtocolPolicy(cliUnsafeHttpPolicy())
        ->withSources($sources);
}

function createTestRunner(ClientInterface $client, RequestFactoryInterface $factory, SourcesInterface $sources): RunnerInterface
{
    return createTestArazzo($client, $factory, $sources)->runner();
}

it('runs a workflow end-to-end through the CLI', function (): void {
    // PSR-18 client that answers every request with 200 {}
    $client = new class() implements ClientInterface
    {
        public function sendRequest(RequestInterface $request): ResponseInterface
        {
            return new Response(200, ['Content-Type' => 'application/json'], '{}');
        }
    };
    $factory = new HttpFactory();

    $sources = createTestSources($client, $factory);

    $command = new RunCommand(createTestRunner($client, $factory, $sources));
    $tester = new CommandTester($command);

    $doc = sys_get_temp_dir().'/arazzo-cli-run-'.uniqid().'.yaml';
    arazzoDoc($doc);

    $tester->execute(['file' => $doc]);

    unlink($doc);

    expect($tester->getStatusCode())->toBe(0)
        ->and($tester->getDisplay())->toContain('pingFlow: succeeded')
        ->and($tester->getDisplay())->toContain('✔ ping');
});

it('fails with a clear message for an unknown workflow id', function (): void {
    $client = new class() implements ClientInterface
    {
        public function sendRequest(RequestInterface $request): ResponseInterface
        {
            return new Response(200, ['Content-Type' => 'application/json'], '{}');
        }
    };
    $factory = new HttpFactory();

    $sources = createTestSources($client, $factory);

    $command = new RunCommand(createTestRunner($client, $factory, $sources));
    $tester = new CommandTester($command);

    $doc = sys_get_temp_dir().'/arazzo-cli-unknown-'.uniqid().'.yaml';
    arazzoDoc($doc);

    $tester->execute(['file' => $doc, '--workflow' => 'nope']);

    unlink($doc);

    expect($tester->getStatusCode())->toBe(1)
        ->and($tester->getDisplay())->toContain('unknown workflow');
});

it('exposes the facade result shape the CLI output rendering depends on', function (): void {
    $client = new class() implements ClientInterface
    {
        public function sendRequest(RequestInterface $request): ResponseInterface
        {
            return new Response(200, ['Content-Type' => 'application/json'], '{}');
        }
    };
    $factory = new HttpFactory();

    $sources = createTestSources($client, $factory);

    $doc = sys_get_temp_dir().'/arazzo-cli-shape-'.uniqid().'.yaml';
    arazzoDoc($doc);

    $document = Document::make()->load($doc);
    $http = HttpProtocol::make($client, $factory, $sources)->withPolicy(cliUnsafeHttpPolicy());
    $runner = Runner::make()
        ->withExecutor($http->executor());

    unlink($doc);

    $result = $runner->run($document, 'pingFlow');

    expect($result->status)->toBe(ExecutionStatus::Succeeded)
        ->and($result->isSucceeded())->toBeTrue()
        ->and($result->stepResults)->toHaveKey('ping')
        ->and($result->stepResults['ping']->toArray())->toMatchArray(['stepId' => 'ping', 'success' => true, 'error' => null]);
});

function inputsDoc(string $workflowId, string $schemaYaml = '', array $steps = []): string
{
    if ($steps === []) {
        $steps = [
            'fetch' => [
                'operationPath' => '{$sourceDescriptions.api.url}#/paths/~1ping/get',
            ],
        ];
    }

    $stepsYaml = '';
    foreach ($steps as $stepId => $step) {
        $stepsYaml .= "      - stepId: {$stepId}\n";
        $stepsYaml .= "        timeout: 5000\n";
        foreach ($step as $key => $value) {
            $quoted = str_starts_with($value, '{') || str_contains($value, '#') || str_contains($value, ':') ? "'".$value."'" : $value;
            $stepsYaml .= "        {$key}: {$quoted}\n";
        }
    }

    $schemaBlock = $schemaYaml === '' ? '' : "    inputs:\n".$schemaYaml;

    $tmp = sys_get_temp_dir().'/arazzo-cli-inputs-'.uniqid().'.yaml';
    file_put_contents($tmp, <<<YAML
arazzo: "1.0.0"
info:
  title: Inputs CLI
  version: "1"
sourceDescriptions:
  - name: api
    url: https://mini.example/openapi.json
    type: openapi
workflows:
  - workflowId: {$workflowId}
{$schemaBlock}
    steps:
{$stepsYaml}
YAML);

    return $tmp;
}

function cliCommand(ClientInterface $client, RequestFactoryInterface $factory, SourcesInterface $sources): RunCommand
{
    $runner = createTestRunner($client, $factory, $sources);

    return new RunCommand($runner);
}

function okClient(): ClientInterface
{
    return new Client([
        'handler' => HandlerStack::create(
            static fn (): PromiseInterface => Create::promiseFor(new Response(200, ['Content-Type' => 'application/json'], '{}')),
        ),
    ]);
}

it('validates inputs before execution (S1)', function (): void {
    $client = okClient();
    $factory = new HttpFactory();
    $sources = createTestSources($client, $factory);

    $doc = inputsDoc('create', "      type: object\n      required: [username]\n      properties:\n        username:\n          type: string");

    $command = cliCommand($client, $factory, $sources);
    $tester = new CommandTester($command);

    $tester->execute(['file' => $doc, '--input' => '{"username": "alice"}']);

    unlink($doc);

    expect($tester->getStatusCode())->toBe(0)
        ->and($tester->getDisplay())->toContain('create: succeeded');
});

it('fails on missing required input (S2)', function (): void {
    $client = okClient();
    $factory = new HttpFactory();
    $sources = createTestSources($client, $factory);

    $doc = inputsDoc('create', "      type: object\n      required: [username]\n      properties:\n        username:\n          type: string");

    $command = cliCommand($client, $factory, $sources);
    $tester = new CommandTester($command);

    $tester->execute(['file' => $doc, '--input' => '{"retries": 5}']);

    unlink($doc);

    expect($tester->getStatusCode())->toBe(1)
        ->and($tester->getDisplay())->toContain('username');
});

it('fails on type mismatch (S3)', function (): void {
    $client = okClient();
    $factory = new HttpFactory();
    $sources = createTestSources($client, $factory);

    $doc = inputsDoc('create', "      type: object\n      properties:\n        timeout:\n          type: integer");

    $command = cliCommand($client, $factory, $sources);
    $tester = new CommandTester($command);

    $tester->execute(['file' => $doc, '--input' => '{"timeout": "thirty"}']);

    unlink($doc);

    expect($tester->getStatusCode())->toBe(1)
        ->and($tester->getDisplay())->toContain('integer');
});

it('fails on enum violation (S4)', function (): void {
    $client = okClient();
    $factory = new HttpFactory();
    $sources = createTestSources($client, $factory);

    $doc = inputsDoc('create', "      type: object\n      properties:\n        region:\n          type: string\n          enum: [eu, us]");

    $command = cliCommand($client, $factory, $sources);
    $tester = new CommandTester($command);

    $tester->execute(['file' => $doc, '--input' => '{"region": "mars"}']);

    unlink($doc);

    expect($tester->getStatusCode())->toBe(1)
        ->and($tester->getDisplay())->toContain('enumeration');
});

it('applies schema defaults from validated map (S5)', function (): void {
    $client = okClient();
    $factory = new HttpFactory();
    $sources = createTestSources($client, $factory);

    $doc = inputsDoc('create', "      type: object\n      required: [username]\n      properties:\n        username:\n          type: string\n        retries:\n          type: integer\n          default: 3");

    $command = cliCommand($client, $factory, $sources);
    $tester = new CommandTester($command);

    // retries omitted; default 3 should be injected by validation
    $tester->execute(['file' => $doc, '--input' => '{"username": "alice"}']);

    unlink($doc);

    expect($tester->getStatusCode())->toBe(0)
        ->and($tester->getDisplay())->toContain('create: succeeded');
});

it('accepts arbitrary inputs when no schema declared (S6)', function (): void {
    $client = okClient();
    $factory = new HttpFactory();
    $sources = createTestSources($client, $factory);

    $doc = inputsDoc('create', '', [
        'create' => [
            'operationPath' => '{$sourceDescriptions.api.url}#/paths/~1ping/get',
        ],
    ]);

    $command = cliCommand($client, $factory, $sources);
    $tester = new CommandTester($command);

    $tester->execute(['file' => $doc, '--input' => '{"anything": "goes"}']);

    unlink($doc);

    expect($tester->getStatusCode())->toBe(0)
        ->and($tester->getDisplay())->toContain('create: succeeded');
});

/**
 * The HTTP boundary fake: records every real request the graph builds.
 */
final class CliRecordingHttpClient implements ClientInterface
{
    /** @var list<RequestInterface> */
    public array $requests = [];

    /** @param list<ResponseInterface> $responses */
    public function __construct(private array $responses = []) {}

    public function sendRequest(RequestInterface $request): ResponseInterface
    {
        $this->requests[] = $request;

        return array_shift($this->responses) ?? new Response(200, ['Content-Type' => 'application/json'], '{}');
    }
}

const REAL_HTTP_OPENAPI = [
    'openapi' => '3.0.3',
    'info' => ['title' => 'Pet API', 'version' => '1'],
    'servers' => [['url' => 'https://198.51.100.1']],
    'paths' => [
        '/pets' => [
            'get' => [
                'operationId' => 'listPets',
                'responses' => [
                    '200' => [
                        'description' => 'ok',
                        'content' => [
                            'application/json' => [
                                'schema' => [
                                    'type' => 'object',
                                    'required' => ['pets'],
                                    'properties' => [
                                        'pets' => [
                                            'type' => 'array',
                                            'items' => [
                                                'type' => 'object',
                                                'properties' => ['id' => ['type' => 'integer'], 'name' => ['type' => 'string']],
                                            ],
                                        ],
                                    ],
                                ],
                            ],
                        ],
                    ],
                ],
            ],
        ],
        '/pets/{petId}' => [
            'get' => [
                'operationId' => 'getPet',
                'parameters' => [
                    ['name' => 'petId', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'integer']],
                ],
                'responses' => [
                    '200' => [
                        'description' => 'ok',
                        'content' => [
                            'application/json' => [
                                'schema' => [
                                    'type' => 'object',
                                    'required' => ['id'],
                                    'properties' => ['id' => ['type' => 'integer'], 'name' => ['type' => 'string']],
                                ],
                            ],
                        ],
                    ],
                ],
            ],
            'post' => [
                'operationId' => 'updatePet',
                'parameters' => [
                    ['name' => 'petId', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'integer']],
                    ['name' => 'limit', 'in' => 'query', 'schema' => ['type' => 'integer']],
                    ['name' => 'X-Trace', 'in' => 'header', 'schema' => ['type' => 'string']],
                ],
                'requestBody' => [
                    'required' => true,
                    'content' => ['application/json' => ['schema' => ['type' => 'object']]],
                ],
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

function realHttpDoc(string $workflow): string
{
    $doc = sys_get_temp_dir().'/arazzo-cli-http-'.uniqid().'.yaml';
    file_put_contents($doc, $workflow);

    return $doc;
}

function realHttpRegistry(ClientInterface $client, RequestFactoryInterface $factory): SourcesInterface
{
    return createTestSources($client, $factory, REAL_HTTP_OPENAPI);
}

it('sends the real request through the injected HTTP client (method, URL, path, query, header, body)', function (): void {
    $client = new CliRecordingHttpClient([
        new Response(200, ['Content-Type' => 'application/json'], '{"id": 7}'),
    ]);
    $factory = new HttpFactory();

    $doc = realHttpDoc(<<<'YAML'
        arazzo: "1.0.0"
        info:
          title: Real HTTP
          version: "1"
        sourceDescriptions:
          - name: api
            url: https://mini.example/openapi.json
            type: openapi
        workflows:
          - workflowId: updatePet
            steps:
              - stepId: update
                timeout: 5000
                operationPath: "{$sourceDescriptions.api.url}#/paths/~1pets~1{petId}/post"
                parameters:
                  - name: petId
                    in: path
                    value: 42
                  - name: limit
                    in: query
                    value: 10
                  - name: X-Trace
                    in: header
                    value: trace-1
                requestBody:
                  contentType: application/json
                  payload:
                    name: Fido
                    age: 3
                successCriteria:
                  - condition: $statusCode == 200
        YAML);

    $tester = new CommandTester(new RunCommand(createTestRunner($client, $factory, realHttpRegistry($client, $factory))));
    $tester->execute(['file' => $doc]);

    unlink($doc);

    expect($tester->getStatusCode())->toBe(0)
        ->and($tester->getDisplay())->toContain('updatePet: succeeded')
        ->and($client->requests)->toHaveCount(1);

    $request = $client->requests[0];

    expect($request->getMethod())->toBe('POST')
        ->and((string) $request->getUri())->toBe('https://198.51.100.1/pets/42?limit=10')
        ->and($request->getHeaderLine('X-Trace'))->toBe('trace-1')
        ->and($request->getHeaderLine('Content-Type'))->toBe('application/json')
        ->and(json_decode((string) $request->getBody(), true))->toBe(['name' => 'Fido', 'age' => 3]);
});

it('exposes step outputs to downstream steps and workflow outputs', function (): void {
    $client = new CliRecordingHttpClient([
        new Response(200, ['Content-Type' => 'application/json'], '{"pets": [{"id": 7, "name": "Fido"}]}'),
        new Response(200, ['Content-Type' => 'application/json'], '{"id": 7, "name": "Fido"}'),
    ]);
    $factory = new HttpFactory();

    $doc = realHttpDoc(<<<'YAML'
        arazzo: "1.0.0"
        info:
          title: Real HTTP outputs
          version: "1"
        sourceDescriptions:
          - name: api
            url: https://mini.example/openapi.json
            type: openapi
        workflows:
          - workflowId: petFlow
            outputs:
              petId: "{$steps.list.outputs.petId}"
            steps:
              - stepId: list
                timeout: 5000
                operationPath: "{$sourceDescriptions.api.url}#/paths/~1pets/get"
                outputs:
                  petId: "{$response.body#/pets/0/id}"
                successCriteria:
                  - condition: $statusCode == 200
              - stepId: fetch
                timeout: 5000
                operationPath: "{$sourceDescriptions.api.url}#/paths/~1pets~1{petId}/get"
                parameters:
                  - name: petId
                    in: path
                    value: "{$steps.list.outputs.petId}"
                successCriteria:
                  - condition: $statusCode == 200
        YAML);

    $tester = new CommandTester(new RunCommand(createTestRunner($client, $factory, realHttpRegistry($client, $factory))));
    $tester->execute(['file' => $doc]);

    unlink($doc);

    expect($tester->getStatusCode())->toBe(0)
        ->and($tester->getDisplay())->toContain('petFlow: succeeded')
        ->and($tester->getDisplay())->toContain('✔ list')
        ->and($tester->getDisplay())->toContain('✔ fetch')
        ->and($tester->getDisplay())->toContain('petId = 7')
        ->and($client->requests)->toHaveCount(2)
        ->and((string) $client->requests[1]->getUri())->toBe('https://198.51.100.1/pets/7');
});

it('fails the run and renders the violation when a response breaks its schema', function (): void {
    $client = new CliRecordingHttpClient([
        new Response(200, ['Content-Type' => 'application/json'], '{"id": "not-an-integer"}'),
    ]);
    $factory = new HttpFactory();

    $doc = realHttpDoc(<<<'YAML'
        arazzo: "1.0.0"
        info:
          title: Real HTTP schema
          version: "1"
        sourceDescriptions:
          - name: api
            url: https://mini.example/openapi.json
            type: openapi
        workflows:
          - workflowId: petFlow
            steps:
              - stepId: fetch
                timeout: 5000
                operationPath: "{$sourceDescriptions.api.url}#/paths/~1pets~1{petId}/get"
                parameters:
                  - name: petId
                    in: path
                    value: 7
                successCriteria:
                  - condition: $statusCode == 200
        YAML);

    $tester = new CommandTester(new RunCommand(createTestRunner($client, $factory, realHttpRegistry($client, $factory))));
    $tester->execute(['file' => $doc]);

    unlink($doc);

    expect($tester->getStatusCode())->toBe(1)
        ->and($tester->getDisplay())->toContain("Response schema validation failed for step 'fetch'")
        ->and($tester->getDisplay())->toContain('/id')
        ->and($tester->getDisplay())->toContain("expected type 'integer'");
});

it('fails the run when success criteria are not met', function (): void {
    $client = new CliRecordingHttpClient([
        new Response(500, ['Content-Type' => 'application/json'], '{}'),
    ]);
    $factory = new HttpFactory();

    $doc = realHttpDoc(<<<'YAML'
        arazzo: "1.0.0"
        info:
          title: Real HTTP criteria
          version: "1"
        sourceDescriptions:
          - name: api
            url: https://mini.example/openapi.json
            type: openapi
        workflows:
          - workflowId: petFlow
            steps:
              - stepId: fetch
                timeout: 5000
                operationPath: "{$sourceDescriptions.api.url}#/paths/~1pets~1{petId}/get"
                parameters:
                  - name: petId
                    in: path
                    value: 7
                successCriteria:
                  - condition: $statusCode == 200
        YAML);

    $tester = new CommandTester(new RunCommand(createTestRunner($client, $factory, realHttpRegistry($client, $factory))));
    $tester->execute(['file' => $doc]);

    unlink($doc);

    expect($tester->getStatusCode())->toBe(1)
        ->and($tester->getDisplay())->toContain('petFlow: failed')
        ->and($tester->getDisplay())->toContain('✘ fetch');
});

it('catches a loader exception for a nonexistent file and exits 1 without a stack trace', function (): void {
    $command = new RunCommand();
    $tester = new CommandTester($command);

    $doc = sys_get_temp_dir().'/arazzo-cli-nonexistent-'.uniqid().'.yaml';

    $tester->execute(['file' => $doc]);

    if (file_exists($doc)) {
        unlink($doc);
    }

    expect($tester->getStatusCode())->toBe(1)
        ->and($tester->getDisplay())->toContain('PARSE ERROR')
        ->and($tester->getDisplay())->not->toContain('Throwable')
        ->and($tester->getDisplay())->not->toContain('Stack trace');
});

it('catches an unsupported-version parser exception and exits 1', function (): void {
    $command = new RunCommand();
    $tester = new CommandTester($command);

    $doc = sys_get_temp_dir().'/arazzo-cli-unsupported-'.uniqid().'.yaml';
    file_put_contents($doc, <<<'YAML'
        arazzo: "2.0.0"
        info:
          title: Unsupported
          version: "1"
        sourceDescriptions: []
        workflows: []
        YAML);

    $tester->execute(['file' => $doc]);

    unlink($doc);

    expect($tester->getStatusCode())->toBe(1)
        ->and($tester->getDisplay())->toContain('PARSE ERROR')
        ->and($tester->getDisplay())->toContain('Unsupported arazzo version');
});

it('fails cleanly when --input is not a valid JSON object', function (): void {
    $client = okClient();
    $factory = new HttpFactory();
    $sources = createTestSources($client, $factory);

    $doc = sys_get_temp_dir().'/arazzo-cli-bad-input-'.uniqid().'.yaml';
    arazzoDoc($doc);

    $tester = new CommandTester(cliCommand($client, $factory, $sources));
    $tester->execute(['file' => $doc, '--input' => 'not-json']);

    unlink($doc);

    expect($tester->getStatusCode())->toBe(1)
        ->and($tester->getDisplay())->toContain('--input must be a JSON object');
});

it('accepts rate limiting and concurrency policies via --policy overrides', function (): void {
    $client = okClient();
    $factory = new HttpFactory();
    $sources = createTestSources($client, $factory);

    $doc = sys_get_temp_dir().'/arazzo-cli-ratelimit-'.uniqid().'.yaml';
    arazzoDoc($doc);

    $command = new RunCommand(arazzo: createTestArazzo($client, $factory, $sources));
    $specs = [
        'http.rateLimit.requestsPerSecond=10',
        'http.rateLimit.burst=2',
        'http.rateLimit.maxConcurrent=8',
        'http.rateLimit.scope=run',
        'http.rateLimit.failFast=true',
    ];

    $input = new ArrayInput(['file' => $doc, '--policy' => $specs], $command->getDefinition());
    $bound = (new CliConfigLoader())->resolveFromInput($input);

    $tester = new CommandTester($command);
    $tester->execute([
        'file' => $doc,
        '--policy' => $specs,
    ]);

    unlink($doc);

    expect($tester->getStatusCode())->toBe(0)
        ->and($tester->getDisplay())->toContain('workflow pingFlow: succeeded')
        ->and($bound->runtime->http->rateLimit->requestsPerSecond)->toBe(10.0)
        ->and($bound->runtime->http->rateLimit->burst)->toBe(2)
        ->and($bound->runtime->http->rateLimit->maxConcurrent)->toBe(8)
        ->and($bound->runtime->http->rateLimit->scope)->toBe(RateLimitScope::Run)
        ->and($bound->runtime->http->rateLimit->failFast)->toBeTrue();
});

it('formats invalid rate-limit policy errors cleanly and exits 2', function (): void {
    $client = okClient();
    $factory = new HttpFactory();
    $sources = createTestSources($client, $factory);

    $doc = sys_get_temp_dir().'/arazzo-cli-bad-ratelimit-'.uniqid().'.yaml';
    arazzoDoc($doc);

    $command = new RunCommand(arazzo: createTestArazzo($client, $factory, $sources));
    $tester = new CommandTester($command);
    $tester->execute([
        'file' => $doc,
        '--policy' => ['http.rateLimit.requestsPerSecond=-1'],
    ]);

    unlink($doc);

    expect($tester->getStatusCode())->toBe(2)
        ->and($tester->getDisplay())->not->toContain('Stack trace');
});

function multiWorkflowDoc(string $tmp): void
{
    file_put_contents($tmp, <<<'YAML'
        arazzo: "1.0.0"
        info:
          title: Multi Workflow CLI
          version: "1"
        sourceDescriptions:
          - name: api
            url: https://mini.example/openapi.json
            type: openapi
        workflows:
          - workflowId: flowA
            steps:
              - stepId: sharedStep
                timeout: 5000
                operationPath: "{$sourceDescriptions.api.url}#/paths/~1ping/get"
                successCriteria:
                  - condition: "${response.statusCode} == 200"
          - workflowId: flowB
            steps:
              - stepId: sharedStep
                timeout: 5000
                operationPath: "{$sourceDescriptions.api.url}#/paths/~1ping/get"
                successCriteria:
                  - condition: "${response.statusCode} == 200"
        YAML);
}

function singleStepOutputDoc(string $tmp): void
{
    file_put_contents($tmp, <<<'YAML'
        arazzo: "1.0.0"
        info:
          title: Single Step Output
          version: "1"
        sourceDescriptions:
          - name: api
            url: https://mini.example/openapi.json
            type: openapi
        workflows:
          - workflowId: authFlow
            steps:
              - stepId: login
                timeout: 5000
                operationPath: "{$sourceDescriptions.api.url}#/paths/~1ping/get"
                outputs:
                  token: "$response.body.token"
                successCriteria:
                  - condition: "${response.statusCode} == 200"
              - stepId: getProfile
                timeout: 5000
                parameters:
                  - name: Authorization
                    in: header
                    value: "$steps.login.outputs.token"
                operationPath: "{$sourceDescriptions.api.url}#/paths/~1ping/get"
                successCriteria:
                  - condition: "${response.statusCode} == 200"
        YAML);
}

function singleStepDoc(string $tmp): void
{
    file_put_contents($tmp, <<<'YAML'
        arazzo: "1.0.0"
        info:
          title: Single Step CLI
          version: "1"
        sourceDescriptions:
          - name: api
            url: https://mini.example/openapi.json
            type: openapi
        workflows:
          - workflowId: checkout
            steps:
              - stepId: login
                timeout: 5000
                operationPath: "{$sourceDescriptions.api.url}#/paths/~1ping/get"
                successCriteria:
                  - condition: "${response.statusCode} == 200"
              - stepId: fetch-config
                timeout: 5000
                dependsOn:
                  - login
                operationPath: "{$sourceDescriptions.api.url}#/paths/~1ping/get"
                successCriteria:
                  - condition: "${response.statusCode} == 200"
              - stepId: create-order
                timeout: 5000
                dependsOn:
                  - fetch-config
                operationPath: "{$sourceDescriptions.api.url}#/paths/~1ping/get"
                successCriteria:
                  - condition: "${response.statusCode} == 200"
              - stepId: create-shipment
                timeout: 5000
                dependsOn:
                  - create-order
                operationPath: "{$sourceDescriptions.api.url}#/paths/~1ping/get"
                successCriteria:
                  - condition: "${response.statusCode} == 200"
              - stepId: cleanup
                timeout: 5000
                operationPath: "{$sourceDescriptions.api.url}#/paths/~1ping/get"
                successCriteria:
                  - condition: "${response.statusCode} == 200"
        YAML);
}

it('fails fast when --no-deps is passed without --step', function (): void {
    $client = okClient();
    $factory = new HttpFactory();
    $sources = createTestSources($client, $factory);

    $command = new RunCommand(createTestRunner($client, $factory, $sources));
    $tester = new CommandTester($command);

    $doc = sys_get_temp_dir().'/arazzo-cli-no-deps-guard-'.uniqid().'.yaml';
    arazzoDoc($doc);

    $tester->execute(['file' => $doc, '--no-deps' => true]);

    unlink($doc);

    expect($tester->getStatusCode())->toBe(1)
        ->and($tester->getDisplay())->toContain('The "--no-deps" option requires "--step" to be specified.');
});

it('executes target step and upstream dependencies and marks roles (S1, S7)', function (): void {
    $client = okClient();
    $factory = new HttpFactory();
    $sources = createTestSources($client, $factory);

    $command = new RunCommand(createTestRunner($client, $factory, $sources));
    $tester = new CommandTester($command);

    $doc = sys_get_temp_dir().'/arazzo-cli-step-deps-'.uniqid().'.yaml';
    singleStepDoc($doc);

    $tester->execute(['file' => $doc, '--step' => 'create-order']);

    unlink($doc);

    expect($tester->getStatusCode())->toBe(0)
        ->and($tester->getDisplay())->toContain('workflow checkout: succeeded')
        ->and($tester->getDisplay())->toContain('✔ login (dependency)')
        ->and($tester->getDisplay())->toContain('✔ fetch-config (dependency)')
        ->and($tester->getDisplay())->toContain('✔ create-order (target)')
        ->and($tester->getDisplay())->not->toContain('create-shipment')
        ->and($tester->getDisplay())->not->toContain('cleanup');
});

it('executes only up to target step (S2)', function (): void {
    $client = okClient();
    $factory = new HttpFactory();
    $sources = createTestSources($client, $factory);

    $command = new RunCommand(createTestRunner($client, $factory, $sources));
    $tester = new CommandTester($command);

    $doc = sys_get_temp_dir().'/arazzo-cli-upto-target-'.uniqid().'.yaml';
    singleStepDoc($doc);

    $tester->execute(['file' => $doc, '-s' => 'fetch-config']);

    unlink($doc);

    expect($tester->getStatusCode())->toBe(0)
        ->and($tester->getDisplay())->toContain('workflow checkout: succeeded')
        ->and($tester->getDisplay())->toContain('✔ login (dependency)')
        ->and($tester->getDisplay())->toContain('✔ fetch-config (target)')
        ->and($tester->getDisplay())->not->toContain('create-order')
        ->and($tester->getDisplay())->not->toContain('create-shipment');
});

it('fails before requests when --no-deps has missing upstream output (S4)', function (): void {
    $requestCount = 0;
    $client = new class($requestCount) implements ClientInterface
    {
        public function __construct(public int &$count) {}

        public function sendRequest(RequestInterface $request): ResponseInterface
        {
            $this->count++;

            return new Response(200, ['Content-Type' => 'application/json'], '{"token":"xyz"}');
        }
    };
    $factory = new HttpFactory();
    $sources = createTestSources($client, $factory);

    $command = new RunCommand(createTestRunner($client, $factory, $sources));
    $tester = new CommandTester($command);

    $doc = sys_get_temp_dir().'/arazzo-cli-missing-dep-'.uniqid().'.yaml';
    singleStepOutputDoc($doc);

    $tester->execute(['file' => $doc, '--step' => 'getProfile', '--no-deps' => true]);

    unlink($doc);

    expect($tester->getStatusCode())->toBe(1)
        ->and($requestCount)->toBe(0)
        ->and($tester->getDisplay())->toContain("requires output 'token' from upstream step 'login'")
        ->and($tester->getDisplay())->toContain('Supply the value via --input or remove --no-deps.');
});

it('executes only target when --no-deps and output supplied via --input (S3)', function (): void {
    $client = okClient();
    $factory = new HttpFactory();
    $sources = createTestSources($client, $factory);

    $command = new RunCommand(createTestRunner($client, $factory, $sources));
    $tester = new CommandTester($command);

    $doc = sys_get_temp_dir().'/arazzo-cli-nodeps-input-'.uniqid().'.yaml';
    singleStepOutputDoc($doc);

    $tester->execute([
        'file' => $doc,
        '--step' => 'getProfile',
        '--no-deps' => true,
        '--input' => '{"token": "my-secret-token"}',
    ]);

    unlink($doc);

    expect($tester->getStatusCode())->toBe(0)
        ->and($tester->getDisplay())->toContain('workflow authFlow: succeeded')
        ->and($tester->getDisplay())->toContain('✔ getProfile (target)')
        ->and($tester->getDisplay())->not->toContain('login');
});

it('fails before requests when step id is unknown and lists valid ids (S5)', function (): void {
    $requestCount = 0;
    $client = new class($requestCount) implements ClientInterface
    {
        public function __construct(public int &$count) {}

        public function sendRequest(RequestInterface $request): ResponseInterface
        {
            $this->count++;

            return new Response(200, ['Content-Type' => 'application/json'], '{}');
        }
    };
    $factory = new HttpFactory();
    $sources = createTestSources($client, $factory);

    $command = new RunCommand(createTestRunner($client, $factory, $sources));
    $tester = new CommandTester($command);

    $doc = sys_get_temp_dir().'/arazzo-cli-unknown-step-'.uniqid().'.yaml';
    singleStepDoc($doc);

    $tester->execute(['file' => $doc, '--step' => 'nonexistent']);

    unlink($doc);

    expect($tester->getStatusCode())->toBe(1)
        ->and($requestCount)->toBe(0)
        ->and($tester->getDisplay())->toContain("Unknown step 'nonexistent'")
        ->and($tester->getDisplay())->toContain('login')
        ->and($tester->getDisplay())->toContain('fetch-config')
        ->and($tester->getDisplay())->toContain('create-order');
});

it('fails before requests when step is ambiguous across workflows without --workflow', function (): void {
    $requestCount = 0;
    $client = new class($requestCount) implements ClientInterface
    {
        public function __construct(public int &$count) {}

        public function sendRequest(RequestInterface $request): ResponseInterface
        {
            $this->count++;

            return new Response(200, ['Content-Type' => 'application/json'], '{}');
        }
    };
    $factory = new HttpFactory();
    $sources = createTestSources($client, $factory);

    $command = new RunCommand(createTestRunner($client, $factory, $sources));
    $tester = new CommandTester($command);

    $doc = sys_get_temp_dir().'/arazzo-cli-ambiguous-'.uniqid().'.yaml';
    multiWorkflowDoc($doc);

    $tester->execute(['file' => $doc, '--step' => 'sharedStep']);

    expect($tester->getStatusCode())->toBe(1)
        ->and($requestCount)->toBe(0)
        ->and($tester->getDisplay())->toContain("Step 'sharedStep' is ambiguous; it exists in multiple workflows: flowA, flowB");

    // When disambiguated with --workflow, it succeeds
    $tester->execute(['file' => $doc, '--step' => 'sharedStep', '--workflow' => 'flowB']);

    unlink($doc);

    expect($tester->getStatusCode())->toBe(0)
        ->and($tester->getDisplay())->toContain('workflow flowB: succeeded')
        ->and($tester->getDisplay())->toContain('✔ sharedStep (target)');
});

it('reports sequential fallback notice when --step and --parallel are combined (S6)', function (): void {
    $client = okClient();
    $factory = new HttpFactory();
    $sources = createTestSources($client, $factory);

    $command = new RunCommand(createTestRunner($client, $factory, $sources));
    $tester = new CommandTester($command);

    $doc = sys_get_temp_dir().'/arazzo-cli-parallel-fallback-'.uniqid().'.yaml';
    singleStepDoc($doc);

    // With --parallel: notice is rendered
    $tester->execute(['file' => $doc, '--step' => 'create-order', '--parallel' => true]);

    expect($tester->getStatusCode())->toBe(0)
        ->and($tester->getDisplay())->toContain('Notice: --step implies sequential execution; running sequentially')
        ->and($tester->getDisplay())->toContain('✔ create-order (target)');

    // Without --parallel: notice is not rendered
    $tester->execute(['file' => $doc, '--step' => 'create-order']);

    unlink($doc);

    expect($tester->getStatusCode())->toBe(0)
        ->and($tester->getDisplay())->not->toContain('Notice:')
        ->and($tester->getDisplay())->toContain('✔ create-order (target)');
});

it('halts single-step execution when a sub-workflow dependency without successCriteria fails', function (): void {
    $calls = 0;
    $client = new class($calls) implements ClientInterface
    {
        public function __construct(public int &$calls) {}

        public function sendRequest(RequestInterface $request): ResponseInterface
        {
            $this->calls++;

            return new Response(500, ['Content-Type' => 'application/json'], '{"error":"child failed"}');
        }
    };
    $factory = new HttpFactory();
    $sources = createTestSources($client, $factory);

    $command = new RunCommand(createTestRunner($client, $factory, $sources));
    $tester = new CommandTester($command);

    $doc = sys_get_temp_dir().'/arazzo-cli-subwf-dep-fail-'.uniqid().'.yaml';
    file_put_contents($doc, <<<'YAML'
        arazzo: "1.0.0"
        info:
          title: SubWorkflow Dependency Failure
          version: "1"
        sourceDescriptions:
          - name: api
            url: https://mini.example/openapi.json
            type: openapi
        workflows:
          - workflowId: authChild
            steps:
              - stepId: childLogin
                timeout: 5000
                operationPath: "{$sourceDescriptions.api.url}#/paths/~1ping/get"
                successCriteria:
                  - condition: "${response.statusCode} == 200"
          - workflowId: mainFlow
            steps:
              - stepId: runAuth
                timeout: 5000
                workflowId: authChild
              - stepId: createOrder
                timeout: 5000
                dependsOn:
                  - runAuth
                operationPath: "{$sourceDescriptions.api.url}#/paths/~1ping/get"
                successCriteria:
                  - condition: "${response.statusCode} == 200"
        YAML);

    $tester->execute(['file' => $doc, '--workflow' => 'mainFlow', '--step' => 'createOrder']);

    unlink($doc);

    expect($tester->getStatusCode())->toBe(1)
        ->and($calls)->toBe(1)
        ->and($tester->getDisplay())->toContain('workflow mainFlow: failed')
        ->and($tester->getDisplay())->toContain('✘ runAuth (dependency)')
        ->and($tester->getDisplay())->not->toContain('createOrder');
});

it('formats unknown workflow errors cleanly when --step is combined with an unknown --workflow', function (): void {
    $client = okClient();
    $factory = new HttpFactory();
    $sources = createTestSources($client, $factory);

    $doc = sys_get_temp_dir().'/arazzo-cli-step-unknown-wf-'.uniqid().'.yaml';
    arazzoDoc($doc);

    $command = new RunCommand(arazzo: createTestArazzo($client, $factory, $sources));
    $tester = new CommandTester($command);
    $tester->execute(['file' => $doc, '--step' => 'ping', '--workflow' => 'nope']);

    unlink($doc);

    expect($tester->getStatusCode())->toBe(1)
        ->and($tester->getDisplay())->toContain("Unknown workflow 'nope'")
        ->and($tester->getDisplay())->not->toContain('Stack trace');
});

it('formats invalid http.rateLimit.scope values cleanly without throwing ValueError', function (): void {
    $client = okClient();
    $factory = new HttpFactory();
    $sources = createTestSources($client, $factory);

    $doc = sys_get_temp_dir().'/arazzo-cli-bad-scope-'.uniqid().'.yaml';
    arazzoDoc($doc);

    $command = new RunCommand(arazzo: createTestArazzo($client, $factory, $sources));
    $tester = new CommandTester($command);
    $tester->execute(['file' => $doc, '--policy' => ['http.rateLimit.scope=invalid-scope']]);

    unlink($doc);

    expect($tester->getStatusCode())->toBe(2)
        ->and($tester->getDisplay())->toContain('invalid-scope')
        ->and($tester->getDisplay())->not->toContain('Stack trace');
});

it('executes AsyncAPI, SOAP, and RPC workflows through the CLI via discovered protocol plugins (S1)', function (): void {
    $factory = new HttpFactory();
    $dir = sys_get_temp_dir().'/arazzo-cli-protocols-'.uniqid();
    mkdir($dir, 0o777, true);

    $previousCwd = getcwd() ?: '.';

    try {
        // 1. AsyncAPI send workflow
        $asyncClient = new CliRecordingHttpClient([
            new Response(202, ['Content-Type' => 'application/json'], '{}'),
        ]);
        $asyncDoc = $dir.'/async.yaml';
        file_put_contents($asyncDoc, <<<'YAML'
            arazzo: "1.1.0"
            info:
              title: CLI AsyncAPI
              version: "1"
            sourceDescriptions: []
            workflows:
              - workflowId: publishEvent
                steps:
                  - stepId: publish
                    timeout: 5000
                    action: send
                    channelPath: https://broker.example/events
                    successCriteria:
                      - condition: "$statusCode == 202"
            YAML);

        $asyncTester = new CommandTester(new RunCommand(
            arazzo: Arazzo::make()
                ->withTransport(TransportContext::fromPsrClient($asyncClient, $factory))
                ->withProtocolPolicy(cliUnsafeHttpPolicy()),
        ));
        $asyncTester->execute(['file' => $asyncDoc]);

        expect($asyncTester->getStatusCode())->toBe(0)
            ->and($asyncTester->getDisplay())->toContain('publishEvent: succeeded')
            ->and($asyncClient->requests)->toHaveCount(1)
            ->and((string) $asyncClient->requests[0]->getUri())->toBe('https://broker.example/events');

        // 2. SOAP workflow via local WSDL
        $soapClient = new CliRecordingHttpClient([
            new Response(
                200,
                ['Content-Type' => 'text/xml; charset=utf-8'],
                '<?xml version="1.0" encoding="UTF-8"?><soap:Envelope xmlns:soap="http://schemas.xmlsoap.org/soap/envelope/"><soap:Body><AddResponse xmlns="urn:calculator"><result>5</result></AddResponse></soap:Body></soap:Envelope>',
            ),
        ]);
        $wsdlPath = $dir.'/calculator.wsdl';
        copy(__DIR__.'/../../../protocol-soap/tests/fixtures/calculator.wsdl', $wsdlPath);

        $soapDoc = $dir.'/soap.yaml';
        file_put_contents($soapDoc, <<<'YAML'
            arazzo: "1.1.0"
            info:
              title: CLI SOAP
              version: "1"
            sourceDescriptions:
              - name: calc
                url: calculator.wsdl
                type: wsdl
            workflows:
              - workflowId: addSoap
                steps:
                  - stepId: add
                    timeout: 5000
                    operationName: "$sourceDescriptions.calc.Add"
                    parameters:
                      - name: a
                        value: 2
                      - name: b
                        value: 3
                    successCriteria:
                      - condition: "$statusCode == 200"
            YAML);

        $soapTester = new CommandTester(new RunCommand(
            arazzo: Arazzo::make()
                ->withTransport(TransportContext::fromPsrClient($soapClient, $factory))
                ->withProtocolPolicy(SoapPolicy::default()->withBlockPrivateNetworks(false)->withAllowUnsafeClient(true)),
        ));
        $soapTester->execute(['file' => $soapDoc]);

        expect($soapTester->getStatusCode())->toBe(0)
            ->and($soapTester->getDisplay())->toContain('addSoap: succeeded')
            ->and($soapClient->requests)->toHaveCount(1)
            ->and((string) $soapClient->requests[0]->getUri())->toBe('http://localhost:8080/soap/calculator');

        // 3. RPC workflow via Protobuf
        $rpcClient = new CliRecordingHttpClient([
            new Response(200, ['Content-Type' => 'application/protobuf'], "\x08\x05"),
        ]);
        $protoText = (string) file_get_contents(__DIR__.'/../../../protocol-rpc/tests/Fixtures/calculator.proto');
        $protoFetcher = new class($protoText) implements SourceFetcherInterface
        {
            public function __construct(private readonly string $protoText) {}

            public function fetch(string $urlOrPath, string $basePath = ''): string
            {
                return $this->protoText;
            }
        };

        $rpcDoc = $dir.'/rpc.yaml';
        file_put_contents($rpcDoc, <<<'YAML'
            arazzo: "1.1.0"
            info:
              title: CLI RPC
              version: "1"
            sourceDescriptions:
              - name: calc
                url: https://rpc.example/twirp/demo.calculator.CalculatorService/Add
                type: protobuf
            workflows:
              - workflowId: addRpc
                steps:
                  - stepId: add
                    timeout: 5000
                    rpcMethod: "$sourceDescriptions.calc.CalculatorService/Add"
                    rpcProtocol: twirp
                    parameters:
                      - name: a
                        value: 2
                      - name: b
                        value: 3
                    successCriteria:
                      - condition: "$statusCode == 200"
            YAML);

        $rpcTester = new CommandTester(new RunCommand(
            arazzo: Arazzo::make()
                ->withTransport(TransportContext::fromPsrClient($rpcClient, $factory))
                ->withProtocolPolicy(RpcOutboundSafetyPolicy::default()->withAllowUnsafeClient(true))
                ->withSources(Sources::make()->withFetcher('https', $protoFetcher)),
        ));
        $rpcTester->execute(['file' => $rpcDoc]);

        expect($rpcTester->getStatusCode())->toBe(0)
            ->and($rpcTester->getDisplay())->toContain('addRpc: succeeded')
            ->and($rpcClient->requests)->toHaveCount(1)
            ->and((string) $rpcClient->requests[0]->getUri())->toBe('https://rpc.example/twirp/demo.calculator.CalculatorService/Add');
    } finally {
        chdir($previousCwd);
        array_map('unlink', glob($dir.'/*') ?: []);
        @rmdir($dir);
    }
});

/**
 * Helper to create a nested project root for relative path / CWD tests.
 *
 * @return array{root: string, workflow: string, input: string}
 */
function createRelativeProjectFixture(): array
{
    $root = sys_get_temp_dir().'/arazzo-cli-rel-'.uniqid();
    mkdir($root.'/workflows', 0o777, true);
    mkdir($root.'/inputs', 0o777, true);

    file_put_contents($root.'/workflows/openapi.yaml', <<<'YAML'
        openapi: "3.0.3"
        info:
          title: Relative API
          version: "1.0.0"
        servers:
          - url: https://mini.example
        paths:
          /greet:
            get:
              operationId: greet
              parameters:
                - name: username
                  in: query
                  required: true
                  schema:
                    type: string
              responses:
                "200":
                  description: ok
        YAML);

    $workflow = $root.'/workflows/checkout.yaml';
    file_put_contents($workflow, <<<'YAML'
        arazzo: "1.0.0"
        info:
          title: Checkout CLI
          version: "1"
        sourceDescriptions:
          - name: api
            url: ./openapi.yaml
            type: openapi
        workflows:
          - workflowId: checkout
            inputs:
              type: object
              required: [username]
              properties:
                username:
                  type: string
            steps:
              - stepId: greet
                timeout: 5000
                operationPath: "{$sourceDescriptions.api.url}#/paths/~1greet/get"
                parameters:
                  - name: username
                    in: query
                    value: "$inputs.username"
                successCriteria:
                  - condition: "$statusCode == 200"
        YAML);

    $input = $root.'/inputs/data.json';
    file_put_contents($input, '{"username": "alice"}');

    return ['root' => $root, 'workflow' => $workflow, 'input' => $input];
}

function cleanupRelativeProjectFixture(string $root): void
{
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

it('resolves relative at input files from caller working directory', function (): void {
    $fixture = createRelativeProjectFixture();
    $originalCwd = getcwd() ?: '.';
    $warnings = [];

    chdir($fixture['root']);
    $expectedCwd = getcwd();

    set_error_handler(static function (int $severity, string $message) use (&$warnings): bool {
        $warnings[] = $message;

        return true;
    });

    try {
        $client = new CliRecordingHttpClient([
            new Response(200, ['Content-Type' => 'application/json'], '{}'),
        ]);
        $factory = new HttpFactory();

        $command = new RunCommand(
            arazzo: Arazzo::make()
                ->withTransport(TransportContext::fromPsrClient($client, $factory))
                ->withProtocolPolicy(cliUnsafeHttpPolicy()),
        );
        $tester = new CommandTester($command);
        $tester->execute([
            'file' => 'workflows/checkout.yaml',
            '--input' => '@inputs/data.json',
        ]);

        $cwdAfter = getcwd();

        expect($warnings)->toBe([])
            ->and($tester->getStatusCode())->toBe(0)
            ->and($tester->getDisplay())->toContain('checkout: succeeded')
            ->and($client->requests)->toHaveCount(1)
            ->and((string) $client->requests[0]->getUri())->toBe('https://mini.example/greet?username=alice')
            ->and($cwdAfter)->toBe($expectedCwd);
    } finally {
        restore_error_handler();
        chdir($originalCwd);
        cleanupRelativeProjectFixture($fixture['root']);
    }
});

it('fails cleanly with zero PHP warnings when --input @file is missing or a directory', function (): void {
    $fixture = createRelativeProjectFixture();
    $originalCwd = getcwd() ?: '.';
    $warnings = [];

    chdir($fixture['root']);
    $expectedCwd = getcwd();

    set_error_handler(static function (int $severity, string $message) use (&$warnings): bool {
        $warnings[] = $message;

        return true;
    });

    try {
        $factory = new HttpFactory();
        $command = new RunCommand(
            arazzo: Arazzo::make()->withTransport(TransportContext::fromPsrClient(okClient(), $factory)),
        );
        $tester = new CommandTester($command);

        $tester->execute([
            'file' => 'workflows/checkout.yaml',
            '--input' => '@inputs/missing.json',
        ]);

        expect($warnings)->toBe([])
            ->and($tester->getStatusCode())->toBe(1)
            ->and($tester->getDisplay())->toContain('Input file not found or not readable: inputs/missing.json')
            ->and(getcwd())->toBe($expectedCwd);

        $tester->execute([
            'file' => 'workflows/checkout.yaml',
            '--input' => '@inputs',
        ]);

        expect($warnings)->toBe([])
            ->and($tester->getStatusCode())->toBe(1)
            ->and($tester->getDisplay())->toContain('Input file not found or not readable: inputs')
            ->and(getcwd())->toBe($expectedCwd);

        $tester->execute([
            'file' => 'workflows/checkout.yaml',
            '--input' => '@',
        ]);

        expect($warnings)->toBe([])
            ->and($tester->getStatusCode())->toBe(1)
            ->and($tester->getDisplay())->toContain('Input file not found or not readable:')
            ->and(getcwd())->toBe($expectedCwd);
    } finally {
        restore_error_handler();
        chdir($originalCwd);
        cleanupRelativeProjectFixture($fixture['root']);
    }
});

it('restores caller working directory even when workflow execution fails or throws', function (): void {
    $fixture = createRelativeProjectFixture();
    $originalCwd = getcwd() ?: '.';

    chdir($fixture['root']);
    $expectedCwd = getcwd();

    try {
        // 1. Workflow returns a failed execution status (HTTP 500)
        $failingClient = new CliRecordingHttpClient([
            new Response(500, ['Content-Type' => 'application/json'], '{}'),
        ]);
        $factory = new HttpFactory();

        $failTester = new CommandTester(new RunCommand(
            arazzo: Arazzo::make()
                ->withTransport(TransportContext::fromPsrClient($failingClient, $factory))
                ->withProtocolPolicy(cliUnsafeHttpPolicy()),
        ));
        $failTester->execute([
            'file' => 'workflows/checkout.yaml',
            '--input' => '@inputs/data.json',
        ]);

        expect($failTester->getStatusCode())->toBe(1)
            ->and($failTester->getDisplay())->toContain('checkout: failed')
            ->and(getcwd())->toBe($expectedCwd);

        // 2. Runner throws an unexpected RuntimeException
        $throwingRunner = Mockery::mock(RunnerInterface::class);
        $throwingRunner->shouldReceive('run')
            ->once()
            ->andThrow(new RuntimeException('runner boom'));

        $throwTester = new CommandTester(new RunCommand(runner: $throwingRunner));

        expect(fn () => $throwTester->execute([
            'file' => 'workflows/checkout.yaml',
            '--input' => '@inputs/data.json',
        ]))->toThrow(RuntimeException::class, 'runner boom')
            ->and(getcwd())->toBe($expectedCwd);
    } finally {
        chdir($originalCwd);
        cleanupRelativeProjectFixture($fixture['root']);
    }
});
