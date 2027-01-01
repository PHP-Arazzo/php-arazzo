<?php

declare(strict_types=1);

namespace Alama\Arazzo\Cli\Console\Run\Formatter;

use Alama\Arazzo\Cli\Console\Run\RunOutputRenderer;
use Alama\Arazzo\Runner\Data\WorkflowExecutionResult;
use Symfony\Component\Console\Output\BufferedOutput;

/**
 * Default terminal-friendly workflow execution formatter (`stylish`), rendering
 * styled tags for TTY stdout and plain ANSI-free text for report files.
 *
 * @internal
 */
final readonly class StylishRunFormatter implements RunFormatterInterface
{
    public function __construct(
        private RunOutputRenderer $renderer = new RunOutputRenderer(),
    ) {}

    public function name(): string
    {
        return 'stylish';
    }

    public function isRaw(): bool
    {
        return false;
    }

    public function renderResult(WorkflowExecutionResult $result, bool $isParallel = false, bool $ansi = false): string
    {
        $buffer = new BufferedOutput(decorated: $ansi);
        $this->renderer->render($buffer, $result, $isParallel);

        return $buffer->fetch();
    }

    public function renderErrors(string $workflowId, array $errors): string
    {
        $lines = [];
        foreach ($errors as $error) {
            $lines[] = trim(sprintf('[%s] %s %s', $error['code'], $error['message'], $error['path']));
        }

        return $lines === [] ? '' : implode("\n", $lines)."\n";
    }
}
