<?php

declare(strict_types=1);

namespace Alama\Arazzo\Cli\Console\Validate\Formatter;

use Alama\Arazzo\Contracts\Validation\Error;
use Alama\Arazzo\Contracts\Validation\ValidationResult;
use Alama\Arazzo\Contracts\Validation\Warning;

/**
 * Immutable input bundle passed to validation formatters.
 *
 * @internal
 */
final readonly class ValidationReportContext
{
    public function __construct(
        public string $sourceFile,
        public ValidationResult $result,
        public bool $ansi = false,
    ) {}

    /**
     * @return list<Error|Warning>
     */
    public function allDiagnostics(): array
    {
        return [...$this->result->errors, ...$this->result->warnings];
    }
}
