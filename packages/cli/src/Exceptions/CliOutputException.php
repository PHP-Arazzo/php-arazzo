<?php

declare(strict_types=1);

namespace Alama\Arazzo\Cli\Exceptions;

/**
 * Typed exception for `--format <format[=file]>`, `--json` conflict checks,
 * output file overwrite guards, and report write failures (exits code 2).
 */
final class CliOutputException extends CliException
{
    /**
     * @param  list<string>  $allowed
     */
    public static function unknownFormat(string $format, array $allowed): self
    {
        return new self(
            sprintf("Unknown output format '%s'. Allowed formats: %s.", $format, implode(', ', $allowed)),
            $format,
            'cli.unknown_format',
        );
    }

    public static function conflictingStdoutFormats(string $first, string $second): self
    {
        return new self(
            sprintf("Conflicting stdout formats '%s' and '%s'. Specify at most one stdout format.", $first, $second),
            '',
            'cli.conflicting_formats',
        );
    }

    public static function invalidFormatFile(string $raw): self
    {
        return new self(
            sprintf("Invalid --format specification '%s'. Expected <format> or <format>=<file>.", $raw),
            $raw,
            'cli.invalid_format_spec',
        );
    }

    public static function duplicateOutputFile(string $path): self
    {
        return new self(
            sprintf("Output file '%s' cannot be targeted by more than one formatter.", $path),
            $path,
            'cli.duplicate_output_file',
        );
    }

    public static function wouldOverwriteInput(string $path, string $what): self
    {
        return new self(
            sprintf("Refusing to overwrite %s '%s' with a formatted report.", $what, $path),
            $path,
            'cli.output_overwrites_input',
        );
    }

    public static function unwritableOutputFile(string $path, string $reason): self
    {
        return new self(
            sprintf("Unable to write report to '%s': %s", $path, $reason),
            $path,
            'cli.output_write_failed',
        );
    }
}
