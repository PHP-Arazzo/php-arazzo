<?php

declare(strict_types=1);

namespace Alama\Arazzo\Cli\Console\Format;

/**
 * Single unified output formatter contract shared across CLI commands (`validate`, `run`).
 *
 * New formats implement this interface and register via {@see CliFormatterRegistry}.
 *
 * @internal
 */
interface CliOutputFormatter
{
    public function name(): string;

    /**
     * When true, stdout emission uses `OutputInterface::OUTPUT_RAW` so Symfony
     * Console never interprets tags such as `<error>` or `<info>` in payloads.
     */
    public function isRaw(): bool;

    public function render(CliReport $report, bool $ansi = false): string;
}
