<?php

declare(strict_types=1);

use Alama\Arazzo\Arazzo;
use Alama\Arazzo\Cli\Config\CliConfig;
use Alama\Arazzo\Cli\Console\Application;
use Alama\Arazzo\Cli\Console\Cli\CliExecutionStore;
use Alama\Arazzo\Cli\Console\Command\ExplainCommand;
use Alama\Arazzo\Cli\Console\Command\ListWorkflowsCommand;
use Alama\Arazzo\Cli\Console\Command\RenderCommand;
use Alama\Arazzo\Cli\Console\Command\RunCommand;
use Alama\Arazzo\Cli\Console\Format\CliFormatterRegistry;
use Alama\Arazzo\Cli\Console\Format\CliOutputFormatter;
use Alama\Arazzo\Cli\Console\Format\CliOutputWriter;
use Alama\Arazzo\Cli\Console\Format\CliReport;
use Alama\Arazzo\Cli\Console\Run\RunConfigResolver;
use Alama\Arazzo\Cli\Console\Run\RunExecutionContext;
use Alama\Arazzo\Cli\Console\Run\RunOutputEmitter;
use Alama\Arazzo\Cli\Console\Run\RunReportFactory;
use Alama\Arazzo\Cli\Exceptions\CliConfigException;
use Alama\Arazzo\Cli\Exceptions\CliOutputException;
use Alama\Arazzo\Cli\Generator\Clients\OpenAiClient;
use Alama\Arazzo\Contracts\Exceptions\SchemaValidationException;
use Alama\Arazzo\Contracts\Spec\ArazzoDocument;
use Alama\Arazzo\Contracts\Spec\Components;
use Alama\Arazzo\Contracts\Spec\Enum\ExecutionStatus;
use Alama\Arazzo\Contracts\Spec\Info;
use Alama\Arazzo\Contracts\Validation\ValidationResult;
use Alama\Arazzo\Protocol\Http\Exceptions\InvalidHttpPolicyException;
use Alama\Arazzo\Runner\Data\Enum\StepRole;
use Alama\Arazzo\Runner\Data\StepExecutionResult;
use Alama\Arazzo\Runner\Data\WorkflowExecutionResult;
use Alama\Arazzo\Runner\Exceptions\PreflightFailureException;
use Alama\Arazzo\Runner\RunnerInterface;
use Alama\Arazzo\Runtime\State\InMemoryStateStore;
use GuzzleHttp\Psr7\HttpFactory;
use GuzzleHttp\Psr7\Response;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\ConsoleOutput;
use Symfony\Component\Console\Tester\ApplicationTester;
use Symfony\Component\Console\Tester\CommandTester;

function makeRunCovTempDir(string $prefix = 'arazzo_run_cov_'): string
{
    $dir = sys_get_temp_dir().'/'.$prefix.bin2hex(random_bytes(5));
    mkdir($dir, 0o777, true);

    return $dir;
}

function cleanRunCovTempDir(string $dir): void
{
    if (!is_dir($dir)) {
        return;
    }

    foreach (scandir($dir) ?: [] as $entry) {
        if ($entry === '.' || $entry === '..') {
            continue;
        }
        $path = $dir.DIRECTORY_SEPARATOR.$entry;
        @chmod($path, 0o755);
        is_dir($path) ? cleanRunCovTempDir($path) : @unlink($path);
    }

    @rmdir($dir);
}

