<?php

declare(strict_types=1);

namespace Alama\Arazzo\Cli\Console\Validate\Formatter;

use Alama\Arazzo\Cli\Console\Format\ReportEscaper;
use Alama\Arazzo\Contracts\Validation\Error;
use Alama\Arazzo\Contracts\Validation\Severity;
use Alama\Arazzo\Contracts\Validation\Warning;

/**
 * Emits CI-compatible JUnit XML test suites for `arazzo validate`.
 *
 * @internal
 */
final readonly class JunitValidationFormatter implements ValidationFormatterInterface
{
    public function name(): string
    {
        return 'junit';
    }

    public function isRaw(): bool
    {
        return true;
    }

    public function render(ValidationReportContext $context): string
    {
        $diagnostics = $context->allDiagnostics();
        $failures = count($context->result->errors);
        $tests = max(1, count($diagnostics));
        $suiteName = ReportEscaper::xmlAttr($context->sourceFile);

        $lines = [
            '<?xml version="1.0" encoding="UTF-8"?>',
            '<testsuites>',
            sprintf('  <testsuite name="%s" tests="%d" errors="0" failures="%d">', $suiteName, $tests, $failures),
        ];

        if ($diagnostics === []) {
            $lines[] = sprintf('    <testcase classname="%s" name="validation"/>', $suiteName);
        } else {
            foreach ($diagnostics as $diagnostic) {
                $lines[] = $this->renderTestCase($suiteName, $diagnostic);
            }
        }

        $lines[] = '  </testsuite>';
        $lines[] = '</testsuites>';

        return implode("\n", $lines)."\n";
    }

    private function renderTestCase(string $suiteName, Error|Warning $diagnostic): string
    {
        $caseName = ReportEscaper::xmlAttr(
            $diagnostic->code.($diagnostic->line !== null ? ' line '.$diagnostic->line : '').' '.$diagnostic->path,
        );

        if ($diagnostic->severity === Severity::Error) {
            return sprintf(
                "    <testcase classname=\"%s\" name=\"%s\">\n      <failure type=\"%s\" message=\"%s\">%s</failure>\n    </testcase>",
                $suiteName,
                $caseName,
                ReportEscaper::xmlAttr($diagnostic->code),
                ReportEscaper::xmlAttr($diagnostic->message),
                ReportEscaper::xmlText(sprintf('%s (%s)', $diagnostic->message, $diagnostic->path)),
            );
        }

        return sprintf(
            "    <testcase classname=\"%s\" name=\"%s\">\n      <system-out>%s</system-out>\n    </testcase>",
            $suiteName,
            $caseName,
            ReportEscaper::xmlText(sprintf('[warning] %s (%s)', $diagnostic->message, $diagnostic->path)),
        );
    }
}
