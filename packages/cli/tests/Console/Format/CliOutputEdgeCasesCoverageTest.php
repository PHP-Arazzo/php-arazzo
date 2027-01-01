<?php

declare(strict_types=1);

use Alama\Arazzo\Arazzo;
use Alama\Arazzo\Cli\Config\CliConfigLoader;
use Alama\Arazzo\Cli\Console\Config\ValidateExecutor;
use Alama\Arazzo\Cli\Console\Config\ValidatePolicyResolver;
use Alama\Arazzo\Cli\Console\Format\CliFormatterRegistry;
use Alama\Arazzo\Cli\Console\Format\CliOutputFormatter;
use Alama\Arazzo\Cli\Console\Format\CliOutputWriter;
use Alama\Arazzo\Cli\Console\Format\CliReport;
use Alama\Arazzo\Cli\Console\Format\CliReportBody;
use Alama\Arazzo\Cli\Console\Format\CliReportFactory;
use Alama\Arazzo\Cli\Console\Format\CliReportItem;
use Alama\Arazzo\Cli\Console\Format\FormatOptionParser;
use Alama\Arazzo\Cli\Console\Format\FormatSpec;
use Alama\Arazzo\Cli\Console\Format\Formatter\GithubActionsCliFormatter;
use Alama\Arazzo\Cli\Console\Format\Formatter\JunitCliFormatter;
use Alama\Arazzo\Cli\Console\Format\Formatter\MarkdownCliFormatter;
use Alama\Arazzo\Cli\Console\Format\Formatter\SarifCliFormatter;
use Alama\Arazzo\Cli\Console\Format\Formatter\StylishCliFormatter;
use Alama\Arazzo\Cli\Console\Format\Formatter\TextCliFormatter;
use Alama\Arazzo\Cli\Console\Format\OutputFileGuard;
use Alama\Arazzo\Cli\Console\Format\ReportFileWriter;
use Alama\Arazzo\Cli\Exceptions\CliOutputException;
use Alama\Arazzo\Contracts\Spec\ArazzoDocument;
use Alama\Arazzo\Contracts\Spec\Components;
use Alama\Arazzo\Contracts\Spec\Info;
use Alama\Arazzo\Contracts\Validation\ValidationResult;
use Alama\Arazzo\Contracts\Validation\Warning;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputDefinition;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\ConsoleOutput;

function makeFmtEdgeDir(string $prefix = 'arazzo_fmt_edge_'): string
{
    $dir = sys_get_temp_dir().'/'.$prefix.bin2hex(random_bytes(5));
    mkdir($dir, 0o777, true);

    return $dir;
}

function cleanFmtEdgeDir(string $dir): void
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
        is_dir($path) ? cleanFmtEdgeDir($path) : @unlink($path);
    }

    @rmdir($dir);
}

