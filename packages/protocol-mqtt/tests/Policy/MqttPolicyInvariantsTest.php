<?php

declare(strict_types=1);

use Alama\Arazzo\Protocol\Mqtt\Exceptions\InvalidMqttPolicyException;
use Alama\Arazzo\Protocol\Mqtt\Policy\MqttNetworkPolicy;
use Alama\Arazzo\Protocol\Mqtt\Policy\MqttPolicy;
use Alama\Arazzo\Protocol\Mqtt\Policy\MqttTransferPolicy;
use Alama\Arazzo\Protocol\Mqtt\Wire\MqttWireString;

test('MqttPolicy rejects non-finite connectTimeout values', function (float $timeout): void {
    expect(fn () => new MqttTransferPolicy(connectTimeout: $timeout))
        ->toThrow(InvalidMqttPolicyException::class, 'finite')
        ->and(fn () => MqttPolicy::default()->withConnectTimeoutSeconds($timeout))
        ->toThrow(InvalidMqttPolicyException::class, 'finite');
})->with([
    'NAN' => [NAN],
    'INF' => [INF],
    '-INF' => [-INF],
]);

test('MqttPolicy enforces MQTT 3.1.1 maxBytes upper bound', function (): void {
    $maxAllowed = MqttWireString::MAX_REMAINING_LENGTH;

    expect(MqttPolicy::default()->withMaxBytes($maxAllowed)->maxBytes)->toBe($maxAllowed)
        ->and(fn () => MqttPolicy::default()->withMaxBytes($maxAllowed + 1))
        ->toThrow(InvalidMqttPolicyException::class, (string) $maxAllowed)
        ->and(fn () => new MqttTransferPolicy(maxBytes: 0))
        ->toThrow(InvalidMqttPolicyException::class, 'maxBytes');
});

test('MqttPolicy restricts allowedSchemes to supported mqtt and mqtts transports', function (): void {
    $tlsOnly = MqttPolicy::default()->withAllowedSchemes(['  MQTTs  ']);
    expect($tlsOnly->allowedSchemes)->toBe(['mqtts'])
        ->and($tlsOnly->allowsScheme('mqtts'))->toBeTrue()
        ->and($tlsOnly->allowsScheme('mqtt'))->toBeFalse();

    expect(fn () => MqttPolicy::default()->withAllowedSchemes([]))
        ->toThrow(InvalidMqttPolicyException::class, 'at least one allowed URI scheme')
        ->and(fn () => MqttPolicy::default()->withAllowedSchemes(['   ']))
        ->toThrow(InvalidMqttPolicyException::class, 'at least one allowed URI scheme')
        ->and(fn () => MqttPolicy::default()->withAllowedSchemes(['ws']))
        ->toThrow(InvalidMqttPolicyException::class, 'ws')
        ->and(fn () => MqttPolicy::default()->withAllowedSchemes(['mqtt', 'https']))
        ->toThrow(InvalidMqttPolicyException::class, 'https');
});

test('MqttPolicy rejects non-empty allowedHosts or deniedHosts that collapse to empty', function (): void {
    expect(MqttNetworkPolicy::default()->withAllowedHosts([])->allowedHosts)->toBe([])
        ->and(MqttNetworkPolicy::default()->withDeniedHosts([])->deniedHosts)->toBe([])
        ->and(fn () => MqttPolicy::default()->withAllowedHosts(['   ']))
        ->toThrow(InvalidMqttPolicyException::class, 'allowedHosts')
        ->and(fn () => MqttPolicy::default()->withAllowedHosts(['.']))
        ->toThrow(InvalidMqttPolicyException::class, 'allowedHosts')
        ->and(fn () => MqttPolicy::default()->withDeniedHosts(['   ', '.']))
        ->toThrow(InvalidMqttPolicyException::class, 'deniedHosts');
});
