<?php

declare(strict_types=1);

namespace Alama\Arazzo\Protocol\Http\Policy;

use Alama\Arazzo\Protocol\Http\Exceptions\InvalidHttpPolicyException;

/**
 * Immutable wire-transfer bounds value object governing maximum response
 * payload size, socket connect timeout (in seconds), total request timeout
 * (in seconds), and explicit opt-in for non-Guzzle PSR-18 clients that cannot
 * enforce transport-level safety options.
 */
final readonly class TransferPolicy
{
    public const int DEFAULT_MAX_RESPONSE_BYTES = 10_485_760; // 10 MiB

    public const float DEFAULT_CONNECT_TIMEOUT = 10.0;

    public const float DEFAULT_TOTAL_TIMEOUT = 30.0;

    public const bool DEFAULT_ALLOW_UNSAFE_CLIENT = false;

    public function __construct(
        public int $maxResponseBytes = self::DEFAULT_MAX_RESPONSE_BYTES,
        public float $connectTimeout = self::DEFAULT_CONNECT_TIMEOUT,
        public float $totalTimeout = self::DEFAULT_TOTAL_TIMEOUT,
        public bool $allowUnsafeClient = self::DEFAULT_ALLOW_UNSAFE_CLIENT,
    ) {
        if ($this->maxResponseBytes < 1) {
            throw InvalidHttpPolicyException::nonPositiveLimit('maxResponseBytes', $this->maxResponseBytes);
        }

        if ($this->connectTimeout <= 0.0) {
            throw InvalidHttpPolicyException::nonPositiveLimit('connectTimeout', $this->connectTimeout);
        }

        if ($this->totalTimeout <= 0.0) {
            throw InvalidHttpPolicyException::nonPositiveLimit('totalTimeout', $this->totalTimeout);
        }

        if ($this->totalTimeout < $this->connectTimeout) {
            throw InvalidHttpPolicyException::totalBelowConnectTimeout($this->totalTimeout, $this->connectTimeout);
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

    public function withTotalTimeout(float $seconds): self
    {
        return $this->with(totalTimeout: $seconds);
    }

    public function withAllowUnsafeClient(bool $allowUnsafeClient = true): self
    {
        return $this->with(allowUnsafeClient: $allowUnsafeClient);
    }

    private function with(
        ?int $maxResponseBytes = null,
        ?float $connectTimeout = null,
        ?float $totalTimeout = null,
        ?bool $allowUnsafeClient = null,
    ): self {
        return new self(
            maxResponseBytes: $maxResponseBytes ?? $this->maxResponseBytes,
            connectTimeout: $connectTimeout ?? $this->connectTimeout,
            totalTimeout: $totalTimeout ?? $this->totalTimeout,
            allowUnsafeClient: $allowUnsafeClient ?? $this->allowUnsafeClient,
        );
    }
}
