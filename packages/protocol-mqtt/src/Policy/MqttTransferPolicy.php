<?php

declare(strict_types=1);

namespace Alama\Arazzo\Protocol\Mqtt\Policy;

use Alama\Arazzo\Protocol\Mqtt\Exceptions\InvalidMqttPolicyException;
use Alama\Arazzo\Protocol\Mqtt\Wire\MqttWireString;

/**
 * Immutable wire-transfer bounds governing MQTT maximum packet/payload size,
 * socket connect timeout, default QoS level, keep-alive interval, and TLS peer verification.
 */
final readonly class MqttTransferPolicy
{
    public const int DEFAULT_MAX_BYTES = 1_048_576; // 1 MiB

    public const float DEFAULT_CONNECT_TIMEOUT = 10.0;

    public const int DEFAULT_QOS = 0;

    public const int DEFAULT_KEEP_ALIVE_SECONDS = 30;

    public const bool DEFAULT_VERIFY_PEER = true;

    public function __construct(
        public int $maxBytes = self::DEFAULT_MAX_BYTES,
        public float $connectTimeout = self::DEFAULT_CONNECT_TIMEOUT,
        public int $defaultQos = self::DEFAULT_QOS,
        public int $keepAliveSeconds = self::DEFAULT_KEEP_ALIVE_SECONDS,
        public bool $verifyPeer = self::DEFAULT_VERIFY_PEER,
    ) {
        if ($this->maxBytes < 1) {
            throw InvalidMqttPolicyException::nonPositiveLimit('maxBytes', $this->maxBytes);
        }

        if ($this->maxBytes > MqttWireString::MAX_REMAINING_LENGTH) {
            throw InvalidMqttPolicyException::limitTooLarge('maxBytes', $this->maxBytes, MqttWireString::MAX_REMAINING_LENGTH);
        }

        if (!is_finite($this->connectTimeout)) {
            throw InvalidMqttPolicyException::nonFiniteLimit('connectTimeout', $this->connectTimeout);
        }

        if ($this->connectTimeout <= 0.0) {
            throw InvalidMqttPolicyException::nonPositiveLimit('connectTimeout', $this->connectTimeout);
        }

        if ($this->defaultQos !== 0 && $this->defaultQos !== 1) {
            throw InvalidMqttPolicyException::invalidQos($this->defaultQos);
        }

        if ($this->keepAliveSeconds < 0 || $this->keepAliveSeconds > 65535) {
            throw InvalidMqttPolicyException::invalidKeepAlive($this->keepAliveSeconds);
        }
    }

    public static function default(): self
    {
        return new self();
    }

    public function exceedsMaxBytes(int $byteCount): bool
    {
        return $byteCount > $this->maxBytes;
    }

    public function withMaxBytes(int $maxBytes): self
    {
        return $this->with(maxBytes: $maxBytes);
    }

    public function withConnectTimeout(float $seconds): self
    {
        return $this->with(connectTimeout: $seconds);
    }

    public function withDefaultQos(int $qos): self
    {
        return $this->with(defaultQos: $qos);
    }

    public function withKeepAliveSeconds(int $seconds): self
    {
        return $this->with(keepAliveSeconds: $seconds);
    }

    public function withVerifyPeer(bool $verifyPeer = true): self
    {
        return $this->with(verifyPeer: $verifyPeer);
    }

    private function with(
        ?int $maxBytes = null,
        ?float $connectTimeout = null,
        ?int $defaultQos = null,
        ?int $keepAliveSeconds = null,
        ?bool $verifyPeer = null,
    ): self {
        return new self(
            maxBytes: $maxBytes ?? $this->maxBytes,
            connectTimeout: $connectTimeout ?? $this->connectTimeout,
            defaultQos: $defaultQos ?? $this->defaultQos,
            keepAliveSeconds: $keepAliveSeconds ?? $this->keepAliveSeconds,
            verifyPeer: $verifyPeer ?? $this->verifyPeer,
        );
    }
}
