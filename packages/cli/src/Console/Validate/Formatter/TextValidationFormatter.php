<?php

declare(strict_types=1);

namespace Alama\Arazzo\Cli\Console\Validate\Formatter;

/**
 * Plain ANSI-free validation formatter suited for logs and text artifacts.
 *
 * @internal
 */
final readonly class TextValidationFormatter implements ValidationFormatterInterface
{
    public function name(): string
    {
        return 'text';
    }

    public function isRaw(): bool
    {
        return true;
    }

    public function render(ValidationReportContext $context): string
    {
        $lines = [$context->result->isValid() ? 'valid '.$context->sourceFile : 'invalid '.$context->sourceFile];

        foreach ($context->allDiagnostics() as $diagnostic) {
            $loc = $diagnostic->line !== null ? $diagnostic->path.':'.$diagnostic->line : $diagnostic->path;
            $lines[] = sprintf('[%s] [%s] %s - %s', $diagnostic->severity->value, $diagnostic->code, $loc, $diagnostic->message);
        }

        $lines[] = sprintf(
            '%d error(s), %d warning(s)',
            count($context->result->errors),
            count($context->result->warnings),
        );

        return implode("\n", $lines)."\n";
    }
}
