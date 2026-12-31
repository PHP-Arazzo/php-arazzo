<?php

declare(strict_types=1);

namespace Alama\Arazzo\Protocol\AsyncApi\Exceptions;

use LogicException;
use Throwable;

/**
 * Typed exception raised for invalid AsyncAPI step definitions, unsupported
 * transports, or disallowed blocking receive invocations.
 */
class AsyncApiStepException extends LogicException
{
    public static function unsupportedSpecVersion(string $stepId): self
    {
        return new self("AsyncAPI step '{$stepId}' encountered under a 1.0.0 document; upgrade to arazzo: 1.1.0.");
    }

    public static function unsupportedAction(?string $action, string $stepId): self
    {
        return new self("Unsupported action '{$action}' for step '{$stepId}'.");
    }

    public static function missingCorrelationId(string $stepId): self
    {
        return new self("Step '{$stepId}' has action 'receive' but no correlationId expression.");
    }

    public static function missingReceiveChannelPath(string $stepId): self
    {
        return new self("Step '{$stepId}' has action 'receive' but no channelPath.");
    }

    public static function missingSendChannelPath(string $stepId): self
    {
        return new self("Send step '{$stepId}' has no channelPath.");
    }

    public static function unencodablePayload(string $stepId, Throwable $previous): self
    {
        return new self("Step '{$stepId}' produced an unencodable message payload: {$previous->getMessage()}", 0, $previous);
    }

    public static function unsupportedProtocol(string $protocol, string $stepId): self
    {
        return new self("No AsyncAPI transport registered for protocol '{$protocol}' on step '{$stepId}'.");
    }

    public static function blockingReceiveUnsupported(string $protocol, string $stepId): self
    {
        return new self("Transport for protocol '{$protocol}' on step '{$stepId}' is push-only and requires a correlationId with durable correlation.");
    }

    public static function blockingReceiveDisabled(string $stepId): self
    {
        return new self("Blocking receive is disabled by AsyncApiPolicy on step '{$stepId}'.");
    }
}
