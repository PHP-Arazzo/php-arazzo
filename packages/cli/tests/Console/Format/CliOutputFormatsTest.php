<?php

declare(strict_types=1);

use Alama\Arazzo\Arazzo;
use Alama\Arazzo\Cli\Console\Command\RunCommand;
use Alama\Arazzo\Cli\Console\Command\ValidateCommand;
use Alama\Arazzo\Cli\Console\Run\Formatter\RunFormatterInterface;
use Alama\Arazzo\Cli\Console\Run\Formatter\RunFormatterRegistry;
use Alama\Arazzo\Cli\Console\Validate\Formatter\ValidationFormatterInterface;
use Alama\Arazzo\Cli\Console\Validate\Formatter\ValidationFormatterRegistry;
use Alama\Arazzo\Cli\Console\Validate\Formatter\ValidationReportContext;
use Alama\Arazzo\Contracts\Composition\TransportContext;
use Alama\Arazzo\Runner\Data\WorkflowExecutionResult;
use GuzzleHttp\Psr7\HttpFactory;
use GuzzleHttp\Psr7\Response;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

function makeFormatTempDir(string $prefix = 'arazzo_fmt_'): string
{
    $dir = sys_get_temp_dir().'/'.$prefix.bin2hex(random_bytes(5));
    mkdir($dir, 0o777, true);

    return $dir;
}

function cleanFormatTempDir(string $dir): void
{
    if (!is_dir($dir)) {
        return;
    }

    foreach (scandir($dir) ?: [] as $entry) {
        if ($entry === '.' || $entry === '..') {
            continue;
        }
        $path = $dir.DIRECTORY_SEPARATOR.$entry;
        is_dir($path) || is_link($path) && is_dir($path) ? cleanFormatTempDir($path) : @unlink($path);
    }

    @rmdir($dir);
}

