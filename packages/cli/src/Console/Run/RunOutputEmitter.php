<?php

declare(strict_types=1);

namespace Alama\Arazzo\Cli\Console\Run;

use Alama\Arazzo\Cli\Console\Format\CliOutputWriter;
use Alama\Arazzo\Cli\Console\Format\CliReport;
use Alama\Arazzo\Cli\Exceptions\CliException;
use Alama\Arazzo\Cli\Exceptions\CliOutputException;
use Alama\Arazzo\Runner\Data\WorkflowExecutionResult;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

/**
 * Emits workflow execution results, config failures, and domain runtime
 * exceptions for `arazzo run` through the unified {@see CliOutputWriter}.
 *
 * @internal
 */
final readonly class RunOutputEmitter
{
    public function __construct(
        private CliOutputWriter $outputWriter = new CliOutputWriter(),
        private RunReportFactory $reportFactory = new RunReportFactory(),
        private UnixProcessControl $processControl = new UnixProcessControl(),
    ) {}

    public function emitCliFailure(InputInterface $input, OutputInterface $output, CliException $exception, bool $isJson): int
    {
        $rawFile = $input->hasArgument('file') ? $input->getArgument('file') : '';
        $sourceFile = is_string($rawFile) ? $rawFile : '';
        $this->outputWriter->emitSingle(
            $output,
            $isJson ? 'json' : 'stylish',
            $this->reportFactory->fromCliException($exception, $sourceFile),
        );

        return Command::INVALID;
    }

    /**
     * @param  list<array{code: string, message: string, path: string}>  $errors
     * @param  list<string>  $notices
     */
    public function emitErrors(
        RunExecutionContext $ctx,
        string $workflowId,
        array $errors,
        string $status = 'failed',
        array $notices = [],
    ): void {
        $report = $this->reportFactory->fromErrorList($ctx->file(), $workflowId, $errors, $status, $notices);
        $this->emit($ctx, $report);
    }

    public function emitResult(RunExecutionContext $ctx, WorkflowExecutionResult $result): int
    {
        if ($ctx->output->isVerbose() && in_array($ctx->formats->stdoutFormat, ['stylish', 'text'], true)) {
            $info = $this->processControl->diagnostics();
            $ctx->output->writeln(sprintf(
                '<comment>process: os=%s signal_mask=%s child_wait=%s qos=%s</comment>',
                $info['os'],
                $info['signalMask'] ? 'on' : 'off',
                $info['childWait'] ? 'on' : 'off',
                $info['qosClass'] ?? 'n/a',
            ));
        }

        $report = $this->reportFactory->fromResult($ctx->file(), $result, (bool) $ctx->input->getOption('parallel'));
        $fallbackExit = $result->isSucceeded() ? Command::SUCCESS : Command::FAILURE;

        return $this->emit($ctx, $report) ?? $fallbackExit;
    }

    /**
     * @throws Throwable Re-throws unexpected non-domain throwables.
     */
    public function emitThrowable(RunExecutionContext $ctx, Throwable $exception, string $workflowId): int
    {
        $normalized = $this->reportFactory->fromThrowable($ctx, $exception, $workflowId);
        if ($normalized === null) {
            throw $exception;
        }

        [$exitCode, $report] = $normalized;

        return $this->emit($ctx, $report) ?? $exitCode;
    }

    private function emit(RunExecutionContext $ctx, CliReport $report): ?int
    {
        try {
            $this->outputWriter->emit($ctx->output, $ctx->formats, $report);

            return null;
        } catch (CliOutputException $exception) {
            return $this->emitCliFailure($ctx->input, $ctx->output, $exception, $ctx->isJson);
        }
    }
}
