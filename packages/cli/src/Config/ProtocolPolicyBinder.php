<?php

declare(strict_types=1);

namespace Alama\Arazzo\Cli\Config;

use Alama\Arazzo\Cli\Exceptions\CliConfigException;

/**
 * Validates and records optional protocol-specific settings (`soap.*`, `rpc.*`,
 * `mqtt.*`) into {@see ProtocolConfig}.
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

        $parsed = $this->parseProtocolField($field, $value, $path);

        return $config->withOverride($protocol, $field, $parsed);
    }

    private function parseProtocolField(string $field, mixed $value, string $path): mixed
    {
        return match ($field) {
            'network.blockPrivateNetworks',
            'network.blockLinkLocal',
            'network.blockUnresolvable',
            'transfer.allowUnsafeClient' => $this->parser->parseBool($value, $path),
            'network.allowedSchemes',
            'network.allowedHosts',
            'network.deniedHosts' => $this->parser->parseStringList($value, $path),
            'network.maxBytes',
            'transfer.maxResponseBytes',
            'transfer.maxBytes' => $this->parser->parseInt($value, $path, 1),
            'network.connectTimeoutSeconds',
            'network.connectTimeout',
            'network.timeoutSeconds',
            'transfer.connectTimeout',
            'transfer.connectTimeoutSeconds',
            'transfer.timeout',
            'transfer.timeoutSeconds' => $this->parser->parseFloat($value, $path, true),
            default => throw CliConfigException::unknownPolicyPath($path),
        };
    }
}