it('rejects unknown formats, conflicting stdout formats, duplicate files, and input/config overwrites with exit code 2', function (): void {
    $dir = makeFormatTempDir();
    $doc = $dir.'/workflow.arazzo.yaml';
    $inputsFile = $dir.'/inputs.json';
    $cfgFile = $dir.'/custom-config.yaml';
    $reportA = $dir.'/report-a.json';
    $reportAlias = $dir.'/./report-a.json';

    file_put_contents($doc, <<<'YAML'
        arazzo: "1.0.0"
        info: { title: Guard Test, version: "1.0" }
        sourceDescriptions:
          - { name: api, url: https://example.com/openapi.yaml, type: openapi }
        workflows:
          - workflowId: main
            steps:
              - stepId: s1
                operationId: api.op
        YAML);
    file_put_contents($inputsFile, '{"id": 1}');
    file_put_contents($cfgFile, "execution:\n  maxSteps: 10\n");

    $previousCwd = getcwd() ?: '.';

    try {
        chdir($dir);
        $valTester = new CommandTester(new ValidateCommand());
        $runTester = new CommandTester(new RunCommand());

        // Unknown format
        expect($valTester->execute(['file' => $doc, '--format' => ['xml']]))->toBe(Command::INVALID)
            ->and($valTester->getDisplay())->toContain("Unknown output format 'xml'");

        // Empty =file target
        expect($valTester->execute(['file' => $doc, '--format' => ['json=']]))->toBe(Command::INVALID)
            ->and($valTester->getDisplay())->toContain('Invalid --format specification');

        // Conflicting stdout formats (--format stylish --json)
        expect($valTester->execute(['file' => $doc, '--format' => ['stylish'], '--json' => true]))->toBe(Command::INVALID)
            ->and($valTester->getDisplay())->toContain('Conflicting stdout formats');

        // Conflicting --json emitted as JSON on RunCommand
        expect($runTester->execute(['file' => $doc, '--format' => ['markdown'], '--json' => true]))->toBe(Command::INVALID);
        $conflictJson = json_decode($runTester->getDisplay(), true, 512, JSON_THROW_ON_ERROR);
        expect($conflictJson['status'])->toBe('failed')
            ->and($conflictJson['errors'][0]['code'])->toBe('cli.conflicting_formats');

        // Refuse to overwrite input document (contents remain untouched)
        $originalDoc = file_get_contents($doc);
        expect($valTester->execute(['file' => $doc, '--format' => ['json='.$doc]]))->toBe(Command::INVALID)
            ->and($valTester->getDisplay())->toContain('Refusing to overwrite input document')
            ->and(file_get_contents($doc))->toBe($originalDoc);

        // Refuse to overwrite --input @file and explicit --config file
        expect($runTester->execute([
            'file' => $doc,
            '--input' => '@'.$inputsFile,
            '--format' => ['json='.$inputsFile],
        ]))->toBe(Command::INVALID)
            ->and($runTester->getDisplay())->toContain('Refusing to overwrite inputs file');

        expect($valTester->execute([
            'file' => $doc,
            '--config' => $cfgFile,
            '--format' => ['json='.$cfgFile],
        ]))->toBe(Command::INVALID)
            ->and($valTester->getDisplay())->toContain('Refusing to overwrite configuration file');

        // Refuse to write onto any CWD auto-discovery config name (even if not created yet)
        expect($valTester->execute([
            'file' => $doc,
            '--format' => ['json=.arazzo.yaml'],
        ]))->toBe(Command::INVALID)
            ->and($valTester->getDisplay())->toContain('Refusing to overwrite configuration file');

        // Reject duplicate destination file across canonical path alias
        expect($valTester->execute([
            'file' => $doc,
            '--format' => ['json='.$reportA, 'sarif='.$reportAlias],
        ]))->toBe(Command::INVALID)
            ->and($valTester->getDisplay())->toContain('more than one formatter');

        // Reject directory and missing parent directory cleanly without PHP warnings
        expect($valTester->execute([
            'file' => $doc,
            '--format' => ['json='.$dir],
        ]))->toBe(Command::INVALID)
            ->and($valTester->getDisplay())->toContain('directory');

        expect($valTester->execute([
            'file' => $doc,
            '--format' => ['json='.$dir.'/missing-dir/report.json'],
        ]))->toBe(Command::INVALID)
            ->and($valTester->getDisplay())->toContain('parent directory');
    } finally {
        chdir($previousCwd);
        cleanFormatTempDir($dir);
    }
});

it('renders validate stdout format plus multiple CI report files in a single pass', function (): void {
    $dir = makeFormatTempDir('arazzo_val_fmts_');
    $brokenDoc = $dir.'/broken.arazzo.yaml';
    $validDoc = $dir.'/valid.arazzo.yaml';

    file_put_contents($brokenDoc, <<<'YAML'
        arazzo: "1.0.0"
        info: { title: Broken Validation, version: "1.0" }
        unknownField: true
        sourceDescriptions:
          - { name: api, url: https://example.com/openapi.yaml, type: openapi }
        workflows:
          - workflowId: wf
            steps:
              - stepId: s1
                operationId: api.op
                requestBody:
                  contentType: application/json
                  payload: {}
                  replacements:
                    - { target: "/a", value: "1" }
                    - { target: "/a", value: "2" }
                successCriteria:
                  - condition: "$statusCode == 200"
        YAML);

    file_put_contents($validDoc, <<<'YAML'
        arazzo: "1.0.0"
        info: { title: Clean Doc, version: "1.0" }
        sourceDescriptions:
          - { name: api, url: https://example.com/openapi.yaml, type: openapi }
        workflows:
          - workflowId: wf
            steps:
              - stepId: s1
                operationId: api.op
        YAML);

    try {
        $tester = new CommandTester(new ValidateCommand());

        // Broken doc: github-actions on stdout + 6 report files on disk
        $exit = $tester->execute([
            'file' => $brokenDoc,
            '--policy' => ['validation.strict=false'],
            '--format' => [
                'github-actions',
                'json='.$dir.'/val.json',
                'junit='.$dir.'/val.xml',
                'sarif='.$dir.'/val.sarif',
                'markdown='.$dir.'/val.md',
                'text='.$dir.'/val.txt',
                'stylish='.$dir.'/val.log',
            ],
        ]);

        expect($exit)->toBe(Command::FAILURE);

        $ghaOut = $tester->getDisplay();
        expect($ghaOut)->toContain('::error file=')
            ->and($ghaOut)->toContain('::warning file=')
            ->and($ghaOut)->toContain('step.request_body_replacements_duplicate_target')
            ->and($ghaOut)->toContain('doc.unknown_field');

        $json = json_decode((string) file_get_contents($dir.'/val.json'), true, 512, JSON_THROW_ON_ERROR);
        expect($json['valid'])->toBeFalse()
            ->and($json['errors'])->toHaveCount(1)
            ->and($json['warnings'])->toHaveCount(1);

        $sarif = json_decode((string) file_get_contents($dir.'/val.sarif'), true, 512, JSON_THROW_ON_ERROR);
        expect($sarif['version'])->toBe('2.1.0')
            ->and($sarif['runs'][0]['tool']['driver']['name'])->toBe('php-arazzo')
            ->and($sarif['runs'][0]['results'])->toHaveCount(2);

        $xml = simplexml_load_string((string) file_get_contents($dir.'/val.xml'));
        expect($xml)->not->toBeFalse()
            ->and((int) $xml->testsuite['failures'])->toBe(1)
            ->and((int) $xml->testsuite['tests'])->toBe(2);

        $md = (string) file_get_contents($dir.'/val.md');
        expect($md)->toContain('✘ Invalid')
            ->and($md)->toContain('| error | `step.request_body_replacements_duplicate_target`')
            ->and($md)->toContain('| warning | `doc.unknown_field`');

        $txt = (string) file_get_contents($dir.'/val.txt');
        expect($txt)->toStartWith('invalid ')
            ->and($txt)->toContain('1 error(s), 1 warning(s)');

        $log = (string) file_get_contents($dir.'/val.log');
        expect($log)->toStartWith('✘ invalid ')
            ->and($log)->not->toContain('<error>');

        // Valid doc: JSON on stdout + passing JUnit testcase on disk
        $cleanExit = $tester->execute([
            'file' => $validDoc,
            '--json' => true,
            '--format' => ['junit='.$dir.'/clean.xml'],
        ]);
        expect($cleanExit)->toBe(Command::SUCCESS);

        $cleanJson = json_decode($tester->getDisplay(), true, 512, JSON_THROW_ON_ERROR);
        expect($cleanJson['valid'])->toBeTrue();

        $cleanXml = simplexml_load_string((string) file_get_contents($dir.'/clean.xml'));
        expect($cleanXml)->not->toBeFalse()
            ->and((int) $cleanXml->testsuite['failures'])->toBe(0)
            ->and((int) $cleanXml->testsuite['tests'])->toBe(1);

        // Unparseable document with --json emits structured JSON error and exits 1
        $badSyntax = $dir.'/bad-syntax.arazzo.yaml';
        file_put_contents($badSyntax, "arazzo: [\n");
        expect($tester->execute(['file' => $badSyntax, '--json' => true]))->toBe(Command::FAILURE);
        $syntaxJson = json_decode($tester->getDisplay(), true, 512, JSON_THROW_ON_ERROR);
        expect($syntaxJson['valid'])->toBeFalse()
            ->and($syntaxJson['errors'][0]['code'])->toBe('validation.parse_error');
    } finally {
        cleanFormatTempDir($dir);
    }
});

it('renders multi-format run reports on stdout and files for both success and preflight failures', function (): void {
    $dir = makeFormatTempDir('arazzo_run_fmts_');
    $doc = $dir.'/flow.arazzo.yaml';
    $openapi = $dir.'/openapi.json';

    file_put_contents($openapi, json_encode([
        'openapi' => '3.0.3',
        'info' => ['title' => 'Ping API', 'version' => '1.0'],
        'servers' => [['url' => 'https://198.51.100.1']],
        'paths' => [
            '/ping' => [
                'get' => [
                    'operationId' => 'ping',
                    'responses' => ['200' => ['description' => 'ok']],
                ],
            ],
        ],
    ], JSON_THROW_ON_ERROR));

    file_put_contents($doc, <<<'YAML'
        arazzo: "1.1.0"
        info: { title: Run Formats Flow, version: "1.0" }
        sourceDescriptions:
          - { name: api, url: openapi.json, type: openapi }
        workflows:
          - workflowId: pingFlow
            steps:
              - stepId: doPing
                operationId: "$sourceDescriptions.api.ping"
                successCriteria:
                  - condition: "$statusCode == 200"
                outputs:
                  ok: "$response.body#/ok"
            outputs:
              ok: "$steps.doPing.outputs.ok"
        YAML);

    $client = new class() implements ClientInterface
    {
        public function sendRequest(RequestInterface $request): ResponseInterface
        {
            return new Response(200, ['Content-Type' => 'application/json'], '{"ok": true}');
        }
    };

    try {
        $tester = new CommandTester(new RunCommand(
            arazzo: Arazzo::make()->withTransport(TransportContext::fromPsrClient($client, new HttpFactory())),
        ));

        // 1. Success: JSON stdout + stylish log + JUnit XML + Markdown summary
        $okExit = $tester->execute([
            'file' => $doc,
            '--json' => true,
            '--policy' => ['http.transfer.allowUnsafeClient=true'],
            '--format' => [
                'stylish='.$dir.'/run.log',
                'junit='.$dir.'/run.xml',
                'markdown='.$dir.'/run.md',
            ],
        ]);

        expect($okExit)->toBe(Command::SUCCESS);
        $json = json_decode($tester->getDisplay(), true, 512, JSON_THROW_ON_ERROR);
        expect($json['workflowId'])->toBe('pingFlow')
            ->and($json['status'])->toBe('succeeded')
            ->and($json['outputs']['ok'])->toBeTrue();

        expect((string) file_get_contents($dir.'/run.log'))
            ->toContain('workflow pingFlow: succeeded')
            ->toContain('✔ doPing')
            ->and((string) file_get_contents($dir.'/run.log'))->not->toContain('<info>');

        $junit = simplexml_load_string((string) file_get_contents($dir.'/run.xml'));
        expect($junit)->not->toBeFalse()
            ->and((int) $junit->testsuite['tests'])->toBe(1)
            ->and((int) $junit->testsuite['failures'])->toBe(0)
            ->and((string) $junit->testsuite->testcase['name'])->toBe('doPing');

        expect((string) file_get_contents($dir.'/run.md'))
            ->toContain('## Workflow `pingFlow` — ✔ succeeded')
            ->toContain('| `doPing` | standard | ✔ passed | - |');

        // 2. Failure: preflight failure with junit stdout + markdown file
        file_put_contents($doc, str_replace('api.ping', 'api.missingOp', (string) file_get_contents($doc)));
        $failExit = $tester->execute([
            'file' => $doc,
            '--profile' => 'ci',
            '--format' => ['junit', 'markdown='.$dir.'/fail.md'],
        ]);

        expect($failExit)->toBe(Command::INVALID);

        $failJunit = simplexml_load_string($tester->getDisplay());
        expect($failJunit)->not->toBeFalse()
            ->and((int) $failJunit->testsuite['failures'])->toBeGreaterThan(0);

        expect((string) file_get_contents($dir.'/fail.md'))
            ->toContain('## Workflow `pingFlow` — ✘ failed')
            ->toContain('preflight.operation_unresolvable');
    } finally {
        cleanFormatTempDir($dir);
    }
});

it('allows extending RunFormatterRegistry and ValidationFormatterRegistry via constructor injection', function (): void {
    $customRun = new class() implements RunFormatterInterface
    {
        public function name(): string
        {
            return 'custom-run';
        }

        public function isRaw(): bool
        {
            return true;
        }

        public function renderResult(WorkflowExecutionResult $result, bool $isParallel = false, bool $ansi = false): string
        {
            return 'run:'.$result->workflowId;
        }

        public function renderErrors(string $workflowId, array $errors): string
        {
            return 'err:'.$workflowId.':'.count($errors);
        }
    };

    $customValidate = new class() implements ValidationFormatterInterface
    {
        public function name(): string
        {
            return 'custom-val';
        }

        public function isRaw(): bool
        {
            return true;
        }

        public function render(ValidationReportContext $context): string
        {
            return 'val:'.$context->sourceFile;
        }
    };

    $runRegistry = new RunFormatterRegistry([$customRun]);
    $valRegistry = new ValidationFormatterRegistry([$customValidate]);

    expect($runRegistry->names())->toBe(['custom-run'])
        ->and($runRegistry->get('custom-run')->renderErrors('wf1', [['code' => 'c', 'message' => 'm', 'path' => '']]))->toBe('err:wf1:1')
        ->and($valRegistry->names())->toBe(['custom-val'])
        ->and($valRegistry->get('custom-val')->name())->toBe('custom-val');
});
