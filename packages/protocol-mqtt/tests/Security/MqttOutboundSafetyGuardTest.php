<?php

declare(strict_types=1);

use Alama\Arazzo\Contracts\Async\AsyncChannelTarget;
use Alama\Arazzo\Contracts\Async\AsyncMessageEnvelope;
use Alama\Arazzo\Contracts\Async\AsyncOutboundMessage;
use Alama\Arazzo\Protocol\Mqtt\Exceptions\MqttPolicyViolationException;
use Alama\Arazzo\Protocol\Mqtt\Plugins\AsyncTransport\MqttAsyncTransport;
use Alama\Arazzo\Protocol\Mqtt\Policy\MqttPolicy;
use Alama\Arazzo\Protocol\Mqtt\Security\MqttHostResolver;
use Alama\Arazzo\Protocol\Mqtt\Security\MqttOutboundSafetyGuard;
use Alama\Arazzo\Protocol\Mqtt\Transport\MqttSocketInterface;
use Alama\Arazzo\Protocol\Mqtt\Wire\MqttPacketDecoder;

test('MqttOutboundSafetyGuard blocks private, loopback, link-local, zone-id, octal IPv4, bad schemes, and control chars', function (string $target): void {
    $guard = new MqttOutboundSafetyGuard(new class() extends MqttHostResolver
    {
        public function resolveIps(string $host): array
        {
            return [];
        }
    });

    expect(fn () => $guard->assertTargetAllowed($target, MqttPolicy::default()))
        ->toThrow(MqttPolicyViolationException::class);
})->with([
    'loopback IPv4' => ['mqtt://127.0.0.1:1883'],
    'private 10/8' => ['mqtt://10.0.0.1:1883'],
    'private 172.16/12' => ['mqtt://172.16.0.10:1883'],
    'private 192.168/16' => ['mqtt://192.168.1.50:1883'],
    'link-local metadata' => ['mqtt://169.254.169.254:1883'],
    'IPv6 loopback' => ['mqtt://[::1]:1883'],
    'IPv6 link-local with zone id' => ['mqtt://[fe80::1%en0]:1883'],
    'IPv6 link-local percent zone id' => ['mqtt://[fe80::1%25en0]:1883'],
    'octal IPv4 bypass' => ['mqtt://0177.0.0.1:1883'],
    'hex IPv4 bypass' => ['mqtt://0x7f.0.0.1:1883'],
    'localhost' => ['mqtt://localhost:1883'],
    'disallowed http scheme' => ['http://broker.example.com:1883'],
    'disallowed ws scheme' => ['ws://broker.example.com:8083'],
    'null byte in URI' => ["mqtt://broker.example.com:1883\0/evil"],
    'control char in URI' => ["mqtt://broker.example.com:1883\r\n"],
]);

test('MqttOutboundSafetyGuard blocks unresolvable hosts under strict policy and blocks private resolved IPs', function (): void {
    $unresolvable = new MqttOutboundSafetyGuard(new class() extends MqttHostResolver
    {
        public function resolveIps(string $host): array
        {
            return [];
        }
    });

    expect(fn () => $unresolvable->assertTargetAllowed('mqtt://unknown.invalid:1883', MqttPolicy::strict()))
        ->toThrow(MqttPolicyViolationException::class, 'could not be resolved');

    $endpoint = $unresolvable->assertTargetAllowed('mqtt://unknown.invalid:1883', MqttPolicy::default());
    expect($endpoint->socketUri())->toBe('tcp://unknown.invalid:1883');

    $rebindingGuard = new MqttOutboundSafetyGuard(new class() extends MqttHostResolver
    {
        public function resolveIps(string $host): array
        {
            return ['93.184.216.34', '127.0.0.1'];
        }
    });

    expect(fn () => $rebindingGuard->assertTargetAllowed('mqtt://rebind.example.com:1883', MqttPolicy::default()))
        ->toThrow(MqttPolicyViolationException::class, '127.0.0.1');
});

test('MqttOutboundSafetyGuard pins resolved public IP and preserves TLS peer_name for mqtts', function (): void {
    $guard = new MqttOutboundSafetyGuard(new class() extends MqttHostResolver
    {
        public function resolveIps(string $host): array
        {
            return ['93.184.216.34'];
        }
    });

    $tcpEndpoint = $guard->assertTargetAllowed('mqtt://broker.example.com', MqttPolicy::default());
    expect($tcpEndpoint->socketUri())->toBe('tcp://93.184.216.34:1883')
        ->and($tcpEndpoint->streamContextOptions())->toBe([]);

    $tlsEndpoint = $guard->assertTargetAllowed('mqtts://broker.example.com', MqttPolicy::default());
    expect($tlsEndpoint->socketUri())->toBe('tls://93.184.216.34:8883')
        ->and($tlsEndpoint->streamContextOptions())->toBe([
            'ssl' => [
                'peer_name' => 'broker.example.com',
                'verify_peer' => true,
                'verify_peer_name' => true,
            ],
        ]);
});

test('MqttPacketDecoder rejects oversized packets before buffering payload bytes into RAM', function (): void {
    // PUBLISH fixed header (0x30) + remaining length 200 encoded as varint (\xC8\x01).
    $socket = new class() implements MqttSocketInterface
    {
        private string $bytes = "\x30\xC8\x01";

        private int $offset = 0;

        public int $maxRequestedRead = 0;

        public function write(string $bytes): void {}

        public function readExact(int $length, ?float $deadline = null): string
        {
            $this->maxRequestedRead = max($this->maxRequestedRead, $length);
            $chunk = substr($this->bytes, $this->offset, $length);
            $this->offset += strlen($chunk);

            return $chunk;
        }

        public function waitReadable(float $timeoutSeconds): bool
        {
            return true;
        }

        public function isEof(): bool
        {
            return $this->offset >= strlen($this->bytes);
        }

        public function close(): void {}
    };

    $decoder = new MqttPacketDecoder();

    expect(fn () => $decoder->readPacket($socket, 64, 'mqtt://broker.example.com:1883'))
        ->toThrow(MqttPolicyViolationException::class, '64-byte')
        ->and($socket->maxRequestedRead)->toBe(1);
});

test('MqttAsyncTransport enforces maxBytes before connecting on outbound send', function (): void {
    $transport = MqttAsyncTransport::make(
        MqttPolicy::default()
            ->withBlockPrivateNetworks(false)
            ->withMaxBytes(16),
    );

    $message = new AsyncOutboundMessage(
        target: new AsyncChannelTarget(
            protocol: 'mqtt',
            targetUrl: 'mqtt://127.0.0.1:1883/sensors/temp',
            channelAddress: 'sensors/temp',
            brokerUri: 'mqtt://127.0.0.1:1883',
        ),
        envelope: new AsyncMessageEnvelope(
            payload: ['message' => str_repeat('x', 100)],
        ),
    );

    expect(fn () => $transport->send($message))
        ->toThrow(MqttPolicyViolationException::class, '16-byte');
});
