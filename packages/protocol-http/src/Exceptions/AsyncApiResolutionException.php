<?php

declare(strict_types=1);

namespace Alama\Arazzo\Protocol\Http\Exceptions;

use Alama\Arazzo\Protocol\AsyncApi\Exceptions\AsyncApiResolutionException as BaseAsyncApiResolutionException;
use Throwable;

/**
 * Backward-compatible alias subclass for {@see BaseAsyncApiResolutionException}.
 *
 * @internal stays out of the advertised contract; not part of the public API surface
 */
final class AsyncApiResolutionException extends BaseAsyncApiResolutionException
{
    public static function channelNotFound(string $channelRef, string $sourceName): self
    {
        return self::fromBase(parent::channelNotFound($channelRef, $sourceName));
    }

    public static function sourceNotFound(string $sourceName, string $stepId): self
    {
        return self::fromBase(parent::sourceNotFound($sourceName, $stepId));
    }

    public static function documentLoadFailed(string $sourceName, ?Throwable $previous = null): self
    {
        return self::fromBase(parent::documentLoadFailed($sourceName, $previous));
    }

    public static function unresolvableChannelTarget(string $stepId, string $channelPath): self
    {
        return self::fromBase(parent::unresolvableChannelTarget($stepId, $channelPath));
    }

    public static function fromBase(BaseAsyncApiResolutionException $exception): self
    {
        if ($exception instanceof self) {
            return $exception;
        }

        return new self(
            $exception->getMessage(),
            $exception->path,
            $exception->codeId,
            $exception->getPrevious() ?? $exception,
        );
    }
}
