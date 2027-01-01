<?php

declare(strict_types=1);

use Alama\Arazzo\Arazzo;
use Alama\Arazzo\Cli\Console\Command\RunCommand;
use Alama\Arazzo\Contracts\Composition\TransportContext;
use Alama\Arazzo\Contracts\Interfaces\OperationExecutorPluginInterface;
use Alama\Arazzo\Contracts\Observability\TracerInterface;
use Alama\Arazzo\Contracts\Spec\ArazzoDocument;
use Alama\Arazzo\Contracts\Spec\Enum\SourceType;
use Alama\Arazzo\Contracts\Spec\SourceDocument;
use Alama\Arazzo\Contracts\Validation\Error;
use Alama\Arazzo\Contracts\Validation\ValidationResult;
use Alama\Arazzo\Protocol\Http\Policy\HttpPolicy;
use Alama\Arazzo\Protocol\Http\Policy\OutboundSafetyPolicy;
use Alama\Arazzo\Protocol\Http\Policy\TransferPolicy;
use Alama\Arazzo\Runner\Data\WorkflowExecutionResult;
use Alama\Arazzo\Runner\Exceptions\PreflightFailureException;
use Alama\Arazzo\Runner\Policy\ExecutionPolicy;
use Alama\Arazzo\Runner\RunnerInterface;
use Alama\Arazzo\Sources\Sources;
use GuzzleHttp\Psr7\HttpFactory;
use GuzzleHttp\Psr7\Response;
use Psr\Clock\ClockInterface;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

function makeJsonTestDir(): string
{
    $dir = sys_get_temp_dir().'/arazzo_json_'.bin2hex(random_bytes(6));
    mkdir($dir, 0o777, true);

    return $dir;
}

function cleanupJsonTestDir(string $dir): void
{
    if (!is_dir($dir)) {
        return;
    }

    foreach (scandir($dir) ?: [] as $entry) {
        if ($entry === '.' || $entry === '..') {
            continue;
        }
        $path = $dir.DIRECTORY_SEPARATOR.$entry;
        is_dir($path) ? cleanupJsonTestDir($path) : @unlink($path);
    }

    @rmdir($dir);
}

function jsonOpenApiSource(): SourceDocument
{
    return new SourceDocument('api', SourceType::Openapi, 'https://mini.example/openapi.json', [
        'openapi' => '3.0.3',
        'info' => ['title' => 'Mini', 'version' => '1'],
        'servers' => [['url' => 'https://198.51.100.1']],
        'paths' => [
            '/pets/{id}' => [
                'get' => [
                    'operationId' => 'getPet',
                    'parameters' => [
                        ['name' => 'id', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'integer']],
                    ],
                    'responses' => [
                        '200' => [
                            'description' => 'ok',
                            'content' => [
                                'application/json' => [
                                    'schema' => [
                                        'type' => 'object',
                                        'required' => ['id'],
                                        'properties' => [
                                            'id' => ['type' => 'integer'],
                                            'name' => ['type' => 'string'],
                                        ],
                                    ],
                                ],
                            ],
                        ],
                    ],
                ],
            ],
        ],
    ]);
}

function jsonArazzoDoc(string $dir, bool $withOutputs = true): string
{
    $outputsBlock = $withOutputs ? "    outputs:\n      petName: \"\$steps.fetch.outputs.name\"\n" : '';
    $stepOutputs = $withOutputs ? "        outputs:\n          name: \"\$response.body#/name\"\n" : '';

    $path = $dir.'/workflow.yaml';
    file_put_contents($path, <<<YAML
        arazzo: "1.0.0"
        info: { title: JSON Test, version: "1.0" }
        sourceDescriptions:
          - name: api
            url: https://mini.example/openapi.json
            type: openapi
        workflows:
          - workflowId: petFlow
        {$outputsBlock}    steps:
              - stepId: fetch
                operationPath: "{\$sourceDescriptions.api.url}#/paths/~1pets~1{id}/get"
                parameters:
                  - { name: id, in: path, value: 7 }
        {$stepOutputs}        successCriteria:
                  - condition: "\$statusCode == 200"
        YAML);

    return $path;
}

