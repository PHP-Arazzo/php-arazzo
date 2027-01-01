<?php

declare(strict_types=1);

namespace Alama\Arazzo\Cli\Console\Format\Formatter;

use Alama\Arazzo\Cli\Console\Format\CliOutputFormatter;
use Alama\Arazzo\Cli\Console\Format\CliReport;
use Alama\Arazzo\Cli\Console\Format\CliReportItem;
use Symfony\Component\Console\Formatter\OutputFormatter;

/**
 * Default terminal-friendly formatter (`stylish`) shared across CLI commands,
 * rendering styled Symfony tags on stdout and ANSI-free text in report files.
 *
 * @internal
 */
final readonly class StylishCliFormatter implements CliOutputFormatter
{
    /** @var list<string> */
    private const array LABELED_FAILURES = [
        'CONFIG ERROR',
        'FORMAT ERROR',
        'PARSE ERROR',
        'SOURCE RESOLUTION ERROR',
    ];

    public function name(): string
    {
        return 'stylish';
    }

    public function isRaw(): bool
    {
        return false;
    }

    public function render(CliReport $report, bool $ansi = false): string
    {
        if ($report->body->failureHeadline !== '') {
            return $this->renderFailureHeadline($report, $ansi);
        }

        if ($report->command === CliReport::COMMAND_VALIDATE) {
            return $this->renderValidation($report, $ansi);
        }

        return $this->renderRun($report, $ansi);
    }

    private function renderFailureHeadline(CliReport $report, bool $ansi): string
    {
        if (in_array($report->status, self::LABELED_FAILURES, true)) {
            $prefix = $ansi ? "<error>{$report->status}</error> " : $report->status.' ';

            return $prefix.$report->body->failureHeadline."\n";
        }

        $header = $ansi
            ? '<error>'.OutputFormatter::escape($report->body->failureHeadline).'</error>'
            : $report->body->failureHeadline;
        $lines = [$header];

        $isSingleEcho = count($report->body->items) === 1
            && $report->body->items[0]->message === $report->body->failureHeadline
            && $report->warnings() === [];

        if (!$isSingleEcho) {
            $this->appendSection($lines, $report->errors(), 'red', $ansi, false);
            $this->appendSection($lines, $report->warnings(), 'yellow', $ansi, false);
        }

        $this->appendNotices($lines, $report->body->notices, $ansi);

        return implode("\n", $lines)."\n";
    }

    private function renderValidation(CliReport $report, bool $ansi): string
    {
        $lines = [];
        if ($report->isSucceeded()) {
            $lines[] = ($ansi ? '<info>✔ valid</info> ' : '✔ valid ').$report->sourceFile;
            $this->appendSection($lines, $report->warnings(), 'yellow', $ansi);

            return implode("\n", $lines)."\n";
        }

        $lines[] = ($ansi ? '<error>✘ invalid</error> ' : '✘ invalid ').$report->sourceFile;
        $this->appendSection($lines, $report->errors(), 'red', $ansi);
        $this->appendSection($lines, $report->warnings(), 'yellow', $ansi);

        return implode("\n", $lines)."\n";
    }

    private function renderRun(CliReport $report, bool $ansi): string
    {
        $lines = [
            $ansi
                ? sprintf('workflow <info>%s</info>: <comment>%s</comment>', $report->target, $report->status)
                : sprintf('workflow %s: %s', $report->target, $report->status),
        ];

        foreach ($report->body->items as $item) {
            $lines[] = $this->formatRunStepLine($item, $ansi);
        }

        $this->appendNotices($lines, $report->body->notices, $ansi);

        if ($report->body->outputs !== []) {
            $lines[] = 'outputs:';
            foreach ($report->body->outputs as $key => $value) {
                $lines[] = sprintf('  %s = %s', (string) $key, (string) json_encode($value));
            }
        }

        return implode("\n", $lines)."\n";
    }

    /**
     * @param  list<string>  $lines
     * @param  list<string>  $notices
     */
    private function appendNotices(array &$lines, array $notices, bool $ansi): void
    {
        foreach ($notices as $notice) {
            $lines[] = $ansi ? sprintf('<comment>%s</comment>', $notice) : $notice;
        }
    }

    private function formatRunStepLine(CliReportItem $item, bool $ansi): string
    {
        $ok = !$item->isError();
        $icon = $ok ? ($ansi ? '<info>✔</info>' : '✔') : ($ansi ? '<error>✘</error>' : '✘');
        $role = $item->location->role;
        $roleTag = match ($role) {
            'dependency' => $ansi ? ' <comment>(dependency)</comment>' : ' (dependency)',
            'target' => $ansi ? ' <info>(target)</info>' : ' (target)',
            default => '',
        };

        return sprintf('  %s %s%s', $icon, $item->name, $roleTag);
    }

    /**
     * @param  list<string>  $lines
     * @param  list<CliReportItem>  $items
     */
    private function appendSection(array &$lines, array $items, string $color, bool $ansi, bool $leadingBlank = true): void
    {
        if ($items === []) {
            return;
        }

        if ($leadingBlank) {
            $lines[] = '';
        }
        $title = $color === 'red' ? 'Errors:' : 'Warnings:';
        $lines[] = $ansi ? ($color === 'red' ? '<fg=red>'.$title.'</>' : '<comment>'.$title.'</comment>') : $title;

        foreach ($items as $item) {
            $lines[] = $this->formatSectionLine($item, $color, $ansi);
        }
    }

    private function formatSectionLine(CliReportItem $item, string $color, bool $ansi): string
    {
        if (!$ansi) {
            return rtrim(sprintf('  [%s] %s %s', $item->name, $item->message, $item->location->path));
        }

        $pathSuffix = $item->location->path !== ''
            ? sprintf(' <comment>%s</comment>', OutputFormatter::escape($item->location->path))
            : '';

        return sprintf(
            '  <fg=%s>[%s]</> %s%s',
            $color,
            OutputFormatter::escape($item->name),
            OutputFormatter::escape($item->message),
            $pathSuffix,
        );
    }
}
