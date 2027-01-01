<?php

declare(strict_types=1);

namespace Alama\Arazzo\Cli\Console\Format;

use Alama\Arazzo\Contracts\Validation\Error;
use Alama\Arazzo\Contracts\Validation\ValidationResult;
use Alama\Arazzo\Contracts\Validation\Warning;

/**
 * Builds {@see CliReport} instances from validation results and pre-execution
 * failure diagnostics while preserving each command's JSON payload contract.
 *
 * @internal
 */
final readonly class CliReportFactory
{
    public static function forValidation(string $sourceFile, ValidationResult $result): CliReport
    {
        $items = [];
        foreach ($result->errors as $error) {
            $items[] = self::fromDiagnostic($error);
        }
        foreach ($result->warnings as $warning) {
            $items[] = self::fromDiagnostic($warning);
        }

        return new CliReport(
            command: CliReport::COMMAND_VALIDATE,
            sourceFile: $sourceFile,
            target: $sourceFile,
            status: $result->isValid() ? 'valid' : 'invalid',
            body: new CliReportBody(
                items: $items,
                jsonPayload: [
                    'file' => $sourceFile,
                    ...$result->toArray(),
                ],
            ),
        );
    }

    public static function forValidationFailure(
        string $sourceFile,
        string $code,
        string $message,
        string $path = '',
    ): CliReport {
        $label = match (true) {
            $code === 'validation.parse_error' => 'PARSE ERROR',
            $code === 'validation.source_resolution_error' => 'SOURCE RESOLUTION ERROR',
            str_starts_with($code, 'cli.config_') => 'CONFIG ERROR',
            default => 'FORMAT ERROR',
        };

        return new CliReport(
            command: CliReport::COMMAND_VALIDATE,
            sourceFile: $sourceFile,
            target: $sourceFile,
            status: $label,
            body: new CliReportBody(
                items: [CliReportItem::diagnostic($code, CliReportItem::SEVERITY_ERROR, $message, $path)],
                jsonPayload: [
                    'file' => $sourceFile,
                    'valid' => false,
                    'errors' => [[
                        'code' => $code,
                        'message' => $message,
                        'path' => $path,
                        'line' => null,
                        'severity' => 'error',
                    ]],
                    'warnings' => [],
                ],
                failureHeadline: $message,
            ),
        );
    }

    private static function fromDiagnostic(Error|Warning $diagnostic): CliReportItem
    {
        return CliReportItem::diagnostic(
            $diagnostic->code,
            $diagnostic->severity->value,
            $diagnostic->message,
            $diagnostic->path,
            $diagnostic->line,
        );
    }
}
