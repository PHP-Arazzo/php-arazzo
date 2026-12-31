<?php

declare(strict_types=1);

namespace Alama\Arazzo\Protocol\AsyncApi\Policy;

use Alama\Arazzo\Protocol\AsyncApi\Exceptions\InvalidAsyncApiPolicyException;

/**
 * Immutable AsyncAPI protocol execution policy governing default blocking
 * receive timeouts and whether blocking receive transports are permitted.
 */
final readonly class AsyncApiPolicy
{
    public const int DEFAULT_RECEIVE_TIMEOUT_MS = 30_000;

    public const bool DEFAULT_ALLOW_BLOCKING = true;

    public function __construct(
        public int $receiveTimeoutMs = self::DEFAULT_RECEIVE_TIMEOUT_MS,
        public bool $allowBlocking = self::DEFAULT_ALLOW_BLOCKING,
    ) {
        if ($this->receiveTimeoutMs < 1) {
            throw InvalidAsyncApiPolicyException::nonPositiveTimeout($this->receiveTimeoutMs);
        }
    }

    public static function default(): self
    {
        return new self();
    }

    public function withDefaultReceiveTimeoutMs(int $timeoutMs): self
    {
        return $this->with(receiveTimeoutMs: $timeoutMs);
    }

    public function withAllowBlockingReceive(bool $allow = true): self
    {
        return $this->with(allowBlocking: $allow);
    }

    private function with(?int $receiveTimeoutMs = null, ?bool $allowBlocking = null): self
    {
        return new self(
            receiveTimeoutMs: $receiveTimeoutMs ?? $this->receiveTimeoutMs,
            allowBlocking: $allowBlocking ?? $this->allowBlocking,
        );
    }
}
