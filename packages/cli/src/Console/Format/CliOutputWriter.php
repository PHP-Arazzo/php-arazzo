<?php

declare(strict_types=1);

namespace Alama\Arazzo\Cli\Console\Format;

use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Unified output coordinator across CLI commands: resolves `--format`/`--json`,
 * checks file overwrite guards, renders stdout, and writes `=file` report artifacts.
 *
 * @internal
 */
final readonly class CliOutputWriter
{
    public function __construct(
        private CliFormatterRegistry $formatters = new CliFormatterRegistry(),
        private OutputFormatResolver $formatResolver = new OutputFormatResolver(),
        private ReportFileWriter $fileWriter = new ReportFileWriter(),
    ) {}

    public function resolveAndGuard(InputInterface $input, string $defaultFormat = 'stylish'): FormatOptionResult
    {
        return $this->formatResolver->resolveAndGuard($input, $this->formatters->names(), $defaultFormat);
    }

    public function wantsJsonStdout(InputInterface $input): bool
    {
        return $this->formatResolver->wantsJsonStdout($input);
    }

    public function emit(OutputInterface $output, FormatOptionResult $formats, CliReport $report): void
    {
        $this->emitSingle($output, $formats->stdoutFormat, $report);

        $this->fileWriter->writeAll(
            $formats->files,
            fn (string $name): string => $this->formatters->get($name)->render($report, ansi: false),
        );
    }

    public function emitSingle(OutputInterface $output, string $formatName, CliReport $report): void
    {
        $formatter = $this->formatters->get($formatName);
        $rendered = $formatter->render($report, ansi: !$formatter->isRaw());
        $mode = $formatter->isRaw() ? OutputInterface::OUTPUT_RAW : OutputInterface::OUTPUT_NORMAL;

        $output->write($rendered, false, $mode);
    }
}
