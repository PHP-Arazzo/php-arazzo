<?php

declare(strict_types=1);

namespace Alama\Arazzo\Cli\Console\Validate\Formatter;

use Alama\Arazzo\Cli\Console\Format\ReportEscaper;

/**
 * Emits a GitHub-flavored Markdown validation summary table.
 *
 * @internal
 */
final readonly class MarkdownValidationFormatter implements ValidationFormatterInterface
{
    public function name(): string
    {
        return 'markdown';
    }

    public function isRaw(): bool
    {
        return true;
    }

    public function render(ValidationReportContext $context): string
    {
        $verdict = $context->result->isValid() ? '✔ Valid' : '✘ Invalid';
        $lines = [
            sprintf('## Validation: `%s` — %s', $context->sourceFile, $verdict),
            '',
            sprintf(
                '- Errors: **%d** | Warnings: **%d**',
                count($context->result->errors),
                count($context->result->warnings),
            ),
        ];

        $diagnostics = $context->allDiagnostics();
        if ($diagnostics !== []) {
            $lines[] = '';
            $lines[] = '| Severity | Code | Line | Path | Message |';
            $lines[] = '| --- | --- | --- | --- | --- |';

            foreach ($diagnostics as $diagnostic) {
                $lines[] = sprintf(
                    '| %s | `%s` | %s | `%s` | %s |',
                    $diagnostic->severity->value,
                    ReportEscaper::markdownCell($diagnostic->code),
                    $diagnostic->line !== null ? (string) $diagnostic->line : '-',
                    ReportEscaper::markdownCell($diagnostic->path),
                    ReportEscaper::markdownCell($diagnostic->message),
                );
            }
        }

        return implode("\n", $lines)."\n";
    }
}
