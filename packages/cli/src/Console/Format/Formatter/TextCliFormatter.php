<?php

declare(strict_types=1);

namespace Alama\Arazzo\Cli\Console\Format\Formatter;

use Alama\Arazzo\Cli\Console\Format\CliOutputFormatter;
use Alama\Arazzo\Cli\Console\Format\CliReport;
use Alama\Arazzo\Cli\Console\Format\CliReportItem;

/**
 * Plain ANSI-free report formatter suited for CI logs, grep pipelines, and text files.
 *
 * @internal
 */
final readonly class TextCliFormatter implements CliOutputFormatter
{
    public function name(): string
    {
        return 'text';
    }

    public function isRaw(): bool
    {
        return true;
    }

    public function render(CliReport $report, bool $ansi = false): string
    {
        $header = $report->command === CliReport::COMMAND_VALIDATE
            ? sprintf('%s %s', $report->isSucceeded() ? 'valid' : 'invalid', $report->sourceFile)
            : sprintf('%s workflow %s', $report->status, $report->target !== '' ? $report->target : $report->sourceFile);

        $lines = [$header];

        foreach ($report->body->items as $item) {
            $lines[] = $this->formatItem($item);
        }

        $lines[] = sprintf(
            '%d error(s), %d warning(s)',
            count($report->errors()),
            count($report->warnings()),
        );

        return implode("\n", $lines)."\n";
    }

    private function formatItem(CliReportItem $item): string
    {
        $loc = $item->location->line !== null
            ? $item->location->path.':'.$item->location->line
            : $item->location->path;

        if ($item->message !== '') {
            return sprintf('[%s] [%s] %s - %s', $item->severity, $item->name, $loc, $item->message);
        }

        return trim(sprintf('[%s] [%s] %s', $item->severity, $item->name, $loc));
    }
}
