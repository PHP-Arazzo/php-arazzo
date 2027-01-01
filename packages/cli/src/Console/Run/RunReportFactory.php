<?php

declare(strict_types=1);

namespace Alama\Arazzo\Cli\Console\Run;

use Alama\Arazzo\Cli\Console\Format\CliReport;
use Alama\Arazzo\Cli\Console\Format\CliReportBody;
use Alama\Arazzo\Cli\Console\Format\CliReportItem;
use Alama\Arazzo\Cli\Exceptions\CliException;
use Alama\Arazzo\Contracts\Support\Exceptions\ArazzoException;
use Alama\Arazzo\Runner\Data\StepExecutionResult;
use Alama\Arazzo\Runner\Data\WorkflowExecutionResult;
use stdClass;
use Throwable;

/**
 * Adapts workflow execution results and runtime exceptions into unified
 * {@see CliReport} instances while preserving `arazzo run --json` schemas.
 *
 * @internal
 */
final readonly class RunReportFactory
{
    public function __construct(
        private RunFailureNormalizer $failureNormalizer = new RunFailureNormalizer(),
    ) {}

    public function fromResult(string $sourceFile, WorkflowExecutionResult $result, bool $isParallel = false): CliReport
    {
        $items = [];
        $steps = [];
        $errors = [];

        foreach ($result->stepResults as $stepResult) {
            $items[] = CliReportItem::step(
                $stepResult->stepId,
                $stepResult->success,
                $stepResult->errorMessage() ?? '',
                $stepResult->role->value,
            );
            $steps[] = $this->formatJsonStep($stepResult);

            if ($stepResult->isFailed()) {
                $errors[] = $this->formatJsonStepError($stepResult);
            }
        }

        if (!$result->isSucceeded() && $errors === []) {
            $errors[] = [
                'code' => 'execution.workflow_failed',
                'message' => sprintf("Workflow '%s' finished with status '%s'.", $result->workflowId, $result->status->value),
                'path' => '',
            ];
        }

        $notices = $isParallel && $result->hasSequentialFallbacks()
            ? array_map(
                static fn (string $fallback): string => sprintf('Notice: %s; running sequentially', $fallback),
                $result->sequentialFallbacks,
            )
            : [];

        return new CliReport(
            command: CliReport::COMMAND_RUN,
            sourceFile: $sourceFile,
            target: $result->workflowId,
            status: $result->status->value,
            body: new CliReportBody(
                items: $items,
                outputs: $result->outputs,
                notices: $notices,
                jsonPayload: [
                    'workflowId' => $result->workflowId,
                    'status' => $result->status->value,
                    'outputs' => $result->outputs === [] ? new stdClass() : $result->outputs,
                    'steps' => $steps,
                    'errors' => $errors,
                ],
            ),
        );
    }

    /**
     * @return array{0: int, 1: CliReport}|null
     */
    public function fromThrowable(RunExecutionContext $ctx, Throwable $exception, string $workflowId): ?array
    {
        $normalized = $this->failureNormalizer->normalize($ctx, $exception);
        if ($normalized === null) {
            return null;
        }

        return [
            $normalized['exitCode'],
            $this->buildFailureReport($ctx->file(), $workflowId, $normalized),
        ];
    }

    public function fromCliException(CliException $exception, string $sourceFile = ''): CliReport
    {
        return $this->buildFailureReport($sourceFile, '', $this->failureNormalizer->forCliException($exception));
    }

    /**
     * @param  list<array{code: string, message: string, path: string}>  $errors
     * @param  list<string>  $notices
     */
    public function fromErrorList(
        string $sourceFile,
        string $workflowId,
        array $errors,
        string $status = 'failed',
        array $notices = [],
    ): CliReport {
        $items = array_map(
            static fn (array $err): CliReportItem => CliReportItem::diagnostic(
                $err['code'],
                CliReportItem::SEVERITY_ERROR,
                $err['message'],
                $err['path'],
            ),
            $errors,
        );

        return $this->buildFailureReport($sourceFile, $workflowId, [
            'status' => $status,
            'headline' => $errors[0]['message'] ?? '',
            'items' => $items,
            'jsonErrors' => $errors,
            'notices' => $notices,
        ]);
    }

    /**
     * @param  array{status: string, headline: string, items: list<CliReportItem>, jsonErrors: list<array{code: string, message: string, path: string}>, notices?: list<string>}  $normalized
     */
    private function buildFailureReport(string $sourceFile, string $workflowId, array $normalized): CliReport
    {
        return new CliReport(
            command: CliReport::COMMAND_RUN,
            sourceFile: $sourceFile,
            target: $workflowId,
            status: $normalized['status'],
            body: new CliReportBody(
                items: $normalized['items'],
                notices: $normalized['notices'] ?? [],
                jsonPayload: [
                    'workflowId' => $workflowId,
                    'status' => 'failed',
                    'outputs' => new stdClass(),
                    'steps' => [],
                    'errors' => $normalized['jsonErrors'],
                ],
                failureHeadline: $normalized['headline'],
            ),
        );
    }

    /**
     * @return array{stepId: string, success: bool, role: string, outputs: array<array-key, mixed>|stdClass, error: ?string}
     */
    private function formatJsonStep(StepExecutionResult $stepResult): array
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
    private function formatJsonStepError(StepExecutionResult $stepResult): array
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
}
