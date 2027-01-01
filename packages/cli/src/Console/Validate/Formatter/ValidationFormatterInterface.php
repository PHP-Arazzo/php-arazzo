<?php

declare(strict_types=1);

namespace Alama\Arazzo\Cli\Console\Validate\Formatter;

/**
 * Contract for stateless `arazzo validate` report formatters.
 *
 * @internal
 */
interface ValidationFormatterInterface
{
    public function name(): string;

    /**
     * Whether stdout must use raw unescaped console output (`OutputInterface::OUTPUT_RAW`).
     */
    public function isRaw(): bool;

    public function render(ValidationReportContext $context): string;
}
