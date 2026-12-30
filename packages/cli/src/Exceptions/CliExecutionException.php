<?php

declare(strict_types=1);

namespace Alama\Arazzo\Cli\Exceptions;

/**
 * @internal stays out of the advertised contract; not part of the public API surface
 */
final class CliExecutionException extends CliException
{
    public static function maxQueuedStepsExceeded(string $executionId, int $maxSteps): self
    {
        return new self(
            "CLI run '{$executionId}' exceeded {$maxSteps} queued steps; possible dispatch loop.",
            '',
            'cli.max_queued_steps_exceeded',
        );
    }

    public static function alreadyTerminal(string $executionId, string $status): self
    {
        return new self(
            "CLI run '{$executionId}' has already reached terminal status '{$status}' and cannot be resumed.",
            '',
            'cli.execution_already_terminal',
        );
    }

    public static function missingDefinitionId(string $executionId): self
    {
        return new self(
            "CLI run '{$executionId}' cannot be resumed because its persisted state is missing a definitionId.",
            '',
            'cli.missing_definition_id',
        );
    }
}
