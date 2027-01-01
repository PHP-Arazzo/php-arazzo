<?php

declare(strict_types=1);

namespace Alama\Arazzo\Cli\Console\Run\Formatter;

use Alama\Arazzo\Runner\Data\WorkflowExecutionResult;

/**
 * Emits a GitHub-flavored Markdown summary for `arazzo run`.
 *
 * @internal
 */
final readonly class MarkdownRunFormatter
{
    public function renderResult(WorkflowExecutionResult $result): string
    {
        $icon = $result->isSucceeded() ? '✔' : '✘';
        $lines = [
            sprintf('## Workflow `%s` — %s %s', $result->workflowId, $icon, $result->status->value),
        ];

        if ($result->stepResults !== []) {
            $lines[] = '';
            $lines[] = '| Step | Role | Status | Error |';
            $lines[] = '| --- | --- | --- | --- |';

            foreach ($result->stepResults as $stepResult) {
                $status = $stepResult->success ? '✔ passed' : '✘ failed';
                $err = $stepResult->errorMessage() ?? '-';
                $lines[] = sprintf(
                    '| `%s` | %s | %s | %s |',
                    $this->escapeCell($stepResult->stepId),
                    $stepResult->role->value,
                    $status,
                    $this->escapeCell($err),
                );
            }
        }

        if ($result->outputs !== []) {
            $lines[] = '';
            $lines[] = '### Outputs';
            $lines[] = '';
            $lines[] = '```json';
            $lines[] = (string) json_encode($result->outputs, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
            $lines[] = '```';
        }

        return implode("\n", $lines)."\n";
    }

    /**
     * @param  list<array{code: string, message: string, path: string}>  $errors
     */
    public function renderErrors(string $workflowId, array $errors): string
    {
        $title = $workflowId !== '' ? "`{$workflowId}`" : '(execution)';
        $lines = [
            sprintf('## Workflow %s — ✘ failed', $title),
            '',
            '| Code | Path | Message |',
            '| --- | --- | --- |',
        ];

        foreach ($errors as $error) {
            $lines[] = sprintf(
                '| `%s` | `%s` | %s |',
                $this->escapeCell($error['code']),
                $this->escapeCell($error['path']),
                $this->escapeCell($error['message']),
            );
        }

        return implode("\n", $lines)."\n";
    }

    private function escapeCell(string $value): string
    {
        return str_replace(['|', "\r\n", "\r", "\n"], ['\|', ' ', ' ', ' '], $value);
    }
}
