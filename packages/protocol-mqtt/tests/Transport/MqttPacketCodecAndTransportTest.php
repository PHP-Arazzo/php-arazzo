<?php

declare(strict_types=1);

use Alama\Arazzo\Arazzo;
use Alama\Arazzo\Contracts\Async\AsyncChannelTarget;
use Alama\Arazzo\Contracts\Async\AsyncMessageEnvelope;
use Alama\Arazzo\Contracts\Async\AsyncOutboundMessage;
use Alama\Arazzo\Contracts\Async\AsyncReceiveRequest;
use Alama\Arazzo\Contracts\Policy\Credential;
use Alama\Arazzo\Contracts\Policy\SourcePolicy;
use Alama\Arazzo\Contracts\Spec\Enum\SourceType;
use Alama\Arazzo\Contracts\Spec\SourceDocument;
use Alama\Arazzo\Document\Document;
use Alama\Arazzo\Expression\Expression;
use Alama\Arazzo\Protocol\AsyncApi\AsyncApiProtocol;
use Alama\Arazzo\Protocol\Mqtt\Enum\MqttPacketType;
use Alama\Arazzo\Protocol\Mqtt\Exceptions\MqttProtocolException;
use Alama\Arazzo\Protocol\Mqtt\MqttProtocol;
use Alama\Arazzo\Protocol\Mqtt\Plugins\AsyncTransport\MqttAsyncTransport;
use Alama\Arazzo\Protocol\Mqtt\Policy\MqttPolicy;
use Alama\Arazzo\Protocol\Mqtt\Security\PinnedBrokerEndpoint;
use Alama\Arazzo\Protocol\Mqtt\Transport\MqttSocketConnector;
use Alama\Arazzo\Protocol\Mqtt\Transport\MqttSocketInterface;
use Alama\Arazzo\Protocol\Mqtt\Transport\StreamMqttSocket;
use Alama\Arazzo\Protocol\Mqtt\Wire\MqttConnectOptions;
use Alama\Arazzo\Protocol\Mqtt\Wire\MqttPacketDecoder;
use Alama\Arazzo\Protocol\Mqtt\Wire\MqttPacketEncoder;
use Alama\Arazzo\Protocol\Mqtt\Wire\MqttPublishMessage;
use Alama\Arazzo\Protocol\Mqtt\Wire\MqttWireString;
use Alama\Arazzo\Runner\Runner;
use Alama\Arazzo\Sources\Sources;

test('MqttWireString encodes and decodes 1-to-4-byte remaining lengths and rejects malformed headers', function (int $value, int $expectedBytes): void {
    $encoded = MqttWireString::encodeRemainingLength($value);
    expect(strlen($encoded))->toBe($expectedBytes);

    [$decoded, $consumed] = MqttWireString::decodeRemainingLength($encoded);
    expect($decoded)->toBe($value)
        ->and($consumed)->toBe($expectedBytes);
})->with([
    '0 (1 byte)' => [0, 1],
    '127 (1 byte)' => [127, 1],
    '128 (2 bytes)' => [128, 2],
    '16383 (2 bytes)' => [16_383, 2],
    '16384 (3 bytes)' => [16_384, 3],
    '2097151 (3 bytes)' => [2_097_151, 3],
    '2097152 (4 bytes)' => [2_097_152, 4],
    '268435455 (4 bytes)' => [268_435_455, 4],
]);

test('MqttWireString rejects malformed >4-byte remaining lengths and invalid UTF-8 strings', function (): void {
    expect(fn () => MqttWireString::decodeRemainingLength("\xFF\xFF\xFF\xFF\x00"))
        ->toThrow(MqttProtocolException::class, 'exceeds 4 bytes')
        ->and(fn () => MqttWireString::encodeString("bad\0topic"))
        ->toThrow(MqttProtocolException::class, 'null bytes')
        ->and(fn () => MqttWireString::decodeString("\x00\x05abc", 0, 5))
        ->toThrow(MqttProtocolException::class, 'Truncated');
});