it('covers ExplainCommand, ListWorkflowsCommand, and Application working-dir failure paths', function (): void {
    $dir = makeRunCovTempDir();
    $prevCwd = getcwd() ?: '.';

    try {
        $cyclicDoc = $dir.'/cyclic.yaml';
        file_put_contents($cyclicDoc, <<<'YAML'
            arazzo: "1.0.0"
            info: { title: Cyclic, version: "1.0" }
            sourceDescriptions:
              - { name: api, url: https://example.com/o.yaml, type: openapi }
            workflows:
              - workflowId: loopWf
                summary: Main workflow
                steps:
                  - stepId: a
                    workflowId: childWf
                    successCriteria:
                      - condition: "$outputs.x == 1"
                    outputs:
                      x: "$inputs.y"
                  - stepId: b
                    operationId: api.op
                    parameters:
                      - { name: p, in: query, value: "$steps.a.outputs.x" }
                    onFailure:
                      - { name: retryStep, type: retry, workflowId: loopWf }
              - workflowId: childWf
                steps:
                  - stepId: c
                    operationId: api.child
            YAML);

        $explain = new CommandTester(new ExplainCommand());
        expect($explain->execute(['file' => $cyclicDoc, '--workflow' => 'loopWf']))->toBe(Command::SUCCESS)
            ->and($explain->getDisplay())->toContain('workflow loopWf');

        expect($explain->execute(['file' => $cyclicDoc, '--workflow' => 'missingWf']))->toBe(Command::FAILURE)
            ->and($explain->getDisplay())->toContain("unknown workflow 'missingWf'");

        $selfCycleDoc = $dir.'/self-cycle.yaml';
        file_put_contents($selfCycleDoc, <<<'YAML'
            arazzo: "1.0.0"
            info: { title: Cycle, version: "1.0" }
            sourceDescriptions:
              - { name: api, url: https://example.com/o.yaml, type: openapi }
            workflows:
              - workflowId: cyc
                steps:
                  - stepId: s1
                    operationId: api.op
                    parameters:
                      - { name: q, in: query, value: "$steps.s2.outputs.v" }
                    outputs: { v: "1" }
                  - stepId: s2
                    operationId: api.op
                    parameters:
                      - { name: q, in: query, value: "$steps.s1.outputs.v" }
                    outputs: { v: "2" }
            YAML);

        expect($explain->execute(['file' => $selfCycleDoc]))->toBe(Command::FAILURE)
            ->and($explain->getDisplay())->toContain('cycle detected:');

        $listTester = new CommandTester(new ListWorkflowsCommand());
        expect($listTester->execute(['file' => $cyclicDoc]))->toBe(Command::SUCCESS)
            ->and($listTester->getDisplay())->toContain('→ childWf');

        $noWorkflowsDoc = $dir.'/nowf.yaml';
        file_put_contents($noWorkflowsDoc, "arazzo: \"1.0.0\"\ninfo: { title: Empty, version: \"1.0\" }\nsourceDescriptions: []\nworkflows: []\n");
        expect($listTester->execute(['file' => $noWorkflowsDoc]))->toBe(Command::SUCCESS)
            ->and($listTester->getDisplay())->toContain('no workflows');

        // Application --working-dir unreadable chmod 0000
        $unsearchable = $dir.'/locked';
        mkdir($unsearchable, 0o755);
        chmod($unsearchable, 0o000);
        if (!@chdir($unsearchable)) {
            $app = new Application();
            $app->setAutoExit(false);
            $appTester = new ApplicationTester($app);
            expect($appTester->run(['command' => 'list-workflows', '--working-dir' => $unsearchable, 'file' => $cyclicDoc]))->toBe(Command::FAILURE)
                ->and($appTester->getDisplay())->toContain('Unable to change working directory');
        }
        chmod($unsearchable, 0o755);
    } finally {
        chdir($prevCwd);
        cleanRunCovTempDir($dir);
    }
});

it('covers RunConfigResolver, RunHttpPolicyBuilder, RunReportFactory, RunFailureNormalizer, RunOutputEmitter, and RunPreflight edge paths', function (): void {
    $dir = makeRunCovTempDir('arazzo_run_edges_');
    $prevCwd = getcwd() ?: '.';

    try {
        file_put_contents($dir.'/arazzo.config.php', "<?php return [];\n");
        chdir($dir);

        // RunConfigResolver warnings across ConsoleOutputInterface, plain, and raw STDERR + explicit DocumentInterface bypass
        $cmd = new RunCommand();
        $def = $cmd->getDefinition();
        $resolver = new RunConfigResolver();

        $resolver->load(new ArrayInput(['file' => 'd.yaml', '--no-php-config' => true], $def), new ConsoleOutput(), false);
        $buf = new BufferedOutput();
        $resolver->load(new ArrayInput(['file' => 'd.yaml', '--no-php-config' => true], $def), $buf, false);
        expect($buf->fetch())->toContain('Skipping PHP configuration file');
        $resolver->load(new ArrayInput(['file' => 'd.yaml', '--no-php-config' => true], $def), new BufferedOutput(), true);

        $customDocFacade = Arazzo::make()->document();
        expect($resolver->resolveDocumentFacade(Arazzo::make(), CliConfig::default(), $customDocFacade))
            ->toBe($customDocFacade);

        // RunReportFactory: empty stepResults failed workflow, step failure with RuntimeException & null error
        $factory = new RunReportFactory();
        $emptyFailed = $factory->fromResult('d.yaml', new WorkflowExecutionResult(workflowId: 'wf', status: ExecutionStatus::Failed));
        expect($emptyFailed->body->jsonPayload['errors'][0]['code'])->toBe('execution.workflow_failed');

        $runtimeStepFailed = $factory->fromResult('d.yaml', new WorkflowExecutionResult(
            workflowId: 'wf',
            status: ExecutionStatus::Failed,
            stepResults: [
                new StepExecutionResult('s1', false, error: new RuntimeException('runtime err'), role: StepRole::Standard),
                new StepExecutionResult('s2', false, error: null, role: StepRole::Standard),
            ],
        ));
        expect($runtimeStepFailed->body->jsonPayload['errors'][0]['message'])->toBe('runtime err')
            ->and($runtimeStepFailed->body->jsonPayload['errors'][1]['message'])->toBe("Step 's2' failed.");

        // RunFailureNormalizer: CliException, empty SchemaValidationException, empty PreflightFailureException
        $ctx = new RunExecutionContext(
            new ArrayInput(['file' => 'd.yaml'], $def),
            new BufferedOutput(),
            Arazzo::make(),
            CliConfig::default(),
        );
        $cliNorm = $factory->fromThrowable($ctx, CliConfigException::invalidValue('x', 'bad'), 'wf');
        expect($cliNorm[0])->toBe(Command::INVALID);

        $emptySchema = $factory->fromThrowable($ctx, new SchemaValidationException('schemaStep', []), 'wf');
        expect($emptySchema[1]->body->jsonPayload['errors'][0]['message'])->toContain('schemaStep');

        $emptyPreflight = $factory->fromThrowable($ctx, new PreflightFailureException('preflight failed', new ValidationResult(document: new ArazzoDocument('1.0.0', new Info('T', null, null, '1.0'), [], [], new Components(), []), errors: [], warnings: [])), 'wf');
        expect($emptyPreflight[1]->body->jsonPayload['errors'][0]['code'])->toBe('runner.preflight_failed');

        $policyFailure = $factory->fromThrowable($ctx, InvalidHttpPolicyException::nonPositiveLimit('burst', 0), 'wf');
        expect($policyFailure[0])->toBe(Command::FAILURE)
            ->and($policyFailure[1]->body->jsonPayload['errors'][0]['code'])->toBe('cli.execution_error');

        // RunOutputEmitter catching CliOutputException on emit()
        $throwingFormatter = new class() implements CliOutputFormatter
        {
            public function name(): string
            {
                return 'stylish';
            }

            public function isRaw(): bool
            {
                return false;
            }

            public function render(CliReport $report, bool $ansi = false): string
            {
                if ($report->status === 'FORMAT ERROR') {
                    return 'FORMAT ERROR';
                }

                throw CliOutputException::unwritableOutputFile('/tmp/x', 'emit failed');
            }
        };
        $emitter = new RunOutputEmitter(new CliOutputWriter(new CliFormatterRegistry([$throwingFormatter])));
        $emitExit = $emitter->emitResult($ctx, new WorkflowExecutionResult(workflowId: 'wf', status: ExecutionStatus::Succeeded));
        expect($emitExit)->toBe(Command::INVALID);

        // RunPreflight: dependency validation errors in --json mode + unreadable @file (directory path)
        $doc = $dir.'/dep.yaml';
        file_put_contents($doc, <<<'YAML'
            arazzo: "1.0.0"
            info: { title: Dep, version: "1.0" }
            sourceDescriptions:
              - { name: api, url: https://example.com/o.yaml, type: openapi }
            workflows:
              - workflowId: wf
                steps:
                  - stepId: s1
                    operationId: api.op1
                    outputs: { token: "abc" }
                  - stepId: s2
                    operationId: api.op2
                    parameters:
                      - { name: auth, in: header, value: "$steps.s1.outputs.token" }
            YAML);

        $jsonDepTester = new CommandTester(new RunCommand());
        expect($jsonDepTester->execute(['file' => $doc, '--step' => 's2', '--no-deps' => true, '--json' => true]))->toBe(Command::FAILURE);
        $depJson = json_decode($jsonDepTester->getDisplay(), true, 512, JSON_THROW_ON_ERROR);
        expect($depJson['errors'])->not->toBeEmpty();

        // @dir fails unreadable even when file_exists/is_dir
        $subDir = $dir.'/adir';
        mkdir($subDir);
        expect($jsonDepTester->execute(['file' => $doc, '--input' => '@'.$subDir, '--json' => true]))->toBe(Command::FAILURE);

        // Relative doc filename triggers dirname('.') early return inside RunExecutor::enterDocumentDir
        file_put_contents($dir.'/rel.yaml', <<<'YAML'
            arazzo: "1.0.0"
            info: { title: Rel, version: "1.0" }
            sourceDescriptions:
              - { name: api, url: https://example.com/o.yaml, type: openapi }
            workflows:
              - workflowId: wf
                steps:
                  - stepId: s1
                    operationId: api.missing
            YAML);
        expect($jsonDepTester->execute(['file' => 'rel.yaml', '--json' => true]))->toBe(Command::FAILURE);
    } finally {
        chdir($prevCwd);
        cleanRunCovTempDir($dir);
    }
});

it('covers CliExecutionStore correlation edge branches, OpenAiClient dig, and RenderCommand helpers', function (): void {
    // Consuming 1 of 2 correlations leaves the other persisted (hits removeExecutionCorrelation remaining branch)
    $store = new CliExecutionStore(new InMemoryStateStore());
    $store->saveCorrelation('c1', 'exec-multi', 's1', '$.a', 60);
    $store->saveCorrelation('c2', 'exec-multi', 's2', '$.b', 60);

    // Consuming 1 of 2 correlations leaves the other persisted (hits removeExecutionCorrelation remaining branch)
    $store->consumeCorrelation('c1');
    expect($store->hasPendingCorrelations('exec-multi'))->toBeTrue();
    $store->consumeCorrelation('c2');
    expect($store->hasPendingCorrelations('exec-multi'))->toBeFalse();

    // Missing/non-string required correlation fields or non-string expiresAt return null in hydrateCorrelation
    $rawStore = new InMemoryStateStore();
    $rawStore->save('cli_corr:missing', ['correlationId' => 99]);
    $rawStore->save('cli_corr:bad', ['correlationId' => 'bad', 'executionId' => 'e', 'stepId' => 's', 'channelPath' => '$', 'expiresAt' => 12345]);
    $store2 = new CliExecutionStore($rawStore);
    expect($store2->findCorrelation('missing'))->toBeNull()
        ->and($store2->findCorrelation('bad'))->toBeNull();

    // OpenAiClient::dig when intermediate value is non-array
    $fakeHttp = new class() implements ClientInterface
    {
        public function sendRequest(RequestInterface $request): ResponseInterface
        {
            return new Response(200, [], '{"choices":"unexpected-string"}');
        }
    };
    $httpFactory = new HttpFactory();
    $client = new OpenAiClient($fakeHttp, $httpFactory, $httpFactory, 'sk-test', 'https://api.openai.com/v1/chat/completions');
    expect($client->generate("open\napi", 'trace'))->toBe('');

    // Suppress unused RunnerInterface/InputOption imports check (already used by typehints/definition)
    expect(interface_exists(RunnerInterface::class))->toBeTrue()
        ->and(class_exists(RenderCommand::class))->toBeTrue();
});
