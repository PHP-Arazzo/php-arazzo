<?php

declare(strict_types=1);

namespace Alama\Arazzo\Cli\Console\Format;

/**
 * Payload body for {@see CliReport}, grouping items, workflow outputs, notices,
 * and precomputed machine-readable JSON payloads within PHPStan constructor limits.
 *
 * @internal
 */
final readonly class CliReportBody
{
    /**
     * @param  list<CliReportItem>  $items
     * @param  array<string, mixed>  $outputs
     * @param  list<string>  $notices
     * @param  array<string, mixed>  $jsonPayload
     */
    public function __construct(
        public array $items = [],
        public array $outputs = [],
        public array $notices = [],
        public array $jsonPayload = [],
        public string $failureHeadline = '',
    ) {}
}
