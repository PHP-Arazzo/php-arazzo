<?php

declare(strict_types=1);

namespace Alama\Arazzo\Tests\Protocol\AsyncApi\Registries;

use Alama\Arazzo\Contracts\Async\AsyncInboundMessage;
use Alama\Arazzo\Contracts\Async\AsyncOutboundMessage;
use Alama\Arazzo\Contracts\Async\AsyncReceiveRequest;
use Alama\Arazzo\Contracts\Async\AsyncSendReceipt;
use Alama\Arazzo\Contracts\Async\AsyncTransportCapabilities;
use Alama\Arazzo\Contracts\Attributes\AsAsyncTransportPlugin;
use Alama\Arazzo\Contracts\Discovery\PluginDiscovery;
use Alama\Arazzo\Contracts\Interfaces\AsyncTransportPluginInterface;
use Alama\Arazzo\Protocol\AsyncApi\Registries\AsyncTransportRegistry;

function makeStubTransport(string $name, array $protocols, int $priority = 0): AsyncTransportPluginInterface
{
    return new class($name, $protocols, $priority) implements AsyncTransportPluginInterface
    {
        /** @param list<string> $protocols */
        public function __construct(
            private readonly string $pluginName,
            private readonly array $protocols,
            private readonly int $prio,
        ) {}

        public function name(): string
        {
            return $this->pluginName;
        }

        public function priority(): int
        {
            return $this->prio;
        }

        public function protocols(): array
        {
            return $this->protocols;
        }

        public function supportsProtocol(string $protocol): bool
        {
            return in_array(strtolower($protocol), $this->protocols, true);
        }

        public function capabilities(): AsyncTransportCapabilities
        {
            return new AsyncTransportCapabilities();
        }

        public function send(AsyncOutboundMessage $message): AsyncSendReceipt
        {
            return new AsyncSendReceipt();
        }

        public function receive(AsyncReceiveRequest $request): ?AsyncInboundMessage
        {
            return null;
        }
    };
}

#[AsAsyncTransportPlugin(['mqtt', 'mqtts'], priority: 5)]
final class DiscoveredTestTransport implements AsyncTransportPluginInterface
{
    public function name(): string
    {
        return 'discovered-mqtt';
    }

    public function priority(): int
    {
        return 5;
    }

    public function protocols(): array
    {
        return ['mqtt', 'mqtts'];
    }

    public function supportsProtocol(string $protocol): bool
    {
        return in_array(strtolower($protocol), ['mqtt', 'mqtts'], true);
    }

    public function capabilities(): AsyncTransportCapabilities
    {
        return new AsyncTransportCapabilities(blockingReceive: true);
    }

    public function send(AsyncOutboundMessage $message): AsyncSendReceipt
    {
        return new AsyncSendReceipt(statusCode: 0);
    }

    public function receive(AsyncReceiveRequest $request): ?AsyncInboundMessage
    {
        return null;
    }
}

it('resolves transports case-insensitively and honors priority ordering', function (): void {
    $low = makeStubTransport('low', ['mqtt'], 1);
    $high = makeStubTransport('high', ['mqtt'], 10);
    $tieLater = makeStubTransport('tie-later', ['mqtt'], 10);
    $http = makeStubTransport('http', ['http', 'https'], 0);

    $registry = AsyncTransportRegistry::empty()
        ->withTransport($low)
        ->withTransport($high)
        ->withTransport($http);

    expect($registry->has('MQTT'))->toBeTrue()
        ->and($registry->has('https'))->toBeTrue()
        ->and($registry->has('amqp'))->toBeFalse()
        ->and($registry->has(''))->toBeFalse()
        ->and($registry->resolve('')?->name())->toBeNull()
        ->and($registry->resolve('MQTT'))->toBe($high)
        ->and($registry->resolve('HTTPS'))->toBe($http)
        ->and($registry->all())->toHaveCount(3);

    $withTie = $registry->withTransport($tieLater);
    expect($withTie->resolve('mqtt'))->toBe($tieLater);
});

it('auto-discovers AsAsyncTransportPlugin transports via AsyncTransportRegistry::make()', function (): void {
    PluginDiscovery::overrideClasses([DiscoveredTestTransport::class]);
    try {
        $registry = AsyncTransportRegistry::make();
        expect($registry->has('mqtt'))->toBeTrue()
            ->and($registry->has('mqtts'))->toBeTrue()
            ->and($registry->resolve('mqtt'))->toBeInstanceOf(DiscoveredTestTransport::class);
    } finally {
        PluginDiscovery::reset();
    }
});
