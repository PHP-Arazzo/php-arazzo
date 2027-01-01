<?php

declare(strict_types=1);

namespace Alama\Arazzo\Cli\Console\Config;

use Alama\Arazzo\Cli\Console\Format\FormatOptionParser;
use Alama\Arazzo\Cli\Console\Format\FormatOptionResult;
use Alama\Arazzo\Cli\Console\Format\OutputFileGuard;
use Alama\Arazzo\Cli\Console\Format\ReportFileWriter;
use Alama\Arazzo\Cli\Console\Validate\Formatter\JsonValidationFormatter;
use Alama\Arazzo\Cli\Console\Validate\Formatter\ValidationFormatterRegistry;
use Alama\Arazzo\Cli\Console\Validate\Formatter\ValidationReportContext;
use Alama\Arazzo\Contracts\Validation\ValidationResult;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Coordinates option parsing, file overwrite guards, stdout rendering, and
 * report artifact writing for `arazzo validate`.
 *
 * @internal
 */
final readonly class ValidateOutputWriter
{
    public function __construct(
        private ValidationFormatterRegistry $formatters = new ValidationFormatterRegistry(),
        private FormatOptionParser $formatParser = new FormatOptionParser(),
        private OutputFileGuard $fileGuard = new OutputFileGuard(),
        private ReportFileWriter $fileWriter = new ReportFileWriter(),
    ) {}

    public function resolveAndGuard(InputInterface $input): FormatOptionResult
    {
        $formats = $this->formatParser->parse($input, $this->formatters->names());
        $this->fileGuard->assertSafe($formats->files, $input);

        return $formats;
    }

    public function renderAndWrite(
        OutputInterface $output,
        FormatOptionResult $formats,
        ValidationResult $result,
        string $sourceFile,
    ): void {
        $stdoutFormatter = $this->formatters->get($formats->stdoutFormat);
        $rendered = $stdoutFormatter->render(new ValidationReportContext($sourceFile, $result, ansi: !$stdoutFormatter->isRaw()));
        $output->write($rendered, false, $stdoutFormatter->isRaw() ? OutputInterface::OUTPUT_RAW : OutputInterface::OUTPUT_NORMAL);

        $this->fileWriter->writeAll(
            $formats->files,
            fn (string $name): string => $this->formatters->get($name)->render(new ValidationReportContext($sourceFile, $result, ansi: false)),
        );
    }

    public function emitFailure(
        OutputInterface $output,
        string $file,
        string $code,
        string $message,
        bool $isJson = false,
    ): void {
        if ($isJson) {
            $output->write(
                (new JsonValidationFormatter())->renderFailure($file, $code, $message),
                false,
                OutputInterface::OUTPUT_RAW,
            );

            return;
        }

        $label = match ($code) {
            'validation.parse_error' => 'PARSE ERROR',
            'validation.source_resolution_error' => 'SOURCE RESOLUTION ERROR',
            'cli.config_error' => 'CONFIG ERROR',
            default => 'FORMAT ERROR',
        };
        $output->writeln("<error>{$label}</error> ".$message);
    }

    public function wantsJsonStdout(InputInterface $input): bool
    {
        return $this->formatParser->wantsJsonStdout($input);
    }
}
