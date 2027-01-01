<?php

declare(strict_types=1);

namespace Alama\Arazzo\Cli\Console\Format\Formatter;

use Alama\Arazzo\Cli\Console\Format\CliOutputFormatter;
use Alama\Arazzo\Cli\Console\Format\CliReport;

/**
 * Machine-readable JSON report formatter (`--format json` / `--json`).
 *
 * @internal
 */
final readonly class JsonCliFormatter implements CliOutputFormatter
{
    public function name(): string
    {
        return 'json';
    }

    public function isRaw(): bool
    {
        return true;
    }

    public function render(CliReport $report, bool $ansi = false): string
    {
        return json_encode($report->body->jsonPayload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n";
    }
}
