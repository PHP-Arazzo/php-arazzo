<?php

declare(strict_types=1);

namespace Alama\Arazzo\Protocol\Mqtt\Wire;

use Alama\Arazzo\Contracts\Exceptions\TransportException;
use Alama\Arazzo\Protocol\Mqtt\Enum\MqttPacketType;
use Alama\Arazzo\Protocol\Mqtt\Exceptions\MqttPolicyViolationException;
use Alama\Arazzo\Protocol\Mqtt\Exceptions\MqttProtocolException;
use Alama\Arazzo\Protocol\Mqtt\Transport\MqttSocketInterface;

/**
 * Pure-PHP MQTT 3.1.1 binary packet decoder with strict remaining-length and
 * pre-allocation `maxBytes` enforcement.
 *
 * @internal stays out of the advertised contract; not part of the public API surface
 */
final readonly class MqttPacketDecoder
{
    public function readPacket(
        MqttSocketInterface $socket,
        int $maxBytes,
        string $targetUrl,
        ?float $deadline = null,
    ): ?MqttPacket {
        if ($deadline !== null) {
            $remaining = $deadline - microtime(true);
            if ($remaining <= 0.0 || !$socket->waitReadable($remaining)) {
                return null;
            }
        }

        $first = $socket->readExact(1, $deadline);
        if ($first === '') {
            if ($socket->isEof()) {
                throw MqttProtocolException::truncatedPacket(1, 0);
            }

            return null;
        }

        $bodyDeadline = $deadline !== null ? max($deadline, microtime(true) + 1.0) : null;
        $headerByte = ord($first[0]);
        $remainingLen = $this->readRemainingLength($socket, $maxBytes, $targetUrl, $bodyDeadline);
        $body = $remainingLen > 0 ? $socket->readExact($remainingLen, $bodyDeadline) : '';

        if (strlen($body) < $remainingLen) {
            throw MqttProtocolException::truncatedPacket($remainingLen, strlen($body));
        }

        return $this->decodeBody($headerByte, $body);
    }

    public function readRequiredPacket(
        MqttSocketInterface $socket,
        int $maxBytes,
        string $targetUrl,
        float $deadline,
        string $method,
    ): MqttPacket {
        $packet = $this->readPacket($socket, $maxBytes, $targetUrl, $deadline);
        if ($packet === null) {
            throw TransportException::timeout($targetUrl, $method);
        }

        return $packet;
    }

    public function decodeFrame(
        string $frameBytes,
        int $maxBytes = 1_048_576,
        string $targetUrl = 'mqtt://buffer',
    ): MqttPacket {
        $total = strlen($frameBytes);
        if ($total < 2) {
            throw MqttProtocolException::truncatedPacket(2, $total);
        }

        $headerByte = ord($frameBytes[0]);
        [$remainingLen, $lenBytes] = MqttWireString::decodeRemainingLength($frameBytes, 1);

        if ($remainingLen > $maxBytes) {
            throw MqttPolicyViolationException::packetTooLarge($targetUrl, $maxBytes);
        }

        $bodyStart = 1 + $lenBytes;
        $body = substr($frameBytes, $bodyStart, $remainingLen);
        if (strlen($body) < $remainingLen) {
            throw MqttProtocolException::truncatedPacket($remainingLen, strlen($body));
        }

        return $this->decodeBody($headerByte, $body);
    }

    private function readRemainingLength(
        MqttSocketInterface $socket,
        int $maxBytes,
        string $targetUrl,
        ?float $deadline,
    ): int {
        $multiplier = 1;
        $value = 0;

        for ($bytes = 0; $bytes < 4; $bytes++) {
            $chunk = $socket->readExact(1, $deadline);
            if ($chunk === '') {
                throw MqttProtocolException::truncatedPacket(1, 0);
            }

            $byte = ord($chunk[0]);
            $value += ($byte & 0x7F) * $multiplier;

            if ($value > $maxBytes) {
                throw MqttPolicyViolationException::packetTooLarge($targetUrl, $maxBytes);
            }

            if (($byte & 0x80) === 0) {
                return $value;
            }

            $multiplier *= 128;
        }

        throw MqttProtocolException::malformedPacket('remaining length exceeds 4 bytes');
    }

    private function decodeBody(int $headerByte, string $body): MqttPacket
    {
        $rawType = ($headerByte >> 4) & 0x0F;
        $flags = $headerByte & 0x0F;
        $type = MqttPacketType::tryFrom($rawType)
            ?? throw MqttProtocolException::malformedPacket("unknown MQTT packet type {$rawType}");

        return match ($type) {
            MqttPacketType::Connack => $this->decodeConnack($flags, $body),
            MqttPacketType::Publish => $this->decodePublish($flags, $body),
            MqttPacketType::Puback, MqttPacketType::Unsuback => $this->decodeAckPacketId($type, $flags, $body),
            MqttPacketType::Suback => $this->decodeSuback($flags, $body),
            MqttPacketType::Pingresp => new MqttPacket($type, $flags),
            default => new MqttPacket($type, $flags),
        };
    }

    private function decodeConnack(int $flags, string $body): MqttPacket
    {
        if (strlen($body) !== 2) {
            throw MqttProtocolException::malformedPacket('CONNACK remaining length must be 2');
        }

        return new MqttPacket(
            type: MqttPacketType::Connack,
            flags: $flags,
            returnCode: ord($body[1]),
        );
    }

    private function decodePublish(int $flags, string $body): MqttPacket
    {
        $qos = ($flags >> 1) & 0x03;
        if ($qos > 2) {
            throw MqttProtocolException::malformedPacket("invalid PUBLISH QoS {$qos}");
        }

        $retain = ($flags & 0x01) === 1;
        $bodyLen = strlen($body);
        [$topic, $offset] = MqttWireString::decodeString($body, 0, $bodyLen);
        $packetId = null;

        if ($qos > 0) {
            if ($offset + 2 > $bodyLen) {
                throw MqttProtocolException::truncatedPacket($offset + 2, $bodyLen);
            }
            $packetId = MqttWireString::unpackUint16(substr($body, $offset, 2));
            $offset += 2;
        }

        $publish = new MqttPublishMessage(
            topic: $topic,
            payload: substr($body, $offset),
            qos: $qos,
            retain: $retain,
            packetId: $packetId,
        );

        return new MqttPacket(MqttPacketType::Publish, $flags, $packetId, null, $publish);
    }

    private function decodeAckPacketId(MqttPacketType $type, int $flags, string $body): MqttPacket
    {
        if (strlen($body) !== 2) {
            throw MqttProtocolException::malformedPacket("{$type->name} remaining length must be 2");
        }

        $packetId = MqttWireString::unpackUint16($body);

        return new MqttPacket($type, $flags, $packetId);
    }

    private function decodeSuback(int $flags, string $body): MqttPacket
    {
        if (strlen($body) < 3) {
            throw MqttProtocolException::truncatedPacket(3, strlen($body));
        }

        $packetId = MqttWireString::unpackUint16(substr($body, 0, 2));
        $returnCode = ord($body[2]);

        return new MqttPacket(MqttPacketType::Suback, $flags, $packetId, $returnCode);
    }
}
