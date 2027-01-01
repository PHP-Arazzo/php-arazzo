<?php

declare(strict_types=1);

namespace Alama\Arazzo\Protocol\Mqtt\Wire;

/**
 * Immutable MQTT 3.1.1 PUBLISH message payload and delivery metadata.
 *
 * @internal stays out of the advertised contract; not part of the public API surface
 */
final readonly class MqttPublishMessage
{
    public function __construct(
        public string $topic,
        public string $payload,
        public int $qos = 0,
        public bool $retain = false,
        public ?int $packetId = null,
    ) {}
}
