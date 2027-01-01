<?php

declare(strict_types=1);

namespace Alama\Arazzo\Protocol\Mqtt\Transport;

/**
 * Parameters for a single bounded MQTT subscribe-and-receive operation.
 *
 * @internal stays out of the advertised contract; not part of the public API surface
 */
final readonly class MqttSubscribeRequest
{
    public function __construct(
        public string $topicFilter,
        public int $qos,
        public int $timeoutMs,
    ) {}
}
