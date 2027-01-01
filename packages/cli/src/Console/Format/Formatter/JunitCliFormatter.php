<?php

declare(strict_types=1);

namespace Alama\Arazzo\Cli\Console\Format\Formatter;

use Alama\Arazzo\Cli\Console\Format\CliOutputFormatter;
use Alama\Arazzo\Cli\Console\Format\CliReport;
use Alama\Arazzo\Cli\Console\Format\CliReportItem;
use Alama\Arazzo\Cli\Console\Format\ReportEscaper;

/**
 * Emits CI-compatible JUnit XML test suites for both `validate` and `run`.
 *
 * @internal
 */
final readonly class JunitCliFormatter implements CliOutputFormatter
{
    public function name(): string
    {
        return 'junit';
    }

    public function isRaw(): bool
    {
        return true;
    }

    public function render(CliReport $report, bool $ansi = false): string
    {
        $items = $report->body->items;
        $failures = count($report->errors());
        if (!$report->isSucceeded() && $failures === 0) {
            $failures = 1;
        }

        $tests = max(1, count($items));
        $suiteRaw = $report->command === CliReport::COMMAND_VALIDATE
            ? $report->sourceFile
            : ($report->target !== '' ? $report->target : 'workflow');
        $suiteName = ReportEscaper::xmlAttr($suiteRaw);

        $lines = [
            '<?xml version="1.0" encoding="UTF-8"?>',
            '<testsuites>',
            sprintf('  <testsuite name="%s" tests="%d" errors="0" failures="%d">', $suiteName, $tests, $failures),
        ];

        if ($items === []) {
            $lines[] = $this->renderEmptyCase($suiteName, $report);
        } else {
            foreach ($items as $item) {
                $lines[] = $this->renderItemCase($suiteName, $item, $report->command);
            }
        }

        $lines[] = '  </testsuite>';
        $lines[] = '</testsuites>';

        return implode("\n", $lines)."\n";
    }

    private function renderEmptyCase(string $suiteName, CliReport $report): string
    {
        $caseName = $report->command === CliReport::COMMAND_VALIDATE ? 'validation' : 'execution';
        if ($report->isSucceeded()) {
            return sprintf('    <testcase classname="%s" name="%s"/>', $suiteName, $caseName);
        }

        $message = sprintf("Workflow '%s' finished with status '%s'.", $report->target, $report->status);

        return sprintf(
            "    <testcase classname=\"%s\" name=\"execution\">\n      <failure message=\"%s\">%s</failure>\n    </testcase>",
            $suiteName,
            ReportEscaper::xmlAttr($message),
            ReportEscaper::xmlText($message),
        );
    }

    private function renderItemCase(string $suiteName, CliReportItem $item, string $command): string
    {
        $linePart = $item->location->line !== null ? ' line '.$item->location->line : '';
        $caseLabel = $command === CliReport::COMMAND_VALIDATE
            ? trim($item->name.$linePart.' '.$item->location->path)
            : $item->name;
        $caseAttr = ReportEscaper::xmlAttr($caseLabel);

        if ($item->isError()) {
            $body = $item->location->path !== ''
                ? sprintf('%s (%s)', $item->message, $item->location->path)
                : $item->message;

            return sprintf(
                "    <testcase classname=\"%s\" name=\"%s\">\n      <failure type=\"%s\" message=\"%s\">%s</failure>\n    </testcase>",
                $suiteName,
                $caseAttr,
                ReportEscaper::xmlAttr($item->name),
                ReportEscaper::xmlAttr($item->message),
                ReportEscaper::xmlText($body),
            );
        }

        if ($item->isWarning()) {
            return sprintf(
                "    <testcase classname=\"%s\" name=\"%s\">\n      <system-out>%s</system-out>\n    </testcase>",
                $suiteName,
                $caseAttr,
                ReportEscaper::xmlText(sprintf('[warning] %s (%s)', $item->message, $item->location->path)),
            );
        }

        return sprintf('    <testcase classname="%s" name="%s"/>', $suiteName, $caseAttr);
    }
}
