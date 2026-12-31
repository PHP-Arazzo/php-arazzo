<?php

declare(strict_types=1);

namespace Alama\Arazzo\Protocol\Http\Exceptions;

use Alama\Arazzo\Protocol\AsyncApi\Exceptions\AsyncApiStepException as BaseAsyncApiStepException;
use Throwable;

/**
 * Backward-compatible alias subclass for {@see BaseAsyncApiStepException}.
 *
 * @internal stays out of the advertised contract; not part of the public API surface
 */
final class AsyncApiStepException extends BaseAsyncApiStepException
{
    public static function unsupportedSpecVersion(string $stepId): self
    {
        return self::fromBase(parent::unsupportedSpecVersion($stepId));
    }

    public static function unsupportedAction(?string $action, string $stepId): self
    {
        return self::fromBase(parent::unsupportedAction($action, $stepId));
    }

    public static function missingCorrelationId(string $stepId): self
    {
        return self::fromBase(parent::missingCorrelationId($stepId));
    }

    public static function missingReceiveChannelPath(string $stepId): self
    {
        return self::fromBase(parent::missingReceiveChannelPath($stepId));
    }

    public static function missingSendChannelPath(string $stepId): self
    {
        return self::fromBase(parent::missingSendChannelPath($stepId));
    }

    public static function unencodablePayload(string $stepId, Throwable $previous): self
    {
        return self::fromBase(parent::unencodablePayload($stepId, $previous));
    }

    public static function fromBase(BaseAsyncApiStepException $exception): self
    {
        if ($exception instanceof self) {
            return $exception;
        }

        return new self($exception->getMessage(), $exception->getCode(), $exception->getPrevious() ?? $exception);
    }
}
