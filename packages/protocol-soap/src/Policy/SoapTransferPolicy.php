<?php

declare(strict_types=1);

namespace Alama\Arazzo\Protocol\Soap\Policy;

use Alama\Arazzo\Protocol\Soap\Exceptions\InvalidSoapPolicyException;

/**
 * Immutable wire-transfer bounds governing SOAP maximum response payload size,
 * connect timeout, total request timeout, and explicit opt-in for non-Guzzle
 * PSR-18 clients or non-cURL handlers that cannot enforce transport controls.
 */
final readonly class SoapTransferPolicy
{
    public const int DEFAULT_MAX_RESPONSE_BYTES = 10_485_760; // 10 MiB

    public const float DEFAULT_CONNECT_TIMEOUT = 10.0;

    public const float DEFAULT_TIMEOUT_SECONDS = 30.0;

    public const bool DEFAULT_ALLOW_UNSAFE_CLIENT = false;

    public function __construct(
        public int $maxResponseBytes = self::DEFAULT_MAX_RESPONSE_BYTES,
        public float $connectTimeout = self::DEFAULT_CONNECT_TIMEOUT,
        public float $timeoutSeconds = self::DEFAULT_TIMEOUT_SECONDS,
        public bool $allowUnsafeClient = self::DEFAULT_ALLOW_UNSAFE_CLIENT,
    ) {
        if ($this->maxResponseBytes < 1) {
            throw InvalidSoapPolicyException::nonPositiveLimit('maxResponseBytes', $this->maxResponseBytes);
        }

        if ($this->connectTimeout <= 0.0) {
            throw InvalidSoapPolicyException::nonPositiveLimit('connectTimeout', $this->connectTimeout);
        }

        if ($this->timeoutSeconds <= 0.0) {
            throw InvalidSoapPolicyException::nonPositiveLimit('timeoutSeconds', $this->timeoutSeconds);
        }

        if ($this->timeoutSeconds < $this->connectTimeout) {
            throw InvalidSoapPolicyException::timeoutBelowConnect($this->timeoutSeconds, $this->connectTimeout);
        }
    }

    public static function default(): self
    {
        return new self();
    }

    public function exceedsResponseCap(int $byteCount): bool
    {
        return $byteCount > $this->maxResponseBytes;
    }

    public function withMaxResponseBytes(int $maxResponseBytes): self
    {
        return $this->with(maxResponseBytes: $maxResponseBytes);
    }

    public function withConnectTimeout(float $seconds): self
    {
        return $this->with(connectTimeout: $seconds);
    }

    public function withTimeoutSeconds(float $seconds): self
    {
        return $this->with(timeoutSeconds: $seconds);
    }

    public function withAllowUnsafeClient(bool $allowUnsafeClient = true): self
    {
        return $this->with(allowUnsafeClient: $allowUnsafeClient);
    }

    private function with(
        ?int $maxResponseBytes = null,
        ?float $connectTimeout = null,
        ?float $timeoutSeconds = null,
        ?bool $allowUnsafeClient = null,
    ): self {
        return new self(
            maxResponseBytes: $maxResponseBytes ?? $this->maxResponseBytes,
            connectTimeout: $connectTimeout ?? $this->connectTimeout,
            timeoutSeconds: $timeoutSeconds ?? $this->timeoutSeconds,
            allowUnsafeClient: $allowUnsafeClient ?? $this->allowUnsafeClient,
        );
    }
}
