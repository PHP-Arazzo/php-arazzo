<?php

declare(strict_types=1);

namespace Alama\Arazzo\Cli\Console\Run;

use Alama\Arazzo\Cli\Exceptions\CliException;
use Alama\Arazzo\Contracts\Exceptions\SchemaValidationException;
use Alama\Arazzo\Contracts\Support\Exceptions\ArazzoException;
use Alama\Arazzo\Contracts\Validation\Error;
use Alama\Arazzo\Contracts\Validation\Warning;
use Alama\Arazzo\Protocol\Http\Exceptions\InvalidHttpPolicyException;
use Alama\Arazzo\Runner\Data\Enum\StepRole;
use Alama\Arazzo\Runner\Data\WorkflowExecutionResult;
use Alama\Arazzo\Runner\Exceptions\PreflightFailureException;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

/**
 * Renders workflow execution verdicts, step roles, sequential fallback notices,
 * schema violations, preflight failure diagnostics, and JSON errors for `arazzo run`.
 *
 * @internal
 */
final class RunOutputRenderer
{
    public function __construct(
        private readonly RunJsonRenderer $jsonRenderer = new RunJsonRenderer(),
    ) {}

    public function renderResult(OutputInterface $output, WorkflowExecutionResult $result, bool $isJson, bool $isParallel = false): void
    {
        if ($isJson) {
            $this->jsonRenderer->renderResult($output, $result);

            return;
        }

        $this->render($output, $result, $isParallel);
    }

    public function render(OutputInterface $output, WorkflowExecutionResult $result, bool $isParallel = false): void
    {
        $output->writeln(sprintf('workflow <info>%s</info>: <comment>%s</comment>', $result->workflowId, $result->status->value));

        foreach ($result->stepResults as $stepResult) {
            $status = $stepResult->success ? '<info>✔</info>' : '<error>✘</error>';
            $roleTag = match ($stepResult->role) {
                StepRole::Dependency => ' <comment>(dependency)</comment>',
                StepRole::Target => ' <info>(target)</info>',
                StepRole::Standard => '',
            };
            $output->writeln(sprintf('  %s %s%s', $status, $stepResult->stepId, $roleTag));
        }

        if ($isParallel && $result->hasSequentialFallbacks()) {
            foreach ($result->sequentialFallbacks as $fallback) {
                $output->writeln(sprintf('<comment>Notice: %s; running sequentially</comment>', $fallback));
            }
        }

        if ($result->outputs !== []) {
            $output->writeln('outputs:');
            foreach ($result->outputs as $name => $value) {
                $output->writeln(sprintf('  %s = %s', $name, json_encode($value)));
            }
        }
    }

    public function renderConfigFailure(OutputInterface $output, CliException $exception, bool $isJson): int
    {
        $isOutput = str_starts_with($exception->codeId, 'cli.output_')
            || str_contains($exception->codeId, 'format');
        $defaultCode = $isOutput ? 'cli.output_error' : 'cli.config_error';

        if ($isJson) {
            $this->jsonRenderer->renderThrowable($output, $exception, $defaultCode);
        } else {
            $label = $isOutput ? 'FORMAT ERROR' : 'CONFIG ERROR';
            $output->writeln("<error>{$label}</error> ".$exception->getMessage());
        }

        return Command::INVALID;
    }

    public function renderStepFlagsFailure(RunExecutionContext $ctx): int
    {
        $message = 'The "--no-deps" option requires "--step" to be specified.';
        if ($ctx->isJson) {
            $this->jsonRenderer->renderErrors($ctx->output, [['code' => 'cli.invalid_step_flags', 'message' => $message, 'path' => '']]);
        } else {
            $ctx->output->writeln('<error>'.$message.'</error>');
        }

        return $ctx->usageExit();
    }

    /**
     * @throws Throwable Re-throws unexpected non-domain throwables.
     */
    public function renderExecutionFailure(RunExecutionContext $ctx, Throwable $exception, string $workflowId): int
    {
        if ($exception instanceof CliException) {
            $ctx->isJson
                ? $this->jsonRenderer->renderThrowable($ctx->output, $exception, 'cli.config_error', $workflowId)
                : $ctx->output->writeln('<error>CONFIG ERROR</error> '.$exception->getMessage());

            return Command::INVALID;
        }

        if ($exception instanceof PreflightFailureException) {
            $ctx->isJson
                ? $this->jsonRenderer->renderPreflightFailure($ctx->output, $exception, $workflowId)
                : $this->renderPreflightFailure($ctx->output, $exception);

            return $ctx->usageExit();
        }

        if ($exception instanceof SchemaValidationException) {
            $ctx->isJson
                ? $this->jsonRenderer->renderViolation($ctx->output, $exception, $workflowId)
                : $this->renderViolation($ctx->output, $exception);

            return Command::FAILURE;
        }

        if ($exception instanceof ArazzoException || $exception instanceof InvalidHttpPolicyException) {
            $ctx->isJson
                ? $this->jsonRenderer->renderThrowable($ctx->output, $exception, 'cli.execution_error', $workflowId)
                : $ctx->output->writeln('<error>'.$exception->getMessage().'</error>');

            return Command::FAILURE;
        }

        throw $exception;
    }

    public function renderViolation(OutputInterface $output, SchemaValidationException $exception): void
    {
        $output->writeln('<error>'.$exception->getMessage().'</error>');

        foreach ($exception->violations as $violation) {
            $output->writeln(sprintf('  <error>%s</error>: %s', $violation['path'], $violation['message']));
        }
    }

    public function renderPreflightFailure(OutputInterface $output, PreflightFailureException $exception): void
    {
        $output->writeln('<error>'.OutputFormatter::escape($exception->getMessage()).'</error>');

        $this->renderDiagnostics($output, $exception->result->errors, '<fg=red>Errors:</>', 'red');
        $this->renderDiagnostics($output, $exception->result->warnings, '<comment>Warnings:</comment>', 'yellow');
    }

    /**
     * @param  list<Error|Warning>  $diagnostics
     */
    private function renderDiagnostics(OutputInterface $output, array $diagnostics, string $heading, string $color): void
    {
        if ($diagnostics === []) {
            return;
        }

        $output->writeln($heading);

        foreach ($diagnostics as $diagnostic) {
            $path = $diagnostic->path !== ''
                ? sprintf(' <comment>%s</comment>', OutputFormatter::escape($diagnostic->path))
                : '';
            $output->writeln(sprintf(
                '  <fg=%s>[%s]</> %s%s',
                $color,
                OutputFormatter::escape($diagnostic->code),
                OutputFormatter::escape($diagnostic->message),
                $path,
            ));
        }
    }
}
