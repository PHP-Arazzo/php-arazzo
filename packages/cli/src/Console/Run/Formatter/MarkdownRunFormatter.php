<?php

declare(strict_types=1);

namespace Alama\Arazzo\Cli\Console\Run\Formatter;

use Alama\Arazzo\Cli\Console\Format\ReportEscaper;
use Alama\Arazzo\Runner\Data\WorkflowExecutionResult;

/**
 * Emits a GitHub-flavored Markdown summary for `arazzo run`.
 *
 * @internal
 */
final readonly class MarkdownRunFormatter implements RunFormatterInterface
{
    public function name(): string
    {
        return 'markdown';
    }

    public function isRaw(): bool
    {
        return true;
    }

    public function renderResult(WorkflowExecutionResult $result, bool $isParallel = false, bool $ansi = false): string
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
                    ReportEscaper::markdownCell($stepResult->stepId),
                    $stepResult->role->value,
                    $status,
                    ReportEscaper::markdownCell($err),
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
                ReportEscaper::markdownCell($error['code']),
                ReportEscaper::markdownCell($error['path']),
                ReportEscaper::markdownCell($error['message']),
            );
        }

        return implode("\n", $lines)."\n";
    }
}
