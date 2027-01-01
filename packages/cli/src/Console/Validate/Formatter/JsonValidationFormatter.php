<?php

declare(strict_types=1);

namespace Alama\Arazzo\Cli\Console\Validate\Formatter;

/**
 * Machine-readable JSON validation report formatter.
 *
 * @internal
 */
final readonly class JsonValidationFormatter implements ValidationFormatterInterface
{
    public function name(): string
    {
        return 'json';
    }

    public function isRaw(): bool
    {
        return true;
    }

    public function render(ValidationReportContext $context): string
    {
        $payload = [
            'file' => $context->sourceFile,
            ...$context->result->toArray(),
        ];

        return json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n";
    }

    public function renderFailure(string $file, string $code, string $message, string $path = ''): string
    {
        $payload = [
            'file' => $file,
            'valid' => false,
            'errors' => [[
                'code' => $code,
                'message' => $message,
                'path' => $path,
                'line' => null,
                'severity' => 'error',
            ]],
            'warnings' => [],
        ];

        return json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n";
    }
}
