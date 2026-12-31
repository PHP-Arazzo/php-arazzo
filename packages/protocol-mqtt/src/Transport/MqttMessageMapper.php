<?php

declare(strict_types=1);

namespace Alama\Arazzo\Protocol\Mqtt\Transport;

use Alama\Arazzo\Contracts\Async\AsyncChannelTarget;
use Alama\Arazzo\Contracts\Async\AsyncInboundMessage;
use Alama\Arazzo\Contracts\Async\AsyncOutboundMessage;
use Alama\Arazzo\Contracts\Async\AsyncReceiveRequest;
use Alama\Arazzo\Contracts\Async\AsyncSendReceipt;
use Alama\Arazzo\Contracts\Policy\SourcePolicy;
use Alama\Arazzo\Protocol\Mqtt\Exceptions\MqttPolicyViolationException;
use Alama\Arazzo\Protocol\Mqtt\Exceptions\MqttProtocolException;
use Alama\Arazzo\Protocol\Mqtt\Policy\MqttPolicy;
use Alama\Arazzo\Protocol\Mqtt\Wire\MqttConnectOptions;
use Alama\Arazzo\Protocol\Mqtt\Wire\MqttPublishMessage;

/**
 * Translates AsyncAPI transport DTOs and {@see SourcePolicy} overrides/credentials
 * into MQTT 3.1.1 wire messages and back.
 *
 * @internal stays out of the advertised contract; not part of the public API surface
 */
final readonly class MqttMessageMapper
{
    public function resolveBrokerUri(AsyncChannelTarget $target, ?SourcePolicy $sourcePolicy): string
    {
        $override = $sourcePolicy?->server();
        if ($sourcePolicy !== null && $override !== null && trim($override) !== '') {
            return self::substituteServerVariables($override, $sourcePolicy->serverVariables());
        }

        if ($target->brokerUri !== null && trim($target->brokerUri) !== '') {
            return rtrim(trim($target->brokerUri), '/');
        }

        $authority = self::extractAuthority($target->targetUrl);
        if ($authority !== null) {
            return $authority;
        }

        throw MqttProtocolException::invalidMessage(
            "cannot resolve MQTT broker URI from target '{$target->targetUrl}'",
        );
    }

    public function resolveTopic(AsyncChannelTarget $target): string
    {
        $rawTopic = $target->channelAddress !== ''
            ? $target->channelAddress
            : (string) parse_url($target->targetUrl, PHP_URL_PATH);

        $topic = ltrim($rawTopic, '/');
        if ($topic === '') {
            throw MqttProtocolException::invalidMessage('MQTT topic must not be empty');
        }

        return $topic;
    }

    public function buildConnectOptions(?SourcePolicy $sourcePolicy, MqttPolicy $policy): MqttConnectOptions
    {
        [$username, $password] = self::extractCredentials($sourcePolicy);

        return MqttConnectOptions::generated(
            username: $username,
            password: $password,
            keepAlive: $policy->keepAliveSeconds,
        );
    }

    public function buildPublishMessage(
        AsyncOutboundMessage $message,
        string $topic,
        string $brokerUri,
        MqttPolicy $policy,
    ): MqttPublishMessage {
        $mqttBindings = MqttPayloadCodec::extractMqttBindings($message->envelope->bindings);
        $qos = MqttPayloadCodec::resolveQos($mqttBindings, $policy->defaultQos);
        $retain = (bool) ($mqttBindings['retain'] ?? false);
        $bytes = MqttPayloadCodec::encodePayload($message->envelope->payload);

        if ($policy->transfer->exceedsMaxBytes(strlen($bytes))) {
            throw MqttPolicyViolationException::packetTooLarge($brokerUri, $policy->maxBytes);
        }

        return new MqttPublishMessage(
            topic: $topic,
            payload: $bytes,
            qos: $qos,
            retain: $retain,
            packetId: $qos === 1 ? 1 : null,
        );
    }

    public function resolveReceiveQos(AsyncReceiveRequest $request, MqttPolicy $policy): int
    {
        return MqttPayloadCodec::resolveQos(
            MqttPayloadCodec::extractMqttBindings($request->bindings),
            $policy->defaultQos,
        );
    }

    public function toSendReceipt(AsyncOutboundMessage $message, MqttPublishMessage $published): AsyncSendReceipt
    {
        return new AsyncSendReceipt(
            statusCode: 200,
            headers: [
                'mqtt.topic' => $published->topic,
                'mqtt.qos' => (string) $published->qos,
                'mqtt.retain' => $published->retain ? 'true' : 'false',
            ],
            payload: is_array($message->envelope->payload)
                ? $message->envelope->payload
                : $published->payload,
        );
    }

    public function toInboundMessage(MqttPublishMessage $publish): AsyncInboundMessage
    {
        [$decoded, $contentType] = MqttPayloadCodec::decodePayload($publish->payload);

        return new AsyncInboundMessage(
            payload: $decoded,
            headers: [
                'mqtt.topic' => $publish->topic,
                'mqtt.qos' => (string) $publish->qos,
                'mqtt.retain' => $publish->retain ? 'true' : 'false',
            ],
            contentType: $contentType,
            rawBody: $publish->payload,
        );
    }

    /**
     * @param  array<string, string>  $variables
     */
    private static function substituteServerVariables(string $override, array $variables): string
    {
        $resolved = trim($override);
        foreach ($variables as $name => $value) {
            $resolved = str_replace('{'.$name.'}', $value, $resolved);
        }

        return rtrim($resolved, '/');
    }

    private static function extractAuthority(string $targetUrl): ?string
    {
        $scheme = parse_url($targetUrl, PHP_URL_SCHEME);
        $host = parse_url($targetUrl, PHP_URL_HOST);
        if (!is_string($scheme) || $scheme === '' || !is_string($host) || $host === '') {
            return null;
        }

        $port = parse_url($targetUrl, PHP_URL_PORT);

        return strtolower($scheme).'://'.$host.(is_int($port) ? ':'.$port : '');
    }

    /**
     * @return array{0: ?string, 1: ?string}
     */
    private static function extractCredentials(?SourcePolicy $sourcePolicy): array
    {
        if ($sourcePolicy === null) {
            return [null, null];
        }

        foreach ($sourcePolicy->credentials as $credential) {
            if ($credential->username !== null) {
                return [$credential->username, $credential->password];
            }
        }

        foreach ($sourcePolicy->credentials as $credential) {
            if ($credential->value !== null) {
                return [$credential->value, null];
            }
        }

        return [null, null];
    }
}
