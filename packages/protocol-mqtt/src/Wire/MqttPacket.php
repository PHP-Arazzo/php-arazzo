<?php

declare(strict_types=1);

namespace Alama\Arazzo\Protocol\Mqtt\Wire;

use Alama\Arazzo\Protocol\Mqtt\Enum\MqttPacketType;

/**
 * Decoded MQTT 3.1.1 control packet representation.
 *
 * @internal stays out of the advertised contract; not part of the public API surface
 */
final readonly class MqttPacket
{
    public function __construct(
        public MqttPacketType $type,
        public int $flags = 0,
        public ?int $packetId = null,
        public ?int $returnCode = null,
        public ?MqttPublishMessage $publish = null,
    ) {}
}
