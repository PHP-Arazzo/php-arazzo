<?php

declare(strict_types=1);

namespace Alama\Arazzo\Cli\Console\Format;

use Alama\Arazzo\Cli\Exceptions\CliOutputException;
use Closure;

/**
 * Atomically writes formatted report outputs to disk without emitting PHP
 * warnings, throwing {@see CliOutputException} on short or failed writes.
 *
 * @internal
 */
final readonly class ReportFileWriter
{
    /**
     * @param  list<FormatSpec>  $specs
     * @param  Closure(string): string  $render
     */
    public function writeAll(array $specs, Closure $render): void
    {
        foreach ($specs as $spec) {
            if ($spec->file === null) {
                continue;
            }

            $content = $render($spec->name);
            $this->write($spec->file, $content);
        }
    }

    public function write(string $path, string $content): void
    {
        $written = @file_put_contents($path, $content);
        if ($written === false || $written !== strlen($content)) {
            $error = error_get_last()['message'] ?? 'write failed';
            throw CliOutputException::unwritableOutputFile($path, $error);
        }
    }
}
