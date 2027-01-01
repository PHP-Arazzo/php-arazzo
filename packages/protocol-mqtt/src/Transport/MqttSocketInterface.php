<?php

declare(strict_types=1);

namespace Alama\Arazzo\Protocol\Mqtt\Transport;

/**
 * Low-level stream socket seam enabling deterministic in-memory socket-pair
 * testing without a live MQTT broker.
 *
 * @internal stays out of the advertised contract; not part of the public API surface
 */
interface MqttSocketInterface
{
    public function write(string $bytes): void;

    public function readExact(int $length, ?float $deadline = null): string;

    public function waitReadable(float $timeoutSeconds): bool;

    public function isEof(): bool;

    public function close(): void;
}
