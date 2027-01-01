<?php

declare(strict_types=1);

namespace Alama\Arazzo\Cli\Console\Format\Formatter;

use Alama\Arazzo\Cli\Console\Format\CliOutputFormatter;
use Alama\Arazzo\Cli\Console\Format\CliReport;

/**
 * Emits GitHub Actions workflow annotation commands (`::error`, `::warning`)
 * across validation and workflow execution reports.
 *
 * @internal
 */
final readonly class GithubActionsCliFormatter implements CliOutputFormatter
{
    public function name(): string
    {
        return 'github-actions';
    }

    public function isRaw(): bool
    {
        return true;
    }

    public function render(CliReport $report, bool $ansi = false): string
    {
        $lines = [];
        $file = $report->sourceFile !== '' ? $report->sourceFile : $report->target;
        $fileProp = $this->escapeProperty($file);

        foreach ($report->diagnostics() as $item) {
            $command = $item->isError() ? 'error' : 'warning';
            $props = ['file='.$fileProp];
            if ($item->location->line !== null && $item->location->line > 0) {
                $props[] = 'line='.$item->location->line;
            }
            $props[] = 'title='.$this->escapeProperty($item->name);

            $lines[] = sprintf(
                '::%s %s::%s',
                $command,
                implode(',', $props),
                $this->escapeData($item->message),
            );
        }

        return $lines === [] ? '' : implode("\n", $lines)."\n";
    }

    private function escapeData(string $value): string
    {
        return str_replace(['%', "\r", "\n"], ['%25', '%0D', '%0A'], $value);
    }

    private function escapeProperty(string $value): string
    {
        return str_replace(['%', "\r", "\n", ':', ','], ['%25', '%0D', '%0A', '%3A', '%2C'], $value);
    }
}
