<?php

declare(strict_types=1);

namespace Alama\Arazzo\Cli\Config;

use Alama\Arazzo\Cli\Exceptions\CliConfigException;

/**
 * Validates and records optional protocol-specific settings (`soap.*`, `rpc.*`,
 * `mqtt.*`) into {@see ProtocolConfig}, enforcing per-protocol field scoping.
 *
 * @internal
 */
final readonly class ProtocolPolicyBinder
{
    public function __construct(
        private PolicyValueParser $parser = new PolicyValueParser(),
    ) {}

    public function apply(ProtocolConfig $config, string $path, mixed $value): ProtocolConfig
    {
        $parts = explode('.', $path, 2);
        $protocol = $parts[0];
        $field = $parts[1] ?? '';

        if (!in_array($protocol, ['soap', 'rpc', 'mqtt'], true) || $field === '') {
            throw CliConfigException::unknownPolicyPath($path);
        }

        $parsed = $this->parseProtocolField($protocol, $field, $value, $path);

        return $config->withOverride($protocol, $field, $parsed);
    }

    private function parseProtocolField(string $protocol, string $field, mixed $value, string $path): mixed
    {
        $common = $this->parseCommonField($field, $value, $path);
        if ($common !== null) {
            return $common;
        }

        if ($protocol === 'mqtt') {
            return $this->parseMqttField($field, $value, $path);
        }

        return $this->parseSoapRpcField($field, $value, $path);
    }

    private function parseCommonField(string $field, mixed $value, string $path): mixed
    {
        return match ($field) {
            'network.blockPrivateNetworks',
            'network.blockLinkLocal',
            'network.blockUnresolvable' => $this->parser->parseBool($value, $path),
            'network.allowedSchemes',
            'network.allowedHosts',
            'network.deniedHosts' => $this->parser->parseStringList($value, $path),
            'network.maxBytes',
            'transfer.maxResponseBytes',
            'transfer.maxBytes' => $this->parser->parseInt($value, $path, 1),
            'network.connectTimeoutSeconds',
            'network.connectTimeout',
            'transfer.connectTimeout',
            'transfer.connectTimeoutSeconds' => $this->parser->parseFloat($value, $path, true),
            default => null,
        };
    }

    private function parseSoapRpcField(string $field, mixed $value, string $path): mixed
    {
        return match ($field) {
            'transfer.allowUnsafeClient' => $this->parser->parseBool($value, $path),
            'network.timeoutSeconds',
            'transfer.timeout',
            'transfer.timeoutSeconds' => $this->parser->parseFloat($value, $path, true),
            default => throw CliConfigException::unknownPolicyPath($path),
        };
    }

    private function parseMqttField(string $field, mixed $value, string $path): mixed
    {
        return match ($field) {
            'transfer.defaultQos' => $this->parseBoundedInt($value, $path, 0, 1),
            'transfer.keepAliveSeconds' => $this->parseBoundedInt($value, $path, 0, 65535),
            'transfer.verifyPeer' => $this->parser->parseBool($value, $path),
            default => throw CliConfigException::unknownPolicyPath($path),
        };
    }

    private function parseBoundedInt(mixed $value, string $path, int $min, int $max): int
    {
        $parsed = $this->parser->parseInt($value, $path, $min);
        if ($parsed > $max) {
            throw CliConfigException::invalidValue($path, sprintf('must be <= %d', $max));
        }

        return $parsed;
    }
}
