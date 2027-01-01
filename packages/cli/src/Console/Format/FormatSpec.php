<?php

declare(strict_types=1);

namespace Alama\Arazzo\Cli\Console\Format;

/**
 * Value object representing a parsed `--format <name[=file]>` entry.
 *
 * @internal
 */
final readonly class FormatSpec
{
    public function __construct(
        public string $name,
        public ?string $file = null,
    ) {}

    public function isStdout(): bool
    {
        return $this->file === null;
    }
}