function makeJsonRunCommand(ResponseInterface ...$responses): RunCommand
{
    $client = new class($responses) implements ClientInterface
    {
        /** @var list<ResponseInterface> */
        private array $queue;

        /** @param list<ResponseInterface> $queue */
        public function __construct(array $queue)
        {
            $this->queue = $queue;
        }

        public function sendRequest(RequestInterface $request): ResponseInterface
        {
            return array_shift($this->queue) ?? new Response(200, ['Content-Type' => 'application/json'], '{}');
        }
    };

    $factory = new HttpFactory();
    $sources = Sources::make()->withHttpClient($client, $factory)->withDocument(jsonOpenApiSource());
    $policy = HttpPolicy::default()->withSafety(
        OutboundSafetyPolicy::default()->withTransfer(TransferPolicy::default()->withAllowUnsafeClient(true)),
    );

    return new RunCommand(
        arazzo: Arazzo::make()
            ->withTransport(TransportContext::fromPsrClient($client, $factory))
            ->withProtocolPolicy($policy)
            ->withSources($sources),
    );
}

it('emits structured --json output on workflow success with outputs and empty outputs object', function (): void {
    $dir = makeJsonTestDir();

    try {
        $docWithOutputs = jsonArazzoDoc($dir, withOutputs: true);
        $tester = new CommandTester(makeJsonRunCommand(
            new Response(200, ['Content-Type' => 'application/json'], '{"id":7,"name":"Fido"}'),
        ));

        $exit = $tester->execute(['file' => $docWithOutputs, '--json' => true]);
        $decoded = json_decode($tester->getDisplay(), true, 512, JSON_THROW_ON_ERROR);

        expect($exit)->toBe(Command::SUCCESS)
            ->and($decoded)->toBe([
                'workflowId' => 'petFlow',
                'status' => 'succeeded',
                'outputs' => ['petName' => 'Fido'],
                'steps' => [
                    [
                        'stepId' => 'fetch',
                        'success' => true,
                        'role' => 'standard',
                        'outputs' => ['name' => 'Fido'],
                        'error' => null,
                    ],
                ],
                'errors' => [],
            ]);

        // Empty outputs must serialize as JSON {} rather than []
        $docNoOutputs = jsonArazzoDoc($dir, withOutputs: false);
        $emptyTester = new CommandTester(makeJsonRunCommand(
            new Response(200, ['Content-Type' => 'application/json'], '{"id":7}'),
        ));
        $emptyExit = $emptyTester->execute(['file' => $docNoOutputs, '--json' => true]);

        expect($emptyExit)->toBe(Command::SUCCESS)
            ->and($emptyTester->getDisplay())->toContain('"outputs": {}');
    } finally {
        cleanupJsonTestDir($dir);
    }
});

it('emits structured --json output on step failure with exit code 1', function (): void {
    $dir = makeJsonTestDir();

    try {
        $doc = jsonArazzoDoc($dir, withOutputs: false);
        $tester = new CommandTester(makeJsonRunCommand(
            new Response(500, ['Content-Type' => 'application/json'], '{}'),
        ));

        $exit = $tester->execute(['file' => $doc, '--json' => true]);
        $decoded = json_decode($tester->getDisplay(), true, 512, JSON_THROW_ON_ERROR);

        expect($exit)->toBe(Command::FAILURE)
            ->and($decoded['workflowId'])->toBe('petFlow')
            ->and($decoded['status'])->toBe('failed')
            ->and($decoded['steps'][0]['stepId'])->toBe('fetch')
            ->and($decoded['steps'][0]['success'])->toBeFalse()
            ->and($decoded['errors'])->not->toBeEmpty();
    } finally {
        cleanupJsonTestDir($dir);
    }
});

it('emits structured --json output on SchemaValidationException with violation details', function (): void {
    $dir = makeJsonTestDir();

    try {
        $doc = jsonArazzoDoc($dir, withOutputs: false);
        $tester = new CommandTester(makeJsonRunCommand(
            new Response(200, ['Content-Type' => 'application/json'], '{"id":"not-an-int"}'),
        ));

        $exit = $tester->execute(['file' => $doc, '--json' => true]);
        $decoded = json_decode($tester->getDisplay(), true, 512, JSON_THROW_ON_ERROR);

        expect($exit)->toBe(Command::FAILURE)
            ->and($decoded['workflowId'])->toBe('petFlow')
            ->and($decoded['status'])->toBe('failed')
            ->and($decoded['steps'])->toBe([])
            ->and($decoded['errors'])->toHaveCount(1)
            ->and($decoded['errors'][0]['code'])->toBe('schema.validation_failed')
            ->and($decoded['errors'][0]['path'])->toBe('/id');
    } finally {
        cleanupJsonTestDir($dir);
    }
});