test('MqttPacketEncoder and MqttPacketDecoder support all MQTT 3.1.1 control packets', function (): void {
    $encoder = new MqttPacketEncoder();
    $decoder = new MqttPacketDecoder();

    $connect = $encoder->encodeConnect(new MqttConnectOptions('cid-1', 'alice', 'secret', 45, true));
    expect(substr($connect, 0, 1))->toBe("\x10")
        ->and($connect)->toContain("MQTT\x04\xC2\x00\x2D")
        ->and($connect)->toContain('cid-1')
        ->and($connect)->toContain('alice')
        ->and($connect)->toContain('secret');

    $publishQos1 = $encoder->encodePublish(new MqttPublishMessage('sensors/temp', '{"c":21}', qos: 1, retain: true, packetId: 7));
    $decodedPub = $decoder->decodeFrame($publishQos1);
    expect($decodedPub->type)->toBe(MqttPacketType::Publish)
        ->and($decodedPub->publish?->topic)->toBe('sensors/temp')
        ->and($decodedPub->publish?->payload)->toBe('{"c":21}')
        ->and($decodedPub->publish?->qos)->toBe(1)
        ->and($decodedPub->publish?->retain)->toBeTrue()
        ->and($decodedPub->publish?->packetId)->toBe(7);

    $puback = $encoder->encodePuback(7);
    expect($decoder->decodeFrame($puback)->type)->toBe(MqttPacketType::Puback)
        ->and($decoder->decodeFrame($puback)->packetId)->toBe(7);

    $subscribe = $encoder->encodeSubscribe(9, 'onboarding/+/details', 1);
    expect(ord($subscribe[0]))->toBe(0x82);

    $subackOk = $decoder->decodeFrame("\x90\x03\x00\x09\x01");
    expect($subackOk->type)->toBe(MqttPacketType::Suback)
        ->and($subackOk->packetId)->toBe(9)
        ->and($subackOk->returnCode)->toBe(1);

    $unsubscribe = $encoder->encodeUnsubscribe(9, 'onboarding/+/details');
    expect(ord($unsubscribe[0]))->toBe(0xA2);

    $unsuback = $decoder->decodeFrame("\xB0\x02\x00\x09");
    expect($unsuback->type)->toBe(MqttPacketType::Unsuback)
        ->and($unsuback->packetId)->toBe(9);

    expect($encoder->encodePingreq())->toBe("\xC0\x00")
        ->and($decoder->decodeFrame("\xD0\x00")->type)->toBe(MqttPacketType::Pingresp)
        ->and($encoder->encodeDisconnect())->toBe("\xE0\x00");

    $connackOk = $decoder->decodeFrame("\x20\x02\x00\x00");
    expect($connackOk->type)->toBe(MqttPacketType::Connack)
        ->and($connackOk->returnCode)->toBe(0);
});

