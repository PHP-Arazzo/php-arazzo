<?php

declare(strict_types=1);

namespace Alama\Arazzo\Cli\Console\Format;

/**
 * Resolved stdout format and file report destinations for a CLI invocation.
 *
 * @internal
 */
final readonly class FormatOptionResult
{
    /**
     * @param  list<FormatSpec>  $files
     */
    public function __construct(
        public string $stdoutFormat,
        public array $files = [],
    ) {}

    public function isJsonStdout(): bool
    {
        return $this->stdoutFormat === 'json';
    }
}
