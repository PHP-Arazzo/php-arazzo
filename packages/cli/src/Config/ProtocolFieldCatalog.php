<?php

declare(strict_types=1);

namespace Alama\Arazzo\Cli\Config;

/**
 * Shared metadata registry of allowed fields, bounds, and mutator candidates
 * for optional protocol packages (`soap`, `rpc`, `mqtt`).
 *
 * @internal
 */
final readonly class ProtocolFieldCatalog
{
    /** @var array<string, string> */
    public const array OPTIONAL_POLICY_CLASSES = [
        'soap' => 'Alama\Arazzo\Protocol\Soap\Policy\SoapPolicy',
        'rpc' => 'Alama\Arazzo\Protocol\Rpc\Policy\RpcOutboundSafetyPolicy',
        'mqtt' => 'Alama\Arazzo\Protocol\Mqtt\Policy\MqttPolicy',
    ];

    /** @var array<string, array{type: string, min?: int, max?: int, positive?: bool, methods: list<string>}> */
    private const array COMMON_FIELDS = [
        'network.blockPrivateNetworks' => ['type' => 'bool', 'methods' => ['withBlockPrivateNetworks']],
        'network.blockLinkLocal' => ['type' => 'bool', 'methods' => ['withBlockLinkLocal']],
        'network.blockUnresolvable' => ['type' => 'bool', 'methods' => ['withBlockUnresolvable']],
        'network.allowedSchemes' => ['type' => 'list', 'methods' => ['withAllowedSchemes']],
        'network.allowedHosts' => ['type' => 'list', 'methods' => ['withAllowedHosts']],
        'network.deniedHosts' => ['type' => 'list', 'methods' => ['withDeniedHosts']],
        'network.maxBytes' => ['type' => 'int', 'min' => 1, 'methods' => ['withMaxResponseBytes', 'withMaxBytes', 'withMaxPayloadBytes']],
        'transfer.maxResponseBytes' => ['type' => 'int', 'min' => 1, 'methods' => ['withMaxResponseBytes', 'withMaxBytes']],
        'transfer.maxBytes' => ['type' => 'int', 'min' => 1, 'methods' => ['withMaxResponseBytes', 'withMaxBytes']],
        'network.connectTimeoutSeconds' => ['type' => 'float', 'positive' => true, 'methods' => ['withConnectTimeout', 'withConnectTimeoutSeconds']],
        'network.connectTimeout' => ['type' => 'float', 'positive' => true, 'methods' => ['withConnectTimeout', 'withConnectTimeoutSeconds']],
        'transfer.connectTimeout' => ['type' => 'float', 'positive' => true, 'methods' => ['withConnectTimeout', 'withConnectTimeoutSeconds']],
        'transfer.connectTimeoutSeconds' => ['type' => 'float', 'positive' => true, 'methods' => ['withConnectTimeout', 'withConnectTimeoutSeconds']],
    ];

    /** @var array<string, array{type: string, min?: int, max?: int, positive?: bool, methods: list<string>}> */
    private const array SOAP_RPC_FIELDS = [
        'transfer.allowUnsafeClient' => ['type' => 'bool', 'methods' => ['withAllowUnsafeClient']],
        'network.timeoutSeconds' => ['type' => 'float', 'positive' => true, 'methods' => ['withTimeoutSeconds', 'withTotalTimeout', 'withTimeout']],
        'transfer.timeout' => ['type' => 'float', 'positive' => true, 'methods' => ['withTimeoutSeconds', 'withTotalTimeout', 'withTimeout']],
        'transfer.timeoutSeconds' => ['type' => 'float', 'positive' => true, 'methods' => ['withTimeoutSeconds', 'withTotalTimeout', 'withTimeout']],
    ];

    /** @var array<string, array{type: string, min?: int, max?: int, positive?: bool, methods: list<string>}> */
    private const array MQTT_FIELDS = [
        'transfer.defaultQos' => ['type' => 'int', 'min' => 0, 'max' => 1, 'methods' => ['withDefaultQos']],
        'transfer.keepAliveSeconds' => ['type' => 'int', 'min' => 0, 'max' => 65535, 'methods' => ['withKeepAliveSeconds']],
        'transfer.verifyPeer' => ['type' => 'bool', 'methods' => ['withVerifyPeer']],
    ];

    /**
     * @return array{type: string, min?: int, max?: int, positive?: bool, methods: list<string>}|null
     */
    public static function fieldSpec(string $protocol, string $field): ?array
    {
        if (isset(self::COMMON_FIELDS[$field])) {
            return self::COMMON_FIELDS[$field];
        }

        if ($protocol === 'mqtt') {
            return self::MQTT_FIELDS[$field] ?? null;
        }

        if ($protocol === 'soap' || $protocol === 'rpc') {
            return self::SOAP_RPC_FIELDS[$field] ?? null;
        }

        return null;
    }

    /**
     * @return list<string>
     */
    public static function allPaths(): array
    {
        $paths = [];
        foreach (array_keys(self::OPTIONAL_POLICY_CLASSES) as $protocol) {
            $fields = $protocol === 'mqtt'
                ? [...array_keys(self::COMMON_FIELDS), ...array_keys(self::MQTT_FIELDS)]
                : [...array_keys(self::COMMON_FIELDS), ...array_keys(self::SOAP_RPC_FIELDS)];

            foreach ($fields as $field) {
                $paths[] = $protocol.'.'.$field;
            }
        }

        return $paths;
    }
}