test('MqttAsyncTransport sends QoS 1 with credentials and receives retained/interleaved/plain messages over in-memory socket pairs', function (): void {
    if (!function_exists('stream_socket_pair') || PHP_OS_FAMILY === 'Windows') {
        $this->markTestSkipped('Unix stream_socket_pair required');
    }

    $encoder = new MqttPacketEncoder();

    // 1. Outbound QoS 1 send with SourcePolicy credentials over stream_socket_pair
    [$sendClient, $sendServer] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
    fwrite($sendServer, "\x20\x02\x00\x00".$encoder->encodePuback(1));

    $sendTransport = MqttAsyncTransport::make(
        MqttPolicy::default()->withBlockPrivateNetworks(false),
    )->withConnector(new class($sendClient) extends MqttSocketConnector
    {
        public function __construct(private readonly mixed $stream) {}

        public function connect(PinnedBrokerEndpoint $endpoint, float $connectTimeout): MqttSocketInterface
        {
            return StreamMqttSocket::fromStream($this->stream, $endpoint->socketUri());
        }
    });

    $sourcePolicy = SourcePolicy::default()
        ->withCredential('mqttAuth', Credential::basic('broker-user', 'broker-pass'));

    $receipt = $sendTransport->send(new AsyncOutboundMessage(
        target: new AsyncChannelTarget(
            protocol: 'mqtt',
            targetUrl: 'mqtt://127.0.0.1:1883/onboarding/cus-1001/details-requested',
            channelAddress: 'onboarding/cus-1001/details-requested',
            brokerUri: 'mqtt://127.0.0.1:1883',
        ),
        envelope: new AsyncMessageEnvelope(
            payload: ['customerId' => 'cus-1001'],
            bindings: ['mqtt' => ['qos' => 1, 'retain' => true]],
        ),
        sourcePolicy: $sourcePolicy,
    ));

    $writtenByClient = stream_get_contents($sendServer);
    fclose($sendServer);

    expect($receipt->statusCode)->toBe(200)
        ->and($receipt->headers['mqtt.topic'] ?? null)->toBe('onboarding/cus-1001/details-requested')
        ->and($receipt->headers['mqtt.qos'] ?? null)->toBe('1')
        ->and($receipt->headers['mqtt.retain'] ?? null)->toBe('true')
        ->and($writtenByClient)->toContain('broker-user')
        ->and($writtenByClient)->toContain('broker-pass')
        ->and($writtenByClient)->toContain('{"customerId":"cus-1001"}')
        ->and($writtenByClient)->toContain("\xE0\x00");

    // 2. Receive retained QoS 1 JSON PUBLISH arriving interleaved BEFORE SUBACK!
    [$recvClient, $recvServer] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
    $interleavedPublish = $encoder->encodePublish(new MqttPublishMessage(
        topic: 'onboarding/cus-1001/details-supplied',
        payload: '{"email":"ada@example.com"}',
        qos: 1,
        retain: true,
        packetId: 42,
    ));
    fwrite($recvServer, "\x20\x02\x00\x00".$interleavedPublish."\x90\x03\x00\x01\x01");

    $recvTransport = MqttAsyncTransport::make(
        MqttPolicy::default()->withBlockPrivateNetworks(false),
    )->withConnector(new class($recvClient) extends MqttSocketConnector
    {
        public function __construct(private readonly mixed $stream) {}

        public function connect(PinnedBrokerEndpoint $endpoint, float $connectTimeout): MqttSocketInterface
        {
            return StreamMqttSocket::fromStream($this->stream, $endpoint->socketUri());
        }
    });

    $inbound = $recvTransport->receive(new AsyncReceiveRequest(
        target: new AsyncChannelTarget(
            protocol: 'mqtt',
            targetUrl: 'mqtt://127.0.0.1:1883/onboarding/cus-1001/details-supplied',
            channelAddress: 'onboarding/cus-1001/details-supplied',
            brokerUri: 'mqtt://127.0.0.1:1883',
        ),
        timeoutMs: 250,
    ));

    $clientAckTraffic = stream_get_contents($recvServer);
    fclose($recvServer);

    expect($inbound)->not->toBeNull()
        ->and($inbound?->payload)->toBe(['email' => 'ada@example.com'])
        ->and($inbound?->contentType)->toBe('application/json')
        ->and($inbound?->headers['mqtt.retain'] ?? null)->toBe('true')
        ->and($inbound?->headers['mqtt.topic'] ?? null)->toBe('onboarding/cus-1001/details-supplied')
        ->and($clientAckTraffic)->toContain($encoder->encodePuback(42))
        ->and($clientAckTraffic)->toContain("\xE0\x00");

    // 3. Receive plain string payload + timeout returning null cleanly
    [$plainClient, $plainServer] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
    fwrite($plainServer, "\x20\x02\x00\x00\x90\x03\x00\x01\x00".$encoder->encodePublish(new MqttPublishMessage(
        topic: 'alerts/status',
        payload: 'OK-PLAIN-TEXT',
        qos: 0,
        retain: false,
    )));

    $plainTransport = MqttAsyncTransport::make(
        MqttPolicy::default()->withBlockPrivateNetworks(false),
    )->withConnector(new class($plainClient) extends MqttSocketConnector
    {
        public function __construct(private readonly mixed $stream) {}

        public function connect(PinnedBrokerEndpoint $endpoint, float $connectTimeout): MqttSocketInterface
        {
            return StreamMqttSocket::fromStream($this->stream, $endpoint->socketUri());
        }
    });

    $plainInbound = $plainTransport->receive(new AsyncReceiveRequest(
        target: new AsyncChannelTarget(
            protocol: 'mqtt',
            targetUrl: 'mqtt://127.0.0.1:1883/alerts/status',
            channelAddress: 'alerts/status',
            brokerUri: 'mqtt://127.0.0.1:1883',
        ),
        timeoutMs: 250,
    ));
    fclose($plainServer);

    expect($plainInbound?->payload)->toBe('OK-PLAIN-TEXT')
        ->and($plainInbound?->contentType)->toBe('text/plain');

    [$timeoutClient, $timeoutServer] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
    fwrite($timeoutServer, "\x20\x02\x00\x00\x90\x03\x00\x01\x00");

    $timeoutTransport = MqttAsyncTransport::make(
        MqttPolicy::default()->withBlockPrivateNetworks(false),
    )->withConnector(new class($timeoutClient) extends MqttSocketConnector
    {
        public function __construct(private readonly mixed $stream) {}

        public function connect(PinnedBrokerEndpoint $endpoint, float $connectTimeout): MqttSocketInterface
        {
            return StreamMqttSocket::fromStream($this->stream, $endpoint->socketUri());
        }
    });

    $start = microtime(true);
    $timedOut = $timeoutTransport->receive(new AsyncReceiveRequest(
        target: new AsyncChannelTarget(
            protocol: 'mqtt',
            targetUrl: 'mqtt://127.0.0.1:1883/alerts/none',
            channelAddress: 'alerts/none',
            brokerUri: 'mqtt://127.0.0.1:1883',
        ),
        timeoutMs: 50,
    ));
    $elapsedMs = (microtime(true) - $start) * 1000.0;
    fclose($timeoutServer);

    expect($timedOut)->toBeNull()
        ->and($elapsedMs)->toBeLessThan(1000.0);
});

