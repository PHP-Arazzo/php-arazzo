<?php

declare(strict_types=1);

namespace Alama\Arazzo\Cli\Console\Run\Formatter;

use Alama\Arazzo\Runner\Data\WorkflowExecutionResult;

/**
 * Emits CI-compatible JUnit XML reports for `arazzo run`.
 *
 * @internal
 */
final readonly class JunitRunFormatter
{
    public function renderResult(WorkflowExecutionResult $result): string
    {
        $steps = $result->stepResults;
        $failures = count(array_filter($steps, static fn ($s): bool => $s->isFailed()));
        if (!$result->isSucceeded() && $failures === 0) {
            $failures = 1;
        }

        $tests = max(1, count($steps));
        $suiteName = $this->xmlAttr($result->workflowId !== '' ? $result->workflowId : 'workflow');

        $lines = [
            '<?xml version="1.0" encoding="UTF-8"?>',
            '<testsuites>',
            sprintf('  <testsuite name="%s" tests="%d" errors="0" failures="%d">', $suiteName, $tests, $failures),
        ];

        if ($steps === []) {
            $lines[] = $this->renderEmptySuiteCase($suiteName, $result);
        } else {
            foreach ($steps as $stepResult) {
                $caseName = $this->xmlAttr($stepResult->stepId);
                if ($stepResult->isFailed()) {
                    $msg = $stepResult->errorMessage() ?? sprintf("Step '%s' failed.", $stepResult->stepId);
                    $lines[] = sprintf(
                        "    <testcase classname=\"%s\" name=\"%s\">\n      <failure message=\"%s\">%s</failure>\n    </testcase>",
                        $suiteName,
                        $caseName,
                        $this->xmlAttr($msg),
                        $this->xmlText($msg),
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

    /**
     * @param  list<array{code: string, message: string, path: string}>  $errors
     */
    public function renderErrors(string $workflowId, array $errors): string
    {
        $suiteName = $this->xmlAttr($workflowId !== '' ? $workflowId : 'workflow');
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
                $this->xmlAttr($error['code']),
                $this->xmlAttr($error['code']),
                $this->xmlAttr($error['message']),
                $this->xmlText(trim($error['message'].' '.$error['path'])),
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
            $this->xmlAttr($msg),
            $this->xmlText($msg),
        );
    }

    private function xmlAttr(string $value): string
    {
        return htmlspecialchars($value, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }

    private function xmlText(string $value): string
    {
        return htmlspecialchars($value, ENT_XML1 | ENT_NOQUOTES, 'UTF-8');
    }
}
