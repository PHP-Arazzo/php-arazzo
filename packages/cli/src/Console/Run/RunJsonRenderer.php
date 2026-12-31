<?php

declare(strict_types=1);

namespace Alama\Arazzo\Cli\Console\Run;

use Alama\Arazzo\Contracts\Exceptions\SchemaValidationException;
use Alama\Arazzo\Contracts\Support\Exceptions\ArazzoException;
use Alama\Arazzo\Contracts\Validation\Error;
use Alama\Arazzo\Runner\Data\StepExecutionResult;
use Alama\Arazzo\Runner\Data\WorkflowExecutionResult;
use Alama\Arazzo\Runner\Exceptions\PreflightFailureException;
use stdClass;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

/**
 * Renders deterministic machine-readable JSON output for `arazzo run --json`.
 *
 * @internal
 */
final readonly class RunJsonRenderer
{
    public function renderResult(OutputInterface $output, WorkflowExecutionResult $result): void
    {
        $steps = [];
        $errors = [];

        foreach ($result->stepResults as $stepResult) {
            $steps[] = $this->formatStep($stepResult);
            if ($stepResult->isFailed()) {
                $errors[] = $this->formatStepError($stepResult);
            }
        }

        if (!$result->isSucceeded() && $errors === []) {
            $errors[] = [
                'code' => 'execution.workflow_failed',
                'message' => sprintf("Workflow '%s' finished with status '%s'.", $result->workflowId, $result->status->value),
                'path' => '',
            ];
        }

        $this->emit($output, [
            'workflowId' => $result->workflowId,
            'status' => $result->status->value,
            'outputs' => $result->outputs === [] ? new stdClass() : $result->outputs,
            'steps' => $steps,
            'errors' => $errors,
        ]);
    }

    public function renderPreflightFailure(
        OutputInterface $output,
        PreflightFailureException $exception,
        string $workflowId = '',
    ): void {
        $errors = array_map(
            static fn (Error $error): array => [
                'code' => $error->code,
                'message' => $error->message,
                'path' => $error->path,
            ],
            $exception->result->errors,
        );

        if ($errors === []) {
            $errors[] = [
                'code' => $exception->codeId !== '' ? $exception->codeId : 'runner.preflight_failed',
                'message' => $exception->getMessage(),
                'path' => $exception->path,
            ];
        }

        $this->renderErrors($output, $errors, $workflowId);
    }

    public function renderViolation(
        OutputInterface $output,
        SchemaValidationException $exception,
        string $workflowId = '',
    ): void {
        $errors = array_map(
            static fn (array $violation): array => [
                'code' => 'schema.validation_failed',
                'message' => $violation['message'],
                'path' => $violation['path'],
            ],
            $exception->violations,
        );

        if ($errors === []) {
            $errors[] = [
                'code' => 'schema.validation_failed',
                'message' => $exception->getMessage(),
                'path' => '',
            ];
        }

        $this->renderErrors($output, $errors, $workflowId);
    }

    public function renderThrowable(
        OutputInterface $output,
        Throwable $exception,
        string $defaultCode = 'cli.execution_error',
        string $workflowId = '',
    ): void {
        $code = $exception instanceof ArazzoException && $exception->codeId !== ''
            ? $exception->codeId
            : $defaultCode;
        $path = $exception instanceof ArazzoException ? $exception->path : '';

        $this->renderErrors($output, [
            [
                'code' => $code,
                'message' => $exception->getMessage(),
                'path' => $path,
            ],
        ], $workflowId);
    }

    /**
     * @param  list<array{code: string, message: string, path: string}>  $errors
     */
    public function renderErrors(OutputInterface $output, array $errors, string $workflowId = ''): void
    {
        $this->emit($output, [
            'workflowId' => $workflowId,
            'status' => 'failed',
            'outputs' => new stdClass(),
            'steps' => [],
            'errors' => $errors,
        ]);
    }

    /**
     * @return array{stepId: string, success: bool, role: string, outputs: array<array-key, mixed>|stdClass, error: ?string}
     */
    private function formatStep(StepExecutionResult $stepResult): array
    {
        return [
            'stepId' => $stepResult->stepId,
            'success' => $stepResult->success,
            'role' => $stepResult->role->value,
            'outputs' => $stepResult->outputs === [] ? new stdClass() : $stepResult->outputs,
            'error' => $stepResult->errorMessage(),
        ];
    }

    /**
     * @return array{code: string, message: string, path: string}
     */
    private function formatStepError(StepExecutionResult $stepResult): array
    {
        $error = $stepResult->error;
        if ($error instanceof ArazzoException) {
            return [
                'code' => $error->codeId !== '' ? $error->codeId : 'execution.step_failed',
                'message' => $error->getMessage(),
                'path' => $error->path,
            ];
        }

        return [
            'code' => 'execution.step_failed',
            'message' => $error !== null ? $error->getMessage() : sprintf("Step '%s' failed.", $stepResult->stepId),
            'path' => '',
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function emit(OutputInterface $output, array $payload): void
    {
        $output->writeln(
            (string) json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
            OutputInterface::OUTPUT_RAW,
        );
    }
}