test('MqttAsyncTransport maps CONNACK errors and SUBACK 0x80 rejections to MqttProtocolException', function (): void {
    if (!function_exists('stream_socket_pair') || PHP_OS_FAMILY === 'Windows') {
        $this->markTestSkipped('Unix stream_socket_pair required');
    }

    [$connClient, $connServer] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
    fwrite($connServer, "\x20\x02\x00\x04");

    $transport = MqttAsyncTransport::make(
        MqttPolicy::default()->withBlockPrivateNetworks(false),
    )->withConnector(new class($connClient) extends MqttSocketConnector
    {
        public function __construct(private readonly mixed $stream) {}

        public function connect(PinnedBrokerEndpoint $endpoint, float $connectTimeout): MqttSocketInterface
        {
            return StreamMqttSocket::fromStream($this->stream, $endpoint->socketUri());
        }
    });

    $target = new AsyncChannelTarget(
        protocol: 'mqtt',
        targetUrl: 'mqtt://127.0.0.1:1883/onboarding/cus-1/details',
        channelAddress: 'onboarding/cus-1/details',
        brokerUri: 'mqtt://127.0.0.1:1883',
    );

    try {
        expect(fn () => $transport->send(new AsyncOutboundMessage($target, new AsyncMessageEnvelope(['x' => 1]))))
            ->toThrow(MqttProtocolException::class, 'bad user name or password');
    } finally {
        fclose($connServer);
    }

    [$subClient, $subServer] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
    fwrite($subServer, "\x20\x02\x00\x00\x90\x03\x00\x01\x80");

    $subTransport = MqttAsyncTransport::make(
        MqttPolicy::default()->withBlockPrivateNetworks(false),
    )->withConnector(new class($subClient) extends MqttSocketConnector
    {
        public function __construct(private readonly mixed $stream) {}

        public function connect(PinnedBrokerEndpoint $endpoint, float $connectTimeout): MqttSocketInterface
        {
            return StreamMqttSocket::fromStream($this->stream, $endpoint->socketUri());
        }
    });

    try {
        expect(fn () => $subTransport->receive(new AsyncReceiveRequest($target, 200)))
            ->toThrow(MqttProtocolException::class, 'SUBACK 0x80');
    } finally {
        fclose($subServer);
    }
});

