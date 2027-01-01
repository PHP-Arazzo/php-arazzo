<?php

declare(strict_types=1);

namespace Alama\Arazzo\Cli\Console\Validate\Formatter;

use Alama\Arazzo\Contracts\Validation\Error;
use Alama\Arazzo\Contracts\Validation\Warning;

/**
 * Default terminal-friendly validation formatter preserving styled CLI output
 * on stdout and plain ANSI-free text when written to report files.
 *
 * @internal
 */
final readonly class StylishValidationFormatter implements ValidationFormatterInterface
{
    public function name(): string
    {
        return 'stylish';
    }

    public function isRaw(): bool
    {
        return false;
    }

    public function render(ValidationReportContext $context): string
    {
        $lines = [];
        if ($context->result->isValid()) {
            $lines[] = $context->ansi
                ? '<info>✔ valid</info> '.$context->sourceFile
                : '✔ valid '.$context->sourceFile;
            $this->appendSection($lines, $context->result->warnings, 'Warnings:', 'yellow', $context->ansi);

            return implode("\n", $lines)."\n";
        }

        $lines[] = $context->ansi
            ? '<error>✘ invalid</error> '.$context->sourceFile
            : '✘ invalid '.$context->sourceFile;
        $this->appendSection($lines, $context->result->errors, 'Errors:', 'red', $context->ansi);
        $this->appendSection($lines, $context->result->warnings, 'Warnings:', 'yellow', $context->ansi);

        return implode("\n", $lines)."\n";
    }

    /**
     * @param  list<string>  $lines
     * @param  list<Error|Warning>  $diagnostics
     */
    private function appendSection(array &$lines, array $diagnostics, string $title, string $color, bool $ansi): void
    {
        if ($diagnostics === []) {
            return;
        }

        $lines[] = '';
        $lines[] = $ansi ? ($color === 'red' ? '<fg=red>'.$title.'</>' : '<comment>'.$title.'</comment>') : $title;

        foreach ($diagnostics as $diagnostic) {
            $lines[] = $ansi
                ? sprintf('  <fg=%s>[%s]</> %s <comment>%s</comment>', $color, $diagnostic->code, $diagnostic->message, $diagnostic->path)
                : sprintf('  [%s] %s %s', $diagnostic->code, $diagnostic->message, $diagnostic->path);
        }
    }
}
