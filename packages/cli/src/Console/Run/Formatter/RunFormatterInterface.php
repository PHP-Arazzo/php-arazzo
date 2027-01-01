<?php

declare(strict_types=1);

namespace Alama\Arazzo\Cli\Console\Run\Formatter;

use Alama\Arazzo\Runner\Data\WorkflowExecutionResult;

/**
 * Strategy contract for `arazzo run` output formatters.
 *
 * @internal
 */
interface RunFormatterInterface
{
    public function name(): string;

    /**
     * Whether stdout must use raw unescaped output (`OutputInterface::OUTPUT_RAW`).
     */
    public function isRaw(): bool;

    public function renderResult(WorkflowExecutionResult $result, bool $isParallel = false, bool $ansi = false): string;

    /**
     * @param  list<array{code: string, message: string, path: string}>  $errors
     */
    public function renderErrors(string $workflowId, array $errors): string;
}
