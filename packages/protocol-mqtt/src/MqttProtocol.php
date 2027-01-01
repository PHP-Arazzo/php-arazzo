<?php

declare(strict_types=1);

namespace Alama\Arazzo\Protocol\Mqtt;

use Alama\Arazzo\Protocol\Mqtt\Plugins\AsyncTransport\MqttAsyncTransport;
use Alama\Arazzo\Protocol\Mqtt\Policy\MqttPolicy;
use Psr\Log\LoggerInterface;

/**
 * Public entry-point facade for configuring and constructing the zero-vendor
 * pure-PHP MQTT 3.1.1 AsyncAPI wire transport plugin.
 */
final readonly class MqttProtocol
{
    private function __construct(
        private MqttPolicy $policy,
        private ?LoggerInterface $logger = null,
    ) {}

    public static function make(
        ?MqttPolicy $policy = null,
        ?LoggerInterface $logger = null,
    ): self {
        return new self(
            policy: $policy ?? MqttPolicy::default(),
            logger: $logger,
        );
    }

    public function withPolicy(MqttPolicy $policy): self
    {
        return new self($policy, $this->logger);
    }

    public function withLogger(?LoggerInterface $logger): self
    {
        return new self($this->policy, $logger);
    }

    public function transport(): MqttAsyncTransport
    {
        return MqttAsyncTransport::make($this->policy, $this->logger);
    }
}
