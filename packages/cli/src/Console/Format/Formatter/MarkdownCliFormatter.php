<?php

declare(strict_types=1);

namespace Alama\Arazzo\Cli\Console\Format\Formatter;

use Alama\Arazzo\Cli\Console\Format\CliOutputFormatter;
use Alama\Arazzo\Cli\Console\Format\CliReport;
use Alama\Arazzo\Cli\Console\Format\ReportEscaper;

/**
 * Emits a GitHub-flavored Markdown summary (`GITHUB_STEP_SUMMARY`) for
 * both validation and workflow execution reports.
 *
 * @internal
 */
final readonly class MarkdownCliFormatter implements CliOutputFormatter
{
    public function name(): string
    {
        return 'markdown';
    }

    public function isRaw(): bool
    {
        return true;
    }

    public function render(CliReport $report, bool $ansi = false): string
    {
        if ($report->command === CliReport::COMMAND_VALIDATE) {
            return $this->renderValidation($report);
        }

        return $this->renderRun($report);
    }

    private function renderValidation(CliReport $report): string
    {
        $verdict = $report->isSucceeded() ? '✔ Valid' : '✘ Invalid';
        $lines = [
            sprintf('## Validation: `%s` — %s', $report->sourceFile, $verdict),
            '',
            sprintf(
                '- Errors: **%d** | Warnings: **%d**',
                count($report->errors()),
                count($report->warnings()),
            ),
        ];

        $items = $report->body->items;
        if ($items !== []) {
            $lines[] = '';
            $lines[] = '| Severity | Code | Line | Path | Message |';
            $lines[] = '| --- | --- | --- | --- | --- |';

            foreach ($items as $item) {
                $lines[] = sprintf(
                    '| %s | `%s` | %s | `%s` | %s |',
                    $item->severity,
                    ReportEscaper::markdownCell($item->name),
                    $item->location->line !== null ? (string) $item->location->line : '-',
                    ReportEscaper::markdownCell($item->location->path),
                    ReportEscaper::markdownCell($item->message),
                );
            }
        }

        return implode("\n", $lines)."\n";
    }

    private function renderRun(CliReport $report): string
    {
        $icon = $report->isSucceeded() ? '✔' : '✘';
        $title = $report->target !== '' ? sprintf('`%s`', $report->target) : '(execution)';
        $statusLabel = $report->body->failureHeadline !== '' ? 'failed' : $report->status;
        $lines = [sprintf('## Workflow %s — %s %s', $title, $icon, $statusLabel)];

        if ($report->body->failureHeadline !== '') {
            $this->appendRunErrorsTable($lines, $report);
        } else {
            $this->appendRunStepsTable($lines, $report);
        }

        if ($report->body->outputs !== []) {
            $lines[] = '';
            $lines[] = '### Outputs';
            $lines[] = '';
            $lines[] = '```json';
            $lines[] = (string) json_encode($report->body->outputs, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
            $lines[] = '```';
        }

        return implode("\n", $lines)."\n";
    }

    /**
     * @param  list<string>  $lines
     */
    private function appendRunStepsTable(array &$lines, CliReport $report): void
    {
        if ($report->body->items === []) {
            return;
        }

        $lines[] = '';
        $lines[] = '| Step | Role | Status | Error |';
        $lines[] = '| --- | --- | --- | --- |';

        foreach ($report->body->items as $item) {
            $lines[] = sprintf(
                '| `%s` | %s | %s | %s |',
                ReportEscaper::markdownCell($item->name),
                $item->location->role !== '' ? $item->location->role : 'standard',
                $item->isError() ? '✘ failed' : '✔ passed',
                ReportEscaper::markdownCell($item->message !== '' ? $item->message : '-'),
            );
        }
    }

    /**
     * @param  list<string>  $lines
     */
    private function appendRunErrorsTable(array &$lines, CliReport $report): void
    {
        if ($report->body->items === []) {
            return;
        }

        $lines[] = '';
        $lines[] = '| Code | Path | Message |';
        $lines[] = '| --- | --- | --- |';

        foreach ($report->body->items as $item) {
            $lines[] = sprintf(
                '| `%s` | `%s` | %s |',
                ReportEscaper::markdownCell($item->name),
                ReportEscaper::markdownCell($item->location->path),
                ReportEscaper::markdownCell($item->message),
            );
        }
    }
}
