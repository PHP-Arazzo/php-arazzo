<?php

declare(strict_types=1);

namespace Alama\Arazzo\Protocol\Mqtt\Transport;

use Alama\Arazzo\Contracts\Async\AsyncInboundMessage;
use Alama\Arazzo\Contracts\Async\AsyncOutboundMessage;
use Alama\Arazzo\Contracts\Async\AsyncReceiveRequest;
use Alama\Arazzo\Contracts\Async\AsyncSendReceipt;
use Alama\Arazzo\Protocol\Mqtt\Policy\MqttPolicy;
use Alama\Arazzo\Protocol\Mqtt\Security\MqttOutboundSafetyGuard;
use Psr\Log\LoggerInterface;

/**
 * Coordinates SSRF validation, IP pinning, MQTT wire client dispatch, and
 * structured logging for {@see MqttAsyncTransport}.
 *
 * @internal stays out of the advertised contract; not part of the public API surface
 */
final readonly class MqttTransportDispatcher
{
    public function __construct(
        private MqttPolicy $policy,
        private MqttOutboundSafetyGuard $guard = new MqttOutboundSafetyGuard(),
        private MqttClient $client = new MqttClient(),
        private MqttMessageMapper $mapper = new MqttMessageMapper(),
        private ?LoggerInterface $logger = null,
    ) {}

    public function withPolicy(MqttPolicy $policy): self
    {
        return new self($policy, $this->guard, $this->client, $this->mapper, $this->logger);
    }

    public function withLogger(?LoggerInterface $logger): self
    {
        return new self($this->policy, $this->guard, $this->client, $this->mapper, $logger);
    }

    public function withGuard(MqttOutboundSafetyGuard $guard): self
    {
        return new self($this->policy, $guard, $this->client, $this->mapper, $this->logger);
    }

    public function withConnector(MqttSocketConnector $connector): self
    {
        return new self($this->policy, $this->guard, $this->client->withConnector($connector), $this->mapper, $this->logger);
    }

    public function send(AsyncOutboundMessage $message): AsyncSendReceipt
    {
        $brokerUri = $this->mapper->resolveBrokerUri($message->target, $message->sourcePolicy);
        $topic = $this->mapper->resolveTopic($message->target);
        $effectivePolicy = self::applyOutboundTimeout($this->policy, $message->timeoutSeconds);
        $published = $this->mapper->buildPublishMessage($message, $topic, $brokerUri, $effectivePolicy);
        $endpoint = $this->guard->assertTargetAllowed($brokerUri, $effectivePolicy);
        $connect = $this->mapper->buildConnectOptions($message->sourcePolicy, $effectivePolicy);

        $this->client->publish($endpoint, $connect, $published, $effectivePolicy);
        $this->logger?->info('MQTT message published', [
            'broker' => $brokerUri,
            'topic' => $topic,
            'qos' => $published->qos,
            'retain' => $published->retain,
        ]);

        return $this->mapper->toSendReceipt($message, $published);
    }

    public function receive(AsyncReceiveRequest $request): ?AsyncInboundMessage
    {
        $brokerUri = $this->mapper->resolveBrokerUri($request->target, $request->sourcePolicy);
        $topic = $this->mapper->resolveTopic($request->target);
        $qos = $this->mapper->resolveReceiveQos($request, $this->policy);
        $endpoint = $this->guard->assertTargetAllowed($brokerUri, $this->policy);
        $connect = $this->mapper->buildConnectOptions($request->sourcePolicy, $this->policy);

        $publish = $this->client->subscribeOnce(
            $endpoint,
            $connect,
            new MqttSubscribeRequest($topic, $qos, $request->timeoutMs),
            $this->policy,
        );

        if ($publish === null) {
            $this->logger?->debug('MQTT receive timed out', [
                'broker' => $brokerUri,
                'topic' => $topic,
                'timeout_ms' => $request->timeoutMs,
            ]);

            return null;
        }

        $this->logger?->info('MQTT message received', [
            'broker' => $brokerUri,
            'topic' => $publish->topic,
            'qos' => $publish->qos,
            'retain' => $publish->retain,
        ]);

        return $this->mapper->toInboundMessage($publish);
    }

    private static function applyOutboundTimeout(MqttPolicy $policy, ?float $timeoutSeconds): MqttPolicy
    {
        if ($timeoutSeconds === null || $timeoutSeconds <= 0.0) {
            return $policy;
        }

        return $policy->withConnectTimeoutSeconds(min($policy->connectTimeout, $timeoutSeconds));
    }
}
