<?php

declare(strict_types=1);

namespace Alama\Arazzo\Cli\Config;

use Alama\Arazzo\Cli\Exceptions\CliConfigException;
use ReflectionClass;

/**
 * Handles optional protocol policy namespaces (`soap.*`, `rpc.*`, `mqtt.*`).
 *
 * When an optional protocol package class exists, validates and reflects live
 * against `$className::default()` (and its sub-policy objects like `network` /
 * `transfer`). Only uninstalled optional packages (e.g. `mqtt` prior to
 * `php-arazzo/arazzo-protocol-mqtt`) fall back to minimal schema descriptors.
 *
 * @internal
 */
final readonly class OptionalProtocolPathRule implements PolicyPathRule
{
    /** @var array<string, string> */
    public const array PROTOCOL_CLASSES = [
        'soap' => 'Alama\Arazzo\Protocol\Soap\Policy\SoapPolicy',
        'rpc' => 'Alama\Arazzo\Protocol\Rpc\Policy\RpcOutboundSafetyPolicy',
        'mqtt' => 'Alama\Arazzo\Protocol\Mqtt\Policy\MqttPolicy',
    ];

    /** @var array<string, array{type: string, min?: int, max?: int, positive?: bool}> */
    private const array UNINSTALLED_MQTT_FIELDS = [
        'network.blockPrivateNetworks' => ['type' => 'bool'],
        'network.blockLinkLocal' => ['type' => 'bool'],
        'network.blockUnresolvable' => ['type' => 'bool'],
        'network.allowedSchemes' => ['type' => 'list'],
        'network.allowedHosts' => ['type' => 'list'],
        'network.deniedHosts' => ['type' => 'list'],
        'transfer.maxBytes' => ['type' => 'int', 'min' => 1, 'max' => 268_435_455],
        'transfer.connectTimeout' => ['type' => 'float', 'positive' => true],
        'transfer.defaultQos' => ['type' => 'int', 'min' => 0, 'max' => 1],
        'transfer.keepAliveSeconds' => ['type' => 'int', 'min' => 0, 'max' => 65535],
        'transfer.verifyPeer' => ['type' => 'bool'],
    ];

    public function __construct(
        private PolicyValueParser $parser = new PolicyValueParser(),
        private PolicyObjectBinder $objectBinder = new PolicyObjectBinder(),
    ) {}

    public function apply(CliConfig $config, string $path, mixed $value): ?CliConfig
    {
        $parts = explode('.', $path, 2);
        $protocol = $parts[0];
        $field = $parts[1] ?? '';

        if (!isset(self::PROTOCOL_CLASSES[$protocol])) {
            return null;
        }

        if ($field === '') {
            throw CliConfigException::unknownPolicyPath($path);
        }

        $parsed = $this->validateAndParse($protocol, $field, $value, $path);

        return $config->withProtocol($config->protocol->withOverride($protocol, $field, $parsed));
    }

    public function isListPath(string $path): bool
    {
        $parts = explode('.', $path, 2);
        $protocol = $parts[0];
        $field = $parts[1] ?? '';

        if (!isset(self::PROTOCOL_CLASSES[$protocol]) || $field === '') {
            return false;
        }

        $resolved = $this->resolveLiveTarget(self::PROTOCOL_CLASSES[$protocol], $field);
        if ($resolved !== null) {
            return $this->objectBinder->isListWither($resolved[0], $resolved[1]);
        }

        return $protocol === 'mqtt'
            && (self::UNINSTALLED_MQTT_FIELDS[$field]['type'] ?? null) === 'list';
    }

    public function knownPaths(): array
    {
        $paths = [];
        foreach (self::PROTOCOL_CLASSES as $protocol => $className) {
            $paths = [...$paths, ...$this->pathsForProtocol($protocol, $className)];
        }

        return $paths;
    }

    private function validateAndParse(string $protocol, string $field, mixed $value, string $path): mixed
    {
        $className = self::PROTOCOL_CLASSES[$protocol];
        $resolved = $this->resolveLiveTarget($className, $field);

        if ($resolved !== null) {
            [$target, $method] = $resolved;
            $parsed = $this->objectBinder->parseFieldValue($target, $method, $value, $path);

            if (!in_array($field, ['transfer.connectTimeout', 'transfer.timeoutSeconds'], true)) {
                $this->objectBinder->apply($target, $method, $value, $path);
            }

            return $parsed;
        }

        if (!class_exists($className) && $protocol === 'mqtt' && isset(self::UNINSTALLED_MQTT_FIELDS[$field])) {
            $spec = self::UNINSTALLED_MQTT_FIELDS[$field];

            return $this->parser->parseTyped($spec['type'], $value, $path, $spec);
        }

        throw CliConfigException::unknownPolicyPath($path);
    }

    /**
     * @return array{0: object, 1: string}|null
     */
    private function resolveLiveTarget(string $className, string $field): ?array
    {
        if (!class_exists($className) || !method_exists($className, 'default')) {
            return null;
        }

        $root = $className::default();
        if (!is_object($root)) {
            return null;
        }

        if (str_contains($field, '.')) {
            [$sub, $leaf] = explode('.', $field, 2);
            $ref = new ReflectionClass($root);
            if ($ref->hasProperty($sub) && $ref->getProperty($sub)->isPublic()) {
                $subObj = $ref->getProperty($sub)->getValue($root);
                $method = 'with'.ucfirst($leaf);
                if (is_object($subObj) && $this->objectBinder->supportsWither($subObj, $method)) {
                    return [$subObj, $method];
                }
            }

            return null;
        }

        $method = 'with'.ucfirst($field);

        return $this->objectBinder->supportsWither($root, $method) ? [$root, $method] : null;
    }

    /**
     * @return list<string>
     */
    private function pathsForProtocol(string $protocol, string $className): array
    {
        if (!class_exists($className) || !method_exists($className, 'default')) {
            return $protocol === 'mqtt'
                ? array_map(static fn (string $f): string => 'mqtt.'.$f, array_keys(self::UNINSTALLED_MQTT_FIELDS))
                : [];
        }

        $root = $className::default();
        if (!is_object($root)) {
            return [];
        }

        $paths = array_map(
            static fn (string $field): string => $protocol.'.'.$field,
            $this->objectBinder->scalarFields($root),
        );

        foreach (new ReflectionClass($root)->getProperties() as $prop) {
            if (!$prop->isPublic()) {
                continue;
            }
            $subObj = $prop->getValue($root);
            if (!is_object($subObj)) {
                continue;
            }
            foreach ($this->objectBinder->scalarFields($subObj) as $leaf) {
                $paths[] = $protocol.'.'.$prop->getName().'.'.$leaf;
            }
        }

        return $paths;
    }
}
