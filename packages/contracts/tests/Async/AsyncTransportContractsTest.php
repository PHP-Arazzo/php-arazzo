<?php

declare(strict_types=1);

namespace Alama\Arazzo\Tests\Async;

use Alama\Arazzo\Contracts\Async\AsyncChannelTarget;
use Alama\Arazzo\Contracts\Async\AsyncInboundMessage;
use Alama\Arazzo\Contracts\Async\AsyncMessageEnvelope;
use Alama\Arazzo\Contracts\Async\AsyncOutboundMessage;
use Alama\Arazzo\Contracts\Async\AsyncReceiveRequest;
use Alama\Arazzo\Contracts\Async\AsyncSendReceipt;
use Alama\Arazzo\Contracts\Async\AsyncTransportCapabilities;
use Alama\Arazzo\Contracts\Attributes\AsAsyncTransportPlugin;
use Alama\Arazzo\Contracts\Discovery\PluginDiscovery;
use Alama\Arazzo\Contracts\Interfaces\AsyncTransportPluginInterface;
use Alama\Arazzo\Contracts\Policy\SourcePolicy;

#[AsAsyncTransportPlugin(['mqtt', 'mqtts'], priority: 10)]
final class StubAsyncTransportPlugin implements AsyncTransportPluginInterface
{
    public function name(): string
    {
        return 'stub-mqtt';
    }

    public function priority(): int
    {
        return 10;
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
        return new AsyncTransportCapabilities(blockingReceive: true, retainedMessages: true);
    }

    public function send(AsyncOutboundMessage $message): AsyncSendReceipt
    {
        return new AsyncSendReceipt(statusCode: 0, headers: [], payload: ['ack' => true]);
    }

    public function receive(AsyncReceiveRequest $request): ?AsyncInboundMessage
    {
        return new AsyncInboundMessage(payload: ['ok' => true], headers: ['x-topic' => $request->target->channelAddress], contentType: 'application/json', rawBody: '{"ok":true}');
    }
}

it('constructs immutable Async transport DTOs and attribute', function (): void {
    $attr = new AsAsyncTransportPlugin(['http', 'https'], priority: 5);
    expect($attr->protocols)->toBe(['http', 'https'])
        ->and($attr->priority)->toBe(5);

    $caps = new AsyncTransportCapabilities(blockingReceive: true, retainedMessages: false);
    expect($caps->supportsBlockingReceive())->toBeTrue()
        ->and($caps->supportsRetainedMessages())->toBeFalse()
        ->and($caps->blockingReceive)->toBeTrue()
        ->and($caps->retainedMessages)->toBeFalse();

    $target = new AsyncChannelTarget(
        protocol: 'mqtt',
        targetUrl: 'mqtt://broker.example.com:1883/events/1',
        channelAddress: 'events/1',
        brokerUri: 'mqtt://broker.example.com:1883',
        sourceName: 'broker',
    );
    $envelope = new AsyncMessageEnvelope(
        payload: ['id' => 1],
        contentType: 'application/json',
        headers: ['qos' => '1'],
        bindings: ['mqtt' => ['retain' => true]],
        query: ['v' => '2'],
    );
    $policy = SourcePolicy::default();

    $outbound = new AsyncOutboundMessage($target, $envelope, $policy, 5.0, 'step1');
    expect($outbound->target)->toBe($target)
        ->and($outbound->envelope)->toBe($envelope)
        ->and($outbound->sourcePolicy)->toBe($policy)
        ->and($outbound->timeoutSeconds)->toBe(5.0)
        ->and($outbound->stepId)->toBe('step1');

    $recv = new AsyncReceiveRequest($target, 5000, 'corr-1', $policy, ['qos' => 1]);
    expect($recv->target)->toBe($target)
        ->and($recv->timeoutMs)->toBe(5000)
        ->and($recv->correlationId)->toBe('corr-1')
        ->and($recv->sourcePolicy)->toBe($policy)
        ->and($recv->bindings)->toBe(['qos' => 1]);

    $inbound = new AsyncInboundMessage(['taxId' => 'TX-1'], ['x-id' => '1'], 'application/json', '{"taxId":"TX-1"}');
    expect($inbound->payload)->toBe(['taxId' => 'TX-1'])
        ->and($inbound->headers)->toBe(['x-id' => '1'])
        ->and($inbound->contentType)->toBe('application/json')
        ->and($inbound->rawBody)->toBe('{"taxId":"TX-1"}');

    $receipt = new AsyncSendReceipt(202, ['x-ack' => 'yes'], ['ok' => true]);
    expect($receipt->statusCode)->toBe(202)
        ->and($receipt->headers)->toBe(['x-ack' => 'yes'])
        ->and($receipt->payload)->toBe(['ok' => true]);
});

it('discovers AsAsyncTransportPlugin classes via PluginDiscovery', function (): void {
    PluginDiscovery::overrideClasses([StubAsyncTransportPlugin::class]);
    try {
        $classes = PluginDiscovery::classesWith(AsAsyncTransportPlugin::class);
        $instances = PluginDiscovery::instantiate(AsAsyncTransportPlugin::class);

        expect($classes)->toBe([StubAsyncTransportPlugin::class])
            ->and($instances)->toHaveCount(1)
            ->and($instances[0])->toBeInstanceOf(AsyncTransportPluginInterface::class);
    } finally {
        PluginDiscovery::reset();
    }
});
