<?php

declare(strict_types=1);

use Alama\Arazzo\Engine\Exceptions\ExecutionException;
use Alama\Arazzo\Protocol\Mqtt\Exceptions\InvalidMqttPolicyException;
use Alama\Arazzo\Protocol\Mqtt\Exceptions\MqttPolicyViolationException;
use Alama\Arazzo\Protocol\Mqtt\Exceptions\MqttProtocolException;

test('protocol-mqtt domain exception factories construct typed exceptions', function (): void {
    $cause = new RuntimeException('json error');

    expect(InvalidMqttPolicyException::emptyAllowedSchemes())->toBeInstanceOf(InvalidArgumentException::class)
        ->and(InvalidMqttPolicyException::unsupportedScheme('ws')->getMessage())->toContain('ws')
        ->and(InvalidMqttPolicyException::emptyNormalizedHostList('allowedHosts')->getMessage())->toContain('allowedHosts')
        ->and(InvalidMqttPolicyException::nonPositiveLimit('maxBytes', 0)->getMessage())->toContain('maxBytes')
        ->and(InvalidMqttPolicyException::nonFiniteLimit('connectTimeout', INF)->getMessage())->toContain('finite')
        ->and(InvalidMqttPolicyException::limitTooLarge('maxBytes', 268_435_456, 268_435_455)->getMessage())->toContain('268435455')
        ->and(InvalidMqttPolicyException::invalidQos(2)->getMessage())->toContain('0 or 1')
        ->and(InvalidMqttPolicyException::invalidKeepAlive(70000)->getMessage())->toContain('65535');

    expect(MqttPolicyViolationException::schemeRefused('http://broker', 'http'))
        ->toBeInstanceOf(ExecutionException::class)
        ->and(MqttPolicyViolationException::schemeRefused('http://broker', 'http')->getErrorCode())
        ->toBe(MqttPolicyViolationException::CODE_SCHEME_REFUSED)
        ->and(MqttPolicyViolationException::deniedHost('mqtt://127.0.0.1', '127.0.0.1', 'blocked')->getErrorCode())
        ->toBe(MqttPolicyViolationException::CODE_DENIED_HOST)
        ->and(MqttPolicyViolationException::unresolvableHost('missing.invalid')->getMessage())
        ->toContain('missing.invalid')
        ->and(MqttPolicyViolationException::invalidTarget('mqtt://bad', 'null byte')->getErrorCode())
        ->toBe(MqttPolicyViolationException::CODE_INVALID_TARGET)
        ->and(MqttPolicyViolationException::packetTooLarge('mqtt://broker', 1024)->getErrorCode())
        ->toBe(MqttPolicyViolationException::CODE_PACKET_TOO_LARGE);

    expect(MqttProtocolException::connectionRefused(0x01)->getMessage())->toContain('unacceptable protocol version')
        ->and(MqttProtocolException::connectionRefused(0x02)->getMessage())->toContain('identifier rejected')
        ->and(MqttProtocolException::connectionRefused(0x03)->getMessage())->toContain('server unavailable')
        ->and(MqttProtocolException::connectionRefused(0x04)->getMessage())->toContain('bad user name or password')
        ->and(MqttProtocolException::connectionRefused(0x05)->getMessage())->toContain('not authorized')
        ->and(MqttProtocolException::connectionRefused(0x09)->getErrorCode())
        ->toBe(MqttProtocolException::CODE_CONNECTION_REFUSED)
        ->and(MqttProtocolException::malformedPacket('bad frame')->getErrorCode())
        ->toBe(MqttProtocolException::CODE_MALFORMED_PACKET)
        ->and(MqttProtocolException::truncatedPacket(10, 2)->getMessage())->toContain('expected 10 bytes, received 2')
        ->and(MqttProtocolException::unexpectedPacket('CONNACK', 3)->getErrorCode())
        ->toBe(MqttProtocolException::CODE_UNEXPECTED_PACKET)
        ->and(MqttProtocolException::subscriptionRejected('a/b')->getErrorCode())
        ->toBe(MqttProtocolException::CODE_SUBSCRIPTION_REJECTED)
        ->and(MqttProtocolException::invalidMessage('empty topic', $cause)->getErrorCode())
        ->toBe(MqttProtocolException::CODE_INVALID_MESSAGE);
});
