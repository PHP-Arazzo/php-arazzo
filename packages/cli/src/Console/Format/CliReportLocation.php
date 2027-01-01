<?php

declare(strict_types=1);

namespace Alama\Arazzo\Cli\Console\Format;

/**
 * Optional source-location and step-role metadata attached to a {@see CliReportItem}.
 *
 * @internal
 */
final readonly class CliReportLocation
{
    public function __construct(
        public string $path = '',
        public ?int $line = null,
        public string $role = '',
    ) {}
}
