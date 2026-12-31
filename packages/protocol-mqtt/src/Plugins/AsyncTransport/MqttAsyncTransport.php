<?php

declare(strict_types=1);

namespace Alama\Arazzo\Protocol\Mqtt\Plugins\AsyncTransport;

use Alama\Arazzo\Contracts\Async\AsyncInboundMessage;
use Alama\Arazzo\Contracts\Async\AsyncOutboundMessage;
use Alama\Arazzo\Contracts\Async\AsyncReceiveRequest;
use Alama\Arazzo\Contracts\Async\AsyncSendReceipt;
use Alama\Arazzo\Contracts\Async\AsyncTransportCapabilities;
use Alama\Arazzo\Contracts\Attributes\AsAsyncTransportPlugin;
use Alama\Arazzo\Contracts\Interfaces\AsyncTransportPluginInterface;
use Alama\Arazzo\Protocol\Mqtt\Policy\MqttPolicy;
use Alama\Arazzo\Protocol\Mqtt\Security\MqttOutboundSafetyGuard;
use Alama\Arazzo\Protocol\Mqtt\Transport\MqttSocketConnector;
use Alama\Arazzo\Protocol\Mqtt\Transport\MqttTransportDispatcher;
use Psr\Log\LoggerInterface;

/**
 * Pure-PHP MQTT 3.1.1 wire transport plugin for AsyncAPI channels (`mqtt://`,
 * `mqtts://`) with SSRF IP pinning, QoS 0/1, retained message delivery, and
 * bounded blocking receive timeouts.
 */
#[AsAsyncTransportPlugin(['mqtt', 'mqtts'])]
final readonly class MqttAsyncTransport implements AsyncTransportPluginInterface
{
    public function __construct(
        private MqttTransportDispatcher $dispatcher,
    ) {}

    public static function make(
        ?MqttPolicy $policy = null,
        ?LoggerInterface $logger = null,
    ): self {
        return new self(new MqttTransportDispatcher(
            policy: $policy ?? MqttPolicy::default(),
            logger: $logger,
        ));
    }

    public function withPolicy(MqttPolicy $policy): self
    {
        return new self($this->dispatcher->withPolicy($policy));
    }

    public function withLogger(?LoggerInterface $logger): self
    {
        return new self($this->dispatcher->withLogger($logger));
    }

    public function withGuard(MqttOutboundSafetyGuard $guard): self
    {
        return new self($this->dispatcher->withGuard($guard));
    }

    public function withConnector(MqttSocketConnector $connector): self
    {
        return new self($this->dispatcher->withConnector($connector));
    }

    public function name(): string
    {
        return 'mqtt-async';
    }

    public function priority(): int
    {
        return 0;
    }

    /**
     * @return list<string>
     */
    public function protocols(): array
    {
        return ['mqtt', 'mqtts'];
    }

    public function supportsProtocol(string $protocol): bool
    {
        return in_array(strtolower(trim($protocol)), ['mqtt', 'mqtts'], true);
    }

    public function capabilities(): AsyncTransportCapabilities
    {
        return new AsyncTransportCapabilities(
            blockingReceive: true,
            retainedMessages: true,
        );
    }

    public function send(AsyncOutboundMessage $message): AsyncSendReceipt
    {
        return $this->dispatcher->send($message);
    }

    public function receive(AsyncReceiveRequest $request): ?AsyncInboundMessage
    {
        return $this->dispatcher->receive($request);
    }
}