it('emits structured --json output on PreflightFailureException with exit 1 normally and exit 2 under --profile ci', function (): void {
    $preflightRunner = new class() implements RunnerInterface
    {
        public function run(ArazzoDocument $document, string $workflowId, array $inputs = [], ?ExecutionPolicy $policy = null): WorkflowExecutionResult
        {
            throw PreflightFailureException::fromResult(new ValidationResult(
                document: $document,
                errors: [new Error('runner.unresolved_operation', 'Missing op', '/workflows/0/steps/0')],
                warnings: [],
            ));
        }

        public function runStep(ArazzoDocument $document, string $stepId, array $inputs = [], ?string $workflowId = null, ?ExecutionPolicy $policy = null): WorkflowExecutionResult
        {
            throw new LogicException('Unused');
        }

        public function preflight(ArazzoDocument $document, ?string $workflowId = null, array $inputs = [], ?string $stepId = null): ValidationResult
        {
            throw new LogicException('Unused');
        }

        public function withPolicy(ExecutionPolicy $policy): static
        {
            return $this;
        }

        public function withExecutor(OperationExecutorPluginInterface $executor): static
        {
            return $this;
        }

        public function withEventDispatcher(EventDispatcherInterface $dispatcher): static
        {
            return $this;
        }

        public function withLogger(LoggerInterface $logger): static
        {
            return $this;
        }

        public function withTracer(TracerInterface $tracer): static
        {
            return $this;
        }

        public function withClock(ClockInterface $clock): static
        {
            return $this;
        }
    };

    $doc = __DIR__.'/../../fixtures/loader/minimal.yaml';
    $tester = new CommandTester(new RunCommand(runner: $preflightRunner));

    $exitDefault = $tester->execute(['file' => $doc, '--json' => true]);
    $decodedDefault = json_decode($tester->getDisplay(), true, 512, JSON_THROW_ON_ERROR);

    expect($exitDefault)->toBe(Command::FAILURE)
        ->and($decodedDefault['status'])->toBe('failed')
        ->and($decodedDefault['errors'])->toBe([
            ['code' => 'runner.unresolved_operation', 'message' => 'Missing op', 'path' => '/workflows/0/steps/0'],
        ]);

    $exitCi = $tester->execute(['file' => $doc, '--profile' => 'ci', '--json' => true]);
    $decodedCi = json_decode($tester->getDisplay(), true, 512, JSON_THROW_ON_ERROR);

    expect($exitCi)->toBe(Command::INVALID)
        ->and($decodedCi['status'])->toBe('failed')
        ->and($decodedCi['errors'][0]['code'])->toBe('runner.unresolved_operation');
});

it('emits structured --json output with exit code 2 on invalid --policy override', function (): void {
    $tester = new CommandTester(new RunCommand());
    $exit = $tester->execute([
        'file' => __DIR__.'/../../fixtures/loader/minimal.yaml',
        '--policy' => ['execution.maxSteps=notanint'],
        '--json' => true,
    ]);

    $decoded = json_decode($tester->getDisplay(), true, 512, JSON_THROW_ON_ERROR);

    expect($exit)->toBe(Command::INVALID)
        ->and($decoded['status'])->toBe('failed')
        ->and($decoded['errors'][0]['code'])->toBe('cli.policy_invalid_value')
        ->and($decoded['errors'][0]['path'])->toBe('execution.maxSteps');
});

it('emits pure valid JSON on stdout while routing PHP config skip warning to stderr in subprocess', function (): void {
    $dir = makeJsonTestDir();
    $bin = realpath(__DIR__.'/../../../bin/arazzo');
    expect($bin)->not->toBeFalse();

    file_put_contents($dir.'/arazzo.config.php', "<?php return ['execution' => ['maxSteps' => 5]];");
    file_put_contents($dir.'/.arazzo.yaml', "execution:\n  maxSteps: 10\n");
    copy(__DIR__.'/../../fixtures/loader/minimal.yaml', $dir.'/doc.yaml');

    try {
        $process = proc_open(
            [PHP_BINARY, $bin, 'run', 'doc.yaml', '--no-deps', '--profile', 'ci', '--json'],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            $dir,
        );
        expect(is_resource($process))->toBeTrue();

        fclose($pipes[0]);
        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exit = proc_close($process);

        $decoded = json_decode($stdout, true, 512, JSON_THROW_ON_ERROR);

        expect($exit)->toBe(Command::INVALID)
            ->and($stderr)->toContain('Skipping PHP configuration file')
            ->and($decoded['status'])->toBe('failed')
            ->and($decoded['errors'][0]['code'])->toBe('cli.invalid_step_flags');
    } finally {
        cleanupJsonTestDir($dir);
    }
});

