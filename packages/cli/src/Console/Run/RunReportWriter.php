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
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

/**
 * Coordinates CLI `--format` option parsing, input overwrite guards, and
 * report output writing for `arazzo run`.
 *
 * @internal
 */
final readonly class RunReportWriter
{
    public function __construct(
        private RunFormatterRegistry $formatters = new RunFormatterRegistry(),
        private OutputFormatResolver $formatResolver = new OutputFormatResolver(),
        private ReportFileWriter $fileWriter = new ReportFileWriter(),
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
        $stdout = $ctx->formats->stdoutFormat;

        if ($stdout === 'stylish' || $stdout === 'json') {
            $stylishRenderer->renderResult($ctx->output, $result, $stdout === 'json', $isParallel);
        } else {
            $rendered = $this->formatters->renderResult($stdout, $result, $stylishRenderer, $isParallel, false);
            $ctx->output->write($rendered, false, OutputInterface::OUTPUT_RAW);
        }

        try {
            $this->fileWriter->writeAll(
                $ctx->formats->files,
                fn (string $name): string => $this->formatters->renderResult($name, $result, $stylishRenderer, $isParallel, false),
            );
        } catch (CliException $writeError) {
            return $stylishRenderer->renderConfigFailure($ctx->output, $writeError, $ctx->isJson);
        }

        return $result->isSucceeded() ? Command::SUCCESS : Command::FAILURE;
    }

    /**
     * @throws Throwable
     */
    public function renderExecutionFailure(
        RunExecutionContext $ctx,
        Throwable $exception,
        string $workflowId,
        RunOutputRenderer $renderer,
    ): int {
        $stdout = $ctx->formats->stdoutFormat;
        if (($stdout === 'stylish' || $stdout === 'json') && $ctx->formats->files === []) {
            return $renderer->renderExecutionFailure($ctx, $exception, $workflowId);
        }

        $jsonBuf = new BufferedOutput(decorated: false);
        $jsonCtx = new RunExecutionContext($ctx->input, $jsonBuf, $ctx->arazzo, $ctx->config, new FormatOptionResult('json'));
        $exitCode = $renderer->renderExecutionFailure($jsonCtx, $exception, $workflowId);

        /** @var array{errors?: list<array{code: string, message: string, path: string}>} $decoded */
        $decoded = json_decode($jsonBuf->fetch(), true) ?? [];
        $errors = $decoded['errors'] ?? [];

        if ($stdout === 'stylish' || $stdout === 'json') {
            $renderer->renderExecutionFailure($ctx, $exception, $workflowId);
        } else {
            $ctx->output->write($this->formatters->renderErrors($stdout, $workflowId, $errors), false, OutputInterface::OUTPUT_RAW);
        }

        try {
            $this->fileWriter->writeAll(
                $ctx->formats->files,
                fn (string $name): string => $this->formatters->renderErrors($name, $workflowId, $errors),
            );
        } catch (CliException $writeError) {
            return $renderer->renderConfigFailure($ctx->output, $writeError, $ctx->isJson);
        }

        return $exitCode;
    }
}