test('MqttProtocol facade and Arazzo::make() execute an AsyncAPI MQTT send+receive workflow E2E against a real loopback TCP mock broker', function (): void {
    $brokerScript = <<<'PHP'
        <?php
        $server = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
        if ($server === false) { exit(1); }
        $name = stream_socket_get_name($server, false);
        fwrite(STDOUT, $name . "\n");
        fflush(STDOUT);
        $retained = [];
        for ($i = 0; $i < 4; $i++) {
            $conn = @stream_socket_accept($server, 5);
            if ($conn === false) { break; }
            while (!feof($conn)) {
                $hdr = fread($conn, 2);
                if ($hdr === false || strlen($hdr) < 2) { break; }
                $type = (ord($hdr[0]) >> 4) & 0x0F;
                $len = ord($hdr[1]);
                $body = $len > 0 ? fread($conn, $len) : '';
                if ($type === 1) {
                    fwrite($conn, "\x20\x02\x00\x00");
                } elseif ($type === 3) {
                    $tlen = unpack('n', substr($body, 0, 2))[1];
                    $topic = substr($body, 2, $tlen);
                    $payload = substr($body, 2 + $tlen);
                    if (str_ends_with($topic, 'details-requested')) {
                        $replyTopic = str_replace('details-requested', 'details-supplied', $topic);
                        $retained[$replyTopic] = '{"customerId":"cus-1001","email":"ada@example.com"}';
                    }
                } elseif ($type === 8) {
                    $pid = substr($body, 0, 2);
                    $tlen = unpack('n', substr($body, 2, 2))[1];
                    $topic = substr($body, 4, $tlen);
                    fwrite($conn, "\x90\x03" . $pid . "\x00");
                    if (isset($retained[$topic])) {
                        $msg = pack('n', strlen($topic)) . $topic . $retained[$topic];
                        fwrite($conn, "\x31" . chr(strlen($msg)) . $msg);
                    }
                } elseif ($type === 14) {
                    break;
                }
            }
            fclose($conn);
        }
        fclose($server);
        PHP;

    $descriptors = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
    $process = proc_open([PHP_BINARY, '-r', substr($brokerScript, 6)], $descriptors, $pipes);
    expect($process)->not->toBeFalse();

    try {
        fclose($pipes[0]);
        stream_set_timeout($pipes[1], 5);
        $address = trim((string) fgets($pipes[1]));
        expect($address)->toStartWith('127.0.0.1:');

        $asyncApiDoc = new SourceDocument(
            'onboardingBroker',
            SourceType::Asyncapi,
            "mqtt://{$address}/asyncapi.yaml",
            [
                'asyncapi' => '3.0.0',
                'info' => ['title' => 'Customer Onboarding MQTT', 'version' => '1.0.0'],
                'servers' => [
                    'broker' => [
                        'host' => $address,
                        'protocol' => 'mqtt',
                    ],
                ],
                'channels' => [
                    'detailsRequested' => [
                        'address' => 'onboarding/{customerId}/details-requested',
                    ],
                    'detailsSupplied' => [
                        'address' => 'onboarding/{customerId}/details-supplied',
                    ],
                ],
            ],
        );

        $arazzoYaml = <<<YAML
            arazzo: "1.1.0"
            info:
              title: Customer Onboarding MQTT Flow
              version: "1.0.0"
            sourceDescriptions:
              - name: onboardingBroker
                url: mqtt://{$address}/asyncapi.yaml
                type: asyncapi
            workflows:
              - workflowId: onboardCustomer
                inputs:
                  type: object
                  properties:
                    customerId:
                      type: string
                steps:
                  - stepId: requestDetails
                    action: send
                    channelPath: "#/channels/detailsRequested"
                    parameters:
                      - name: customerId
                        in: path
                        value: "\$inputs.customerId"
                    requestBody:
                      contentType: application/json
                      payload:
                        customerId: "\$inputs.customerId"
                  - stepId: awaitDetails
                    action: receive
                    channelPath: "#/channels/detailsSupplied"
                    dependsOn:
                      - requestDetails
                    timeout: 2000
                    parameters:
                      - name: customerId
                        in: path
                        value: "\$inputs.customerId"
                    successCriteria:
                      - condition: "\$message.payload.email == 'ada@example.com'"
                    outputs:
                      email: "\$message.payload#/email"
                outputs:
                  customerEmail: "\$steps.awaitDetails.outputs.email"
            YAML;

        // 1. Standalone MqttProtocol + AsyncApiProtocol + Document + Expression + Sources + Runner
        $mqttProtocol = MqttProtocol::make(MqttPolicy::default()->withBlockPrivateNetworks(false));
        $transport = $mqttProtocol->transport();
        expect($transport->name())->toBe('mqtt-async')
            ->and($transport->protocols())->toBe(['mqtt', 'mqtts'])
            ->and($transport->supportsProtocol('MQTTS'))->toBeTrue()
            ->and($transport->capabilities()->supportsBlockingReceive())->toBeTrue()
            ->and($transport->capabilities()->supportsRetainedMessages())->toBeTrue();

        $sources = Sources::make()->withDocument($asyncApiDoc);
        $expression = Expression::make();
        $document = Document::make()->loadFromYaml($arazzoYaml);
        $asyncApi = AsyncApiProtocol::make($sources, $expression)->withTransport($transport);
        $standaloneResult = Runner::make()->withExecutor($asyncApi->executor())->run(
            $document,
            'onboardCustomer',
            ['customerId' => 'cus-1001'],
        );

        expect($standaloneResult->isSucceeded())->toBeTrue()
            ->and($standaloneResult->outputs)->toBe(['customerEmail' => 'ada@example.com']);

        // 2. Full Arazzo::make()->withProtocolPolicy(...) auto-discovery E2E run
        $arazzoResult = Arazzo::make()
            ->withSources(Sources::make()->withDocument($asyncApiDoc))
            ->withProtocolPolicy(MqttPolicy::default()->withBlockPrivateNetworks(false))
            ->runner()
            ->run($document, 'onboardCustomer', ['customerId' => 'cus-1001']);

        expect($arazzoResult->isSucceeded())->toBeTrue()
            ->and($arazzoResult->outputs)->toBe(['customerEmail' => 'ada@example.com']);
    } finally {
        @fclose($pipes[1]);
        @fclose($pipes[2]);
        @proc_terminate($process);
        @proc_close($process);
    }
});
