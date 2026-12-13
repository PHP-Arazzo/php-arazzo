<?php

declare(strict_types=1);

namespace Alama\Arazzo\Engine\Exceptions;

use Throwable;

/**
 * @internal stays out of the advertised contract; not part of the public API surface
 */
final class StateStoreException extends EngineException
{
    public static function directoryCreationFailed(string $dir): self
    {
        return new self("Could not create state directory: {$dir}", '', 'runtime.state_dir_failed');
    }

    public static function persistFailed(string $executionId, ?Throwable $previous = null): self
    {
        return new self("Could not persist execution state: {$executionId}", '', 'runtime.state_persist_failed', $previous);
    }

    public static function readFailed(string $executionId): self
    {
        return new self("Could not read execution state: {$executionId}", '', 'runtime.state_read_failed');
    }

    public static function corruptState(string $executionId, ?Throwable $previous = null): self
    {
        return new self(
            "Corrupt execution state for '{$executionId}': expected valid JSON object.",
            '',
            'runtime.state_corrupt',
            $previous,
        );
    }

    public static function deleteFailed(string $executionId): self
    {
        return new self("Could not delete execution state: {$executionId}", '', 'runtime.state_delete_failed');
    }
}
