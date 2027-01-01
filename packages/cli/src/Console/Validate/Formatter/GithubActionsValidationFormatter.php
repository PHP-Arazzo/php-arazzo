<?php

declare(strict_types=1);

namespace Alama\Arazzo\Cli\Console\Validate\Formatter;

use Alama\Arazzo\Contracts\Validation\Severity;

/**
 * Emits GitHub Actions workflow annotation commands (`::error`, `::warning`)
 * for PR diff and run-summary annotations.
 *
 * @internal
 */
final readonly class GithubActionsValidationFormatter implements ValidationFormatterInterface
{
    public function name(): string
    {
        return 'github-actions';
    }

    public function isRaw(): bool
    {
        return true;
    }

    public function render(ValidationReportContext $context): string
    {
        $lines = [];
        $fileProp = $this->escapeProperty($context->sourceFile);

        foreach ($context->allDiagnostics() as $diagnostic) {
            $command = $diagnostic->severity === Severity::Error ? 'error' : 'warning';
            $props = ['file='.$fileProp];
            if ($diagnostic->line !== null && $diagnostic->line > 0) {
                $props[] = 'line='.$diagnostic->line;
            }
            $props[] = 'title='.$this->escapeProperty($diagnostic->code);

            $lines[] = sprintf(
                '::%s %s::%s',
                $command,
                implode(',', $props),
                $this->escapeData($diagnostic->message),
            );
        }

        return $lines === [] ? '' : implode("\n", $lines)."\n";
    }

    private function escapeData(string $value): string
    {
        return str_replace(['%', "\r", "\n"], ['%25', '%0D', '%0A'], $value);
    }

    private function escapeProperty(string $value): string
    {
        return str_replace(['%', "\r", "\n", ':', ','], ['%25', '%0D', '%0A', '%3A', '%2C'], $value);
    }
}
