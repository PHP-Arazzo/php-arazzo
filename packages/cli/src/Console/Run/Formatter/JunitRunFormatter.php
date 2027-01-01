<?php

declare(strict_types=1);

namespace Alama\Arazzo\Cli\Console\Run\Formatter;

use Alama\Arazzo\Cli\Console\Format\ReportEscaper;
use Alama\Arazzo\Runner\Data\WorkflowExecutionResult;

/**
 * Emits CI-compatible JUnit XML reports for `arazzo run`.
 *
 * @internal
 */
final readonly class JunitRunFormatter implements RunFormatterInterface
{
    public function name(): string
    {
        return 'junit';
    }

    public function isRaw(): bool
    {
        return true;
    }

    public function renderResult(WorkflowExecutionResult $result, bool $isParallel = false, bool $ansi = false): string
    {
        $steps = $result->stepResults;
        $failures = count(array_filter($steps, static fn ($s): bool => $s->isFailed()));
        if (!$result->isSucceeded() && $failures === 0) {
            $failures = 1;
        }

        $tests = max(1, count($steps));
        $suiteName = ReportEscaper::xmlAttr($result->workflowId !== '' ? $result->workflowId : 'workflow');

        $lines = [
            '<?xml version="1.0" encoding="UTF-8"?>',
            '<testsuites>',
            sprintf('  <testsuite name="%s" tests="%d" errors="0" failures="%d">', $suiteName, $tests, $failures),
        ];

        if ($steps === []) {
            $lines[] = $this->renderEmptySuiteCase($suiteName, $result);
        } else {
            foreach ($steps as $stepResult) {
                $caseName = ReportEscaper::xmlAttr($stepResult->stepId);
                if ($stepResult->isFailed()) {
                    $msg = $stepResult->errorMessage() ?? sprintf("Step '%s' failed.", $stepResult->stepId);
                    $lines[] = sprintf(
                        "    <testcase classname=\"%s\" name=\"%s\">\n      <failure message=\"%s\">%s</failure>\n    </testcase>",
                        $suiteName,
                        $caseName,
                        ReportEscaper::xmlAttr($msg),
                        ReportEscaper::xmlText($msg),
                    );
                } else {
                    $lines[] = sprintf('    <testcase classname="%s" name="%s"/>', $suiteName, $caseName);
                }
            }
        }

        $lines[] = '  </testsuite>';
        $lines[] = '</testsuites>';

        return implode("\n", $lines)."\n";
    }

    public function renderErrors(string $workflowId, array $errors): string
    {
        $suiteName = ReportEscaper::xmlAttr($workflowId !== '' ? $workflowId : 'workflow');
        $tests = max(1, count($errors));

        $lines = [
            '<?xml version="1.0" encoding="UTF-8"?>',
            '<testsuites>',
            sprintf('  <testsuite name="%s" tests="%d" errors="0" failures="%d">', $suiteName, $tests, $tests),
        ];

        foreach ($errors as $error) {
            $lines[] = sprintf(
                "    <testcase classname=\"%s\" name=\"%s\">\n      <failure type=\"%s\" message=\"%s\">%s</failure>\n    </testcase>",
                $suiteName,
                ReportEscaper::xmlAttr($error['code']),
                ReportEscaper::xmlAttr($error['code']),
                ReportEscaper::xmlAttr($error['message']),
                ReportEscaper::xmlText(trim($error['message'].' '.$error['path'])),
            );
        }

        $lines[] = '  </testsuite>';
        $lines[] = '</testsuites>';

        return implode("\n", $lines)."\n";
    }

    private function renderEmptySuiteCase(string $suiteName, WorkflowExecutionResult $result): string
    {
        if ($result->isSucceeded()) {
            return sprintf('    <testcase classname="%s" name="workflow"/>', $suiteName);
        }

        $msg = sprintf("Workflow '%s' finished with status '%s'.", $result->workflowId, $result->status->value);

        return sprintf(
            "    <testcase classname=\"%s\" name=\"workflow\">\n      <failure message=\"%s\">%s</failure>\n    </testcase>",
            $suiteName,
            ReportEscaper::xmlAttr($msg),
            ReportEscaper::xmlText($msg),
        );
    }
}
