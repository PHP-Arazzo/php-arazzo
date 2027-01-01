<?php

declare(strict_types=1);

namespace Alama\Arazzo\Cli\Console\Run\Formatter;

use Alama\Arazzo\Cli\Console\Run\RunJsonRenderer;
use Alama\Arazzo\Runner\Data\WorkflowExecutionResult;
use Symfony\Component\Console\Output\BufferedOutput;

/**
 * Machine-readable JSON workflow execution formatter.
 *
 * @internal
 */
final readonly class JsonRunFormatter implements RunFormatterInterface
{
    public function __construct(
        private RunJsonRenderer $jsonRenderer = new RunJsonRenderer(),
    ) {}

    public function name(): string
    {
        return 'json';
    }

    public function isRaw(): bool
    {
        return true;
    }

    public function renderResult(WorkflowExecutionResult $result, bool $isParallel = false, bool $ansi = false): string
    {
        $buffer = new BufferedOutput(decorated: false);
        $this->jsonRenderer->renderResult($buffer, $result);

        return $buffer->fetch();
    }

    public function renderErrors(string $workflowId, array $errors): string
    {
        $buffer = new BufferedOutput(decorated: false);
        $this->jsonRenderer->renderErrors($buffer, $errors, $workflowId);

        return $buffer->fetch();
    }
}
