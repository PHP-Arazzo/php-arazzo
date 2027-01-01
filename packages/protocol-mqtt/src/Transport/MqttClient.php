<?php

declare(strict_types=1);

namespace Alama\Arazzo\Protocol\Mqtt\Transport;

use Alama\Arazzo\Protocol\Mqtt\Enum\MqttPacketType;
use Alama\Arazzo\Protocol\Mqtt\Exceptions\MqttProtocolException;
use Alama\Arazzo\Protocol\Mqtt\Policy\MqttPolicy;
use Alama\Arazzo\Protocol\Mqtt\Security\PinnedBrokerEndpoint;
use Alama\Arazzo\Protocol\Mqtt\Wire\MqttConnectOptions;
use Alama\Arazzo\Protocol\Mqtt\Wire\MqttPacket;
use Alama\Arazzo\Protocol\Mqtt\Wire\MqttPacketDecoder;
use Alama\Arazzo\Protocol\Mqtt\Wire\MqttPacketEncoder;
use Alama\Arazzo\Protocol\Mqtt\Wire\MqttPublishMessage;
use Throwable;

/**
 * Pure-PHP MQTT 3.1.1 protocol session client driving CONNECT, PUBLISH, PUBACK,
 * SUBSCRIBE, SUBACK, UNSUBSCRIBE, and DISCONNECT over {@see MqttSocketInterface}.
 *
 * @internal stays out of the advertised contract; not part of the public API surface
 */
final readonly class MqttClient
{
    public function __construct(
        private MqttSocketConnector $connector = new MqttSocketConnector(),
        private MqttPacketEncoder $encoder = new MqttPacketEncoder(),
        private MqttPacketDecoder $decoder = new MqttPacketDecoder(),
    ) {}

    public function withConnector(MqttSocketConnector $connector): self
    {
        return new self($connector, $this->encoder, $this->decoder);
    }

    public function publish(
        PinnedBrokerEndpoint $endpoint,
        MqttConnectOptions $connect,
        MqttPublishMessage $message,
        MqttPolicy $policy,
    ): void {
        $socket = $this->connector->connect($endpoint, $policy->connectTimeout);
        $uri = $endpoint->socketUri();
        $deadline = microtime(true) + $policy->connectTimeout;

        try {
            $this->handshake($socket, $connect, $policy->maxBytes, $uri, $deadline);
            $socket->write($this->encoder->encodePublish($message));

            if ($message->qos === 1 && $message->packetId !== null) {
                $this->awaitPuback($socket, $message->packetId, $policy->maxBytes, $uri, $deadline);
            }

            $this->gracefulDisconnect($socket);
        } finally {
            $socket->close();
        }
    }

    public function subscribeOnce(
        PinnedBrokerEndpoint $endpoint,
        MqttConnectOptions $connect,
        MqttSubscribeRequest $request,
        MqttPolicy $policy,
    ): ?MqttPublishMessage {
        $socket = $this->connector->connect($endpoint, $policy->connectTimeout);
        $uri = $endpoint->socketUri();
        $connectDeadline = microtime(true) + $policy->connectTimeout;
        $subscribed = false;

        try {
            $this->handshake($socket, $connect, $policy->maxBytes, $uri, $connectDeadline);

            $packetId = 1;
            $socket->write($this->encoder->encodeSubscribe($packetId, $request->topicFilter, $request->qos));

            $deadline = microtime(true) + (max(0, $request->timeoutMs) / 1000.0);
            [$publish, $subscribed] = $this->awaitSubscribedPublish(
                $socket,
                $request,
                $policy->maxBytes,
                $uri,
                $deadline,
            );

            $this->gracefulUnsubscribe($socket, $subscribed, $packetId, $request->topicFilter);
            $this->gracefulDisconnect($socket);

            return $publish;
        } finally {
            $socket->close();
        }
    }

    private function handshake(
        MqttSocketInterface $socket,
        MqttConnectOptions $connect,
        int $maxBytes,
        string $uri,
        float $deadline,
    ): void {
        $socket->write($this->encoder->encodeConnect($connect));
        $packet = $this->decoder->readRequiredPacket($socket, $maxBytes, $uri, $deadline, 'CONNACK');

        if ($packet->type !== MqttPacketType::Connack) {
            throw MqttProtocolException::unexpectedPacket('CONNACK', $packet->type->value);
        }

        if ($packet->returnCode !== 0x00) {
            throw MqttProtocolException::connectionRefused($packet->returnCode ?? 0xFF);
        }
    }

    private function awaitPuback(
        MqttSocketInterface $socket,
        int $packetId,
        int $maxBytes,
        string $uri,
        float $deadline,
    ): void {
        $packet = $this->decoder->readRequiredPacket($socket, $maxBytes, $uri, $deadline, 'PUBACK');

        if ($packet->type !== MqttPacketType::Puback || $packet->packetId !== $packetId) {
            throw MqttProtocolException::unexpectedPacket('PUBACK', $packet->type->value);
        }
    }

    /**
     * @return array{0: ?MqttPublishMessage, 1: bool}
     */
    private function awaitSubscribedPublish(
        MqttSocketInterface $socket,
        MqttSubscribeRequest $request,
        int $maxBytes,
        string $uri,
        float $deadline,
    ): array {
        $subscribed = false;
        $buffered = null;

        while (microtime(true) < $deadline) {
            $packet = $this->decoder->readPacket($socket, $maxBytes, $uri, $deadline);
            if ($packet === null) {
                break;
            }

            if ($packet->type === MqttPacketType::Suback) {
                $subscribed = $this->handleSuback($packet, $request->topicFilter);
                if ($buffered !== null) {
                    return [$buffered, true];
                }

                continue;
            }

            if ($packet->type === MqttPacketType::Publish && $packet->publish !== null) {
                $this->acknowledgeQos1($socket, $packet->publish);
                if ($subscribed) {
                    return [$packet->publish, true];
                }
                $buffered ??= $packet->publish;
            }
        }

        return [null, $subscribed];
    }

    private function handleSuback(MqttPacket $packet, string $topicFilter): bool
    {
        if ($packet->returnCode === 0x80) {
            throw MqttProtocolException::subscriptionRejected($topicFilter);
        }

        return true;
    }

    private function acknowledgeQos1(MqttSocketInterface $socket, MqttPublishMessage $publish): void
    {
        if ($publish->qos === 1 && $publish->packetId !== null) {
            $socket->write($this->encoder->encodePuback($publish->packetId));
        }
    }

    private function gracefulUnsubscribe(
        MqttSocketInterface $socket,
        bool $subscribed,
        int $packetId,
        string $topicFilter,
    ): void {
        if (!$subscribed) {
            return;
        }

        try {
            $socket->write($this->encoder->encodeUnsubscribe($packetId, $topicFilter));
        } catch (Throwable) {
            // Best-effort cleanup when peer already closed.
        }
    }

    private function gracefulDisconnect(MqttSocketInterface $socket): void
    {
        try {
            $socket->write($this->encoder->encodeDisconnect());
        } catch (Throwable) {
            // Best-effort cleanup when peer already closed.
        }
    }
}
