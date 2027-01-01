<?php

declare(strict_types=1);

namespace Alama\Arazzo\Protocol\Mqtt\Wire;

use Alama\Arazzo\Protocol\Mqtt\Enum\MqttPacketType;
use Alama\Arazzo\Protocol\Mqtt\Exceptions\MqttProtocolException;

/**
 * Pure-PHP MQTT 3.1.1 binary packet encoder.
 *
 * @internal stays out of the advertised contract; not part of the public API surface
 */
final readonly class MqttPacketEncoder
{
    public function encodeConnect(MqttConnectOptions $options): string
    {
        $flags = $options->cleanSession ? 0x02 : 0x00;
        $payload = MqttWireString::encodeString($options->clientId);

        if ($options->username !== null) {
            $flags |= 0x80;
            $payload .= MqttWireString::encodeString($options->username);
        }

        if ($options->password !== null) {
            if ($options->username === null) {
                throw MqttProtocolException::invalidMessage('MQTT 3.1.1 requires a username when password is set');
            }
            $flags |= 0x40;
            $payload .= MqttWireString::encodeBinary($options->password);
        }

        $header = MqttWireString::encodeString('MQTT')
            ."\x04"
            .chr($flags)
            .pack('n', $options->keepAlive);

        return $this->frame(MqttPacketType::Connect, 0x00, $header.$payload);
    }

    public function encodePublish(MqttPublishMessage $message): string
    {
        if ($message->topic === '') {
            throw MqttProtocolException::invalidMessage('MQTT publish topic must not be empty');
        }

        if ($message->qos !== 0 && $message->qos !== 1) {
            throw MqttProtocolException::invalidMessage("Unsupported MQTT QoS level {$message->qos}");
        }

        $flags = ($message->qos << 1) | ($message->retain ? 0x01 : 0x00);
        $body = MqttWireString::encodeString($message->topic);

        if ($message->qos === 1) {
            $packetId = $message->packetId ?? 1;
            if ($packetId < 1 || $packetId > 65535) {
                throw MqttProtocolException::invalidMessage("Invalid QoS 1 packet identifier {$packetId}");
            }
            $body .= pack('n', $packetId);
        }

        return $this->frame(MqttPacketType::Publish, $flags, $body.$message->payload);
    }

    public function encodePuback(int $packetId): string
    {
        return $this->frame(MqttPacketType::Puback, 0x00, pack('n', $packetId));
    }

    public function encodeSubscribe(int $packetId, string $topicFilter, int $qos = 0): string
    {
        if ($topicFilter === '') {
            throw MqttProtocolException::invalidMessage('MQTT subscribe topic filter must not be empty');
        }

        if ($qos !== 0 && $qos !== 1) {
            throw MqttProtocolException::invalidMessage("Unsupported MQTT subscribe QoS level {$qos}");
        }

        $body = pack('n', $packetId)
            .MqttWireString::encodeString($topicFilter)
            .chr($qos);

        return $this->frame(MqttPacketType::Subscribe, 0x02, $body);
    }

    public function encodeUnsubscribe(int $packetId, string $topicFilter): string
    {
        $body = pack('n', $packetId).MqttWireString::encodeString($topicFilter);

        return $this->frame(MqttPacketType::Unsubscribe, 0x02, $body);
    }

    public function encodePingreq(): string
    {
        return $this->frame(MqttPacketType::Pingreq, 0x00, '');
    }

    public function encodeDisconnect(): string
    {
        return $this->frame(MqttPacketType::Disconnect, 0x00, '');
    }

    private function frame(MqttPacketType $type, int $flags, string $body): string
    {
        $fixed = chr(($type->value << 4) | ($flags & 0x0F));

        return $fixed.MqttWireString::encodeRemainingLength(strlen($body)).$body;
    }
}