it('covers ReportFileWriter, FormatOptionParser, OutputFileGuard, and ValidatePolicyResolver edge branches', function (): void {
    $dir = makeFmtEdgeDir();

    try {
        // ReportFileWriter skips null-file specs and throws cleanly on unwritable path
        $writer = new ReportFileWriter();
        $outFile = $dir.'/written.txt';
        $writer->writeAll([new FormatSpec('stylish', null), new FormatSpec('text', $outFile)], static fn (string $n): string => "rendered:{$n}");
        expect(file_get_contents($outFile))->toBe('rendered:text')
            ->and(fn () => $writer->write($dir.'/no-such-dir/fail.txt', 'data'))->toThrow(CliOutputException::class);

        // FormatOptionParser: wantsJsonStdout via --format json, empty format before =, tilde HOME expansion
        $def = new InputDefinition([
            new InputOption('format', 'f', InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY),
            new InputOption('json', null, InputOption::VALUE_NONE),
            new InputOption('config', 'c', InputOption::VALUE_REQUIRED),
            new InputOption('profile', null, InputOption::VALUE_REQUIRED),
            new InputOption('policy', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY),
            new InputOption('no-php-config', null, InputOption::VALUE_NONE),
        ]);

        $parser = new FormatOptionParser();
        expect($parser->wantsJsonStdout(new ArrayInput(['--format' => ['json']], $def)))->toBeTrue()
            ->and(fn () => $parser->parse(new ArrayInput(['--format' => ['=out.json']], $def), ['json', 'stylish']))->toThrow(CliOutputException::class)
            ->and(fn () => $parser->parse(new ArrayInput(['--format' => ['']], $def), ['json', 'stylish']))->toThrow(CliOutputException::class);

        $prevHome = getenv('HOME');
        putenv('HOME=/tmp/fakehome');
        $expanded = $parser->parse(new ArrayInput(['--format' => ['json=~/r.json']], $def), ['json', 'stylish']);
        expect($expanded->files[0]->file)->toBe('/tmp/fakehome/r.json');

        putenv('HOME=');
        $unexpanded = $parser->parse(new ArrayInput(['--format' => ['json=~/r.json']], $def), ['json', 'stylish']);
        expect($unexpanded->files[0]->file)->toBe('~/r.json');
        $prevHome !== false ? putenv("HOME={$prevHome}") : putenv('HOME');

        // OutputFileGuard: skips null-file spec, rejects null bytes, non-regular file (/dev/null), read-only file, non-realpath parent
        $guard = new OutputFileGuard();
        $emptyInput = new ArrayInput([], $def);
        $guard->assertSafe([new FormatSpec('stylish', null)], $emptyInput);

        expect(fn () => $guard->assertSafe([new FormatSpec('json', $dir."/bad\0.json")], $emptyInput))->toThrow(CliOutputException::class);
        if (file_exists('/dev/null')) {
            expect(fn () => $guard->assertSafe([new FormatSpec('json', '/dev/null')], $emptyInput))->toThrow(CliOutputException::class);
        }

        $readOnly = $dir.'/readonly.json';
        file_put_contents($readOnly, '{}');
        chmod($readOnly, 0o444);
        if (!is_writable($readOnly)) {
            expect(fn () => $guard->assertSafe([new FormatSpec('json', $readOnly)], $emptyInput))->toThrow(CliOutputException::class);
        }
        chmod($readOnly, 0o644);

        // ValidatePolicyResolver warning branches across ConsoleOutputInterface, plain, and raw stdout
        $prevCwd = getcwd() ?: '.';
        chdir($dir);
        file_put_contents($dir.'/arazzo.config.php', "<?php return [];\n");
        $resolver = new ValidatePolicyResolver(new CliConfigLoader());

        $rawInput = new ArrayInput(['--no-php-config' => true, '--json' => true], $def);
        $stylishInput = new ArrayInput(['--no-php-config' => true], $def);

        $resolver->resolve($rawInput, new ConsoleOutput());
        $plainOut = new BufferedOutput();
        $resolver->resolve($stylishInput, $plainOut);
        expect($plainOut->fetch())->toContain('Skipping PHP configuration file');
        $resolver->resolve($rawInput, new BufferedOutput());

        chdir($prevCwd);
    } finally {
        cleanFmtEdgeDir($dir);
    }
});

