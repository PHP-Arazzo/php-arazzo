<?php

declare(strict_types=1);

namespace Alama\Arazzo\Cli\Console\Run;

use Alama\Arazzo\Cli\Console\Format\FormatOptionResult;
use Alama\Arazzo\Cli\Console\Format\OutputFormatResolver;
use Alama\Arazzo\Cli\Console\Format\ReportFileWriter;
use Alama\Arazzo\Cli\Console\Run\Formatter\RunFormatterRegistry;
use Alama\Arazzo\Cli\Exceptions\CliException;
use Alama\Arazzo\Runner\Data\WorkflowExecutionResult;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

/**
 * Format-agnostic coordinator for CLI `--format` parsing, overwrite guards,
 * stdout emission, and artifact file writing in `arazzo run`.
 *
 * @internal
 */
final readonly class RunReportWriter
{
    public function __construct(
        private RunFormatterRegistry $formatters = new RunFormatterRegistry(),
        private OutputFormatResolver $formatResolver = new OutputFormatResolver(),
        private ReportFileWriter $fileWriter = new ReportFileWriter(),
        private RunFailureNormalizer $failureNormalizer = new RunFailureNormalizer(),
    ) {}

    public function resolveAndGuard(InputInterface $input): FormatOptionResult
    {
        return $this->formatResolver->resolveAndGuard($input, $this->formatters->names());
    }

    public function wantsJsonStdout(InputInterface $input): bool
    {
        return $this->formatResolver->wantsJsonStdout($input);
    }

    public function renderAndWriteResult(
        RunExecutionContext $ctx,
        WorkflowExecutionResult $result,
        RunOutputRenderer $stylishRenderer,
    ): int {
        $isParallel = (bool) $ctx->input->getOption('parallel');
        $stdoutFormatter = $this->formatters->get($ctx->formats->stdoutFormat);
        $rendered = $stdoutFormatter->renderResult($result, $isParallel, ansi: $ctx->output->isDecorated());
        $ctx->output->write($rendered, false, OutputInterface::OUTPUT_RAW);

        try {
            $this->fileWriter->writeAll(
                $ctx->formats->files,
                fn (string $name): string => $this->formatters->get($name)->renderResult($result, $isParallel, ansi: false),
            );
        } catch (CliException $writeError) {
            return $stylishRenderer->renderConfigFailure($ctx->output, $writeError, $ctx->isJson);
        }

        return $result->isSucceeded() ? Command::SUCCESS : Command::FAILURE;
    }

    /**
     * @throws Throwable Re-throws unexpected non-domain throwables.
     */
    public function renderExecutionFailure(
        RunExecutionContext $ctx,
        Throwable $exception,
        string $workflowId,
        RunOutputRenderer $renderer,
    ): int {
        $normalized = $this->failureNormalizer->normalize($ctx, $exception);
        if ($normalized === null) {
            throw $exception;
        }

        [$exitCode, $errors] = $normalized;
        $stdoutFormatter = $this->formatters->get($ctx->formats->stdoutFormat);

        if (!$stdoutFormatter->isRaw()) {
            $renderer->renderExecutionFailure($ctx, $exception, $workflowId);
        } else {
            $ctx->output->write($stdoutFormatter->renderErrors($workflowId, $errors), false, OutputInterface::OUTPUT_RAW);
        }

        try {
            $this->fileWriter->writeAll(
                $ctx->formats->files,
                fn (string $name): string => $this->formatters->get($name)->renderErrors($workflowId, $errors),
            );
        } catch (CliException $writeError) {
            return $renderer->renderConfigFailure($ctx->output, $writeError, $ctx->isJson);
        }

        return $exitCode;
    }
}
