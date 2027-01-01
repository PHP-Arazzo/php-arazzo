<?php

declare(strict_types=1);

namespace Alama\Arazzo\Cli\Console\Run;

use Alama\Arazzo\Contracts\Exceptions\SchemaValidationException;
use Alama\Arazzo\Contracts\Validation\Error;
use Alama\Arazzo\Contracts\Validation\Warning;
use Alama\Arazzo\Runner\Data\Enum\StepRole;
use Alama\Arazzo\Runner\Data\WorkflowExecutionResult;
use Alama\Arazzo\Runner\Exceptions\PreflightFailureException;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Renders workflow execution verdicts, step roles, sequential fallback notices,
 * schema violations, and preflight failure diagnostics for `arazzo run`.
 *
 * @internal
 */
final class RunOutputRenderer
{
    public function __construct(
        private readonly UnixProcessControl $processControl = new UnixProcessControl(),
    ) {}

    public function render(OutputInterface $output, WorkflowExecutionResult $result, bool $isParallel = false): void
    {
        if ($output->isVerbose()) {
            $this->renderProcessInfo($output, $this->processControl->diagnostics());
        }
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

    /**
     * @param  array{os: string, signalMask: bool, childWait: bool, qosClass: ?string}  $info
     */
    public function renderProcessInfo(OutputInterface $output, array $info): void
    {
        $qos = $info['qosClass'] ?? 'n/a';
        $output->writeln(sprintf(
            '<comment>process: os=%s signal_mask=%s child_wait=%s qos=%s</comment>',
            $info['os'],
            $info['signalMask'] ? 'on' : 'off',
            $info['childWait'] ? 'on' : 'off',
            $qos,
        ));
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