it('covers all unified formatter edge cases and ValidateExecutor emit failure handling', function (): void {
    // 1. Validate empty diagnostics, warnings, line numbers, source resolution failure label
    $minimalDoc = new ArazzoDocument('1.0.0', new Info('Test', null, null, '1.0'), [], [], new Components(), []);
    $emptyValidation = CliReportFactory::forValidation('empty.yaml', new ValidationResult(document: $minimalDoc, errors: [], warnings: []));
    $junit = new JunitCliFormatter();
    $gha = new GithubActionsCliFormatter();
    $sarif = new SarifCliFormatter();
    $md = new MarkdownCliFormatter();
    $txt = new TextCliFormatter();
    $stylish = new StylishCliFormatter();

    expect($junit->render($emptyValidation))->toContain('name="validation"')
        ->and($gha->render($emptyValidation))->toBe('')
        ->and(json_decode($sarif->render($emptyValidation), true, 512, JSON_THROW_ON_ERROR)['runs'][0]['results'])->toBe([])
        ->and($md->render($emptyValidation))->toContain('✔ Valid')
        ->and($txt->render($emptyValidation))->toStartWith('valid empty.yaml');

    $warnDoc = new ValidationResult(
        document: $minimalDoc,
        errors: [],
        warnings: [new Warning('doc.warn', 'Minor issue', '/info', line: 7)],
    );
    $warnReport = CliReportFactory::forValidation('warn.yaml', $warnDoc);
    expect($junit->render($warnReport))->toContain('<system-out>[warning] Minor issue (/info)</system-out>')
        ->and($gha->render($warnReport))->toContain('::warning file=warn.yaml,line=7,title=doc.warn::Minor issue')
        ->and($txt->render($warnReport))->toContain('[warning] [doc.warn] /info:7 - Minor issue')
        ->and($txt->isRaw())->toBeTrue()
        ->and($sarif->isRaw())->toBeTrue()
        ->and($md->isRaw())->toBeTrue()
        ->and(fn () => (new CliFormatterRegistry())->get('missing-format'))->toThrow(CliOutputException::class)
        ->and(json_decode($sarif->render($warnReport), true, 512, JSON_THROW_ON_ERROR)['runs'][0]['results'][0]['locations'][0]['physicalLocation']['region']['startLine'])->toBe(7);

    $srcFailReport = CliReportFactory::forValidationFailure('broken.yaml', 'validation.source_resolution_error', 'Fetch failed');
    $cfgFailReport = CliReportFactory::forValidationFailure('broken.yaml', 'cli.config_error', 'Bad config');
    expect($stylish->render($srcFailReport, false))->toBe("SOURCE RESOLUTION ERROR Fetch failed\n")
        ->and($stylish->render($cfgFailReport, false))->toBe("CONFIG ERROR Bad config\n");

    // 2. Run reports: empty items failed workflow, single-item run step, error without path, markdown failures with empty items
    $emptyFailedRun = new CliReport(CliReport::COMMAND_RUN, 'flow.yaml', 'wfEmpty', 'failed');
    expect($junit->render($emptyFailedRun))->toContain("Workflow 'wfEmpty' finished with status 'failed'.")
        ->and($md->render($emptyFailedRun))->toContain('## Workflow `wfEmpty` — ✘ failed');

    $errNoPath = new CliReport(
        CliReport::COMMAND_RUN,
        'flow.yaml',
        'wfErr',
        'failed',
        new CliReportBody(
            items: [CliReportItem::diagnostic('exec.boom', CliReportItem::SEVERITY_ERROR, 'Crash')],
            failureHeadline: 'Summary headline',
        ),
    );
    expect($junit->render($errNoPath))->toContain('<failure type="exec.boom" message="Crash">Crash</failure>')
        ->and($stylish->render($errNoPath, false))->toContain("Summary headline\nErrors:\n  [exec.boom] Crash")
        ->and($md->render(new CliReport(CliReport::COMMAND_RUN, 'flow.yaml', 'wf', 'failed', new CliReportBody(failureHeadline: 'Top fail'))))
        ->toContain('## Workflow `wf` — ✘ failed')
        ->and($txt->render(new CliReport(CliReport::COMMAND_RUN, 'flow.yaml', 'wf', 'succeeded', new CliReportBody(items: [CliReportItem::step('s1', true)]))))
        ->toContain('[ok] [s1]');

    // 3. ValidateExecutor catching CliOutputException thrown during emit()
    $dir = makeFmtEdgeDir('arazzo_val_emit_');
    try {
        $doc = $dir.'/ok.yaml';
        file_put_contents($doc, "arazzo: \"1.0.0\"\ninfo: { title: T, version: \"1.0\" }\nsourceDescriptions:\n  - { name: api, url: https://example.com/o.yaml, type: openapi }\nworkflows:\n  - workflowId: wf\n    steps:\n      - stepId: s1\n        operationId: api.op\n");

        $throwingStylish = new class() implements CliOutputFormatter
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
                    return 'FORMAT ERROR '.$report->body->failureHeadline."\n";
                }

                throw CliOutputException::unwritableOutputFile('/tmp/boom', 'simulated disk failure');
            }
        };

        $executor = new ValidateExecutor(
            outputWriter: new CliOutputWriter(new CliFormatterRegistry([$throwingStylish])),
        );
        $def = new InputDefinition([
            new InputArgument('file', InputArgument::REQUIRED),
            new InputOption('config', 'c', InputOption::VALUE_REQUIRED),
            new InputOption('profile', null, InputOption::VALUE_REQUIRED),
            new InputOption('policy', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY),
            new InputOption('no-php-config', null, InputOption::VALUE_NONE),
            new InputOption('format', 'f', InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY),
            new InputOption('json', null, InputOption::VALUE_NONE),
            new InputOption('resolve-sources', null, InputOption::VALUE_NONE),
        ]);
        $out = new BufferedOutput();
        $exit = $executor->execute(new ArrayInput(['file' => $doc], $def), $out, Arazzo::make());
        $output = $out->fetch();
        expect($exit)->toBe(Command::INVALID)
            ->and($output)->toContain('FORMAT ERROR')
            ->and($output)->toContain('simulated disk failure');
    } finally {
        cleanFmtEdgeDir($dir);
    }
});