it('emits valid --json output for parse, unknown workflow, invalid input, and execution errors', function (): void {
    $tester = new CommandTester(makeJsonRunCommand());
    $doc = __DIR__.'/../../fixtures/loader/minimal.yaml';

    // 1. Missing document file
    $exitMissing = $tester->execute(['file' => '/nonexistent/doc.yaml', '--json' => true]);
    $jsonMissing = json_decode($tester->getDisplay(), true, 512, JSON_THROW_ON_ERROR);
    expect($exitMissing)->toBe(Command::FAILURE)
        ->and($jsonMissing['status'])->toBe('failed')
        ->and($jsonMissing['errors'])->not->toBeEmpty();

    // 2. Unknown workflow
    $exitWorkflow = $tester->execute(['file' => $doc, '--workflow' => 'nope', '--json' => true]);
    $jsonWorkflow = json_decode($tester->getDisplay(), true, 512, JSON_THROW_ON_ERROR);
    expect($exitWorkflow)->toBe(Command::FAILURE)
        ->and($jsonWorkflow['status'])->toBe('failed')
        ->and($jsonWorkflow['errors'][0]['code'])->toBe('runner.unknown_workflow');

    // 3. Invalid --input JSON
    $exitInput = $tester->execute(['file' => $doc, '--input' => 'not-json', '--json' => true]);
    $jsonInput = json_decode($tester->getDisplay(), true, 512, JSON_THROW_ON_ERROR);
    expect($exitInput)->toBe(Command::FAILURE)
        ->and($jsonInput['status'])->toBe('failed')
        ->and($jsonInput['errors'][0]['code'])->toBe('cli.invalid_input');

    // 4. Unknown --step (ArazzoException in RunPreflight)
    $exitStep = $tester->execute(['file' => $doc, '--step' => 'ghost', '--json' => true]);
    $jsonStep = json_decode($tester->getDisplay(), true, 512, JSON_THROW_ON_ERROR);
    expect($exitStep)->toBe(Command::FAILURE)
        ->and($jsonStep['status'])->toBe('failed')
        ->and($jsonStep['errors'])->not->toBeEmpty();

    // 5. Invalid --policy http.rateLimit.requestsPerSecond emits config JSON error with exit code 2
    $exitRate = $tester->execute(['file' => $doc, '--policy' => ['http.rateLimit.requestsPerSecond=-5'], '--json' => true]);
    $jsonRate = json_decode($tester->getDisplay(), true, 512, JSON_THROW_ON_ERROR);
    expect($exitRate)->toBe(Command::INVALID)
        ->and($jsonRate['status'])->toBe('failed')
        ->and($jsonRate['errors'][0]['code'])->toBe('cli.policy_invalid_value');
});

it('exits 2 with valid JSON on invalid optional protocol policy values (B3)', function (string $policySpec): void {
    $tester = new CommandTester(new RunCommand());
    $exit = $tester->execute([
        'file' => __DIR__.'/../../fixtures/loader/minimal.yaml',
        '--policy' => [$policySpec],
        '--json' => true,
    ]);

    $decoded = json_decode($tester->getDisplay(), true, 512, JSON_THROW_ON_ERROR);

    expect($exit)->toBe(Command::INVALID)
        ->and($decoded['status'])->toBe('failed')
        ->and($decoded['errors'][0]['code'])->toBe('cli.policy_invalid_value');
})->with([
    'soap timeout below default connectTimeout' => 'soap.transfer.timeoutSeconds=5',
    'soap empty allowedSchemes' => 'soap.network.allowedSchemes=',
]);

it('preserves literal console formatting tags in --json output when decorated is true (B4)', function (): void {
    $dir = makeJsonTestDir();

    try {
        $doc = jsonArazzoDoc($dir, withOutputs: true);
        $tester = new CommandTester(makeJsonRunCommand(
            new Response(200, ['Content-Type' => 'application/json'], '{"id":7,"name":"<error>tag</error> <info>ok</info>"}'),
        ));

        $exit = $tester->execute(['file' => $doc, '--json' => true], ['decorated' => true]);
        $decoded = json_decode($tester->getDisplay(), true, 512, JSON_THROW_ON_ERROR);

        expect($exit)->toBe(Command::SUCCESS)
            ->and($decoded['outputs']['petName'])->toBe('<error>tag</error> <info>ok</info>')
            ->and($decoded['steps'][0]['outputs']['name'])->toBe('<error>tag</error> <info>ok</info>');
    } finally {
        cleanupJsonTestDir($dir);
    }
});
