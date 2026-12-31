<?php

declare(strict_types=1);

namespace Alama\Arazzo\Protocol\Mqtt\Enum;

/**
 * MQTT 3.1.1 control packet types (§2.2.1).
 *
 * @internal stays out of the advertised contract; not part of the public API surface
 */
enum MqttPacketType: int
{
    case Connect = 1;
    case Connack = 2;
    case Publish = 3;
    case Puback = 4;
    case Subscribe = 8;
    case Suback = 9;
    case Unsubscribe = 10;
    case Unsuback = 11;
    case Pingreq = 12;
    case Pingresp = 13;
    case Disconnect = 14;
}
