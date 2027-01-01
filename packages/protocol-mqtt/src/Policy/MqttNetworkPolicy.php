<?php

declare(strict_types=1);

namespace Alama\Arazzo\Protocol\Mqtt\Policy;

use Alama\Arazzo\Protocol\Mqtt\Exceptions\InvalidMqttPolicyException;
use Alama\Arazzo\Protocol\Mqtt\Security\MqttIpNetworkMatcher;

/**
 * Immutable outbound MQTT network SSRF policy governing allowed URI schemes,
 * host allow/deny lists, link-local/metadata blocking, private/loopback
 * network blocking, and fail-closed unresolvable hostname rejection.
 */
final readonly class MqttNetworkPolicy
{
    /** @var list<string> */
    public const array DEFAULT_ALLOWED_SCHEMES = ['mqtt', 'mqtts'];

    public const bool DEFAULT_BLOCK_LINK_LOCAL = true;

    public const bool DEFAULT_BLOCK_PRIVATE_NETWORKS = true;

    public const bool DEFAULT_BLOCK_UNRESOLVABLE = false;

    /** @var list<string> */
    public array $allowedSchemes;

    /** @var list<string> */
    public array $allowedHosts;

    /** @var list<string> */
    public array $deniedHosts;

    public bool $blockUnresolvable;

    /**
     * @param  list<string>  $allowedSchemes
     * @param  list<string>  $allowedHosts
     * @param  list<string>  $deniedHosts
     */
    public function __construct(
        array $allowedSchemes = self::DEFAULT_ALLOWED_SCHEMES,
        array $allowedHosts = [],
        array $deniedHosts = [],
        public bool $blockLinkLocal = self::DEFAULT_BLOCK_LINK_LOCAL,
        public bool $blockPrivateNetworks = self::DEFAULT_BLOCK_PRIVATE_NETWORKS,
    ) {
        $this->allowedSchemes = self::normalizeSchemes($allowedSchemes);
        $this->allowedHosts = self::normalizeHostList($allowedHosts, 'allowedHosts');
        $this->deniedHosts = self::normalizeHostList($deniedHosts, 'deniedHosts');
        $this->blockUnresolvable = self::defaultBlockUnresolvable();
    }

    public static function default(): self
    {
        return new self();
    }

    public static function strict(): self
    {
        return self::default()->withBlockUnresolvable(true);
    }

    public function allowsScheme(string $scheme): bool
    {
        return in_array(strtolower($scheme), $this->allowedSchemes, true);
    }

    public function allowsHost(string $host): bool
    {
        $normalized = MqttIpNetworkMatcher::normalizeHost($host);
        if ($normalized === '' || MqttIpNetworkMatcher::isNonCanonicalIpv4($normalized)) {
            return false;
        }

        if ($this->blockPrivateNetworks && MqttIpNetworkMatcher::isLocalhost($normalized)) {
            return false;
        }

        if (MqttIpNetworkMatcher::matchesAnyPattern($normalized, $this->deniedHosts)) {
            return false;
        }

        if ($this->allowedHosts !== [] && !MqttIpNetworkMatcher::matchesAnyPattern($normalized, $this->allowedHosts)) {
            return false;
        }

        if (MqttIpNetworkMatcher::isIpLiteral($normalized)) {
            return $this->allowsIp($normalized);
        }

        return true;
    }

    public function allowsIp(string $ip): bool
    {
        $normalized = MqttIpNetworkMatcher::normalizeHost($ip);
        if (!MqttIpNetworkMatcher::isIpLiteral($normalized)) {
            return false;
        }

        if (MqttIpNetworkMatcher::matchesAnyPattern($normalized, $this->deniedHosts)) {
            return false;
        }

        if ($this->blockLinkLocal && MqttIpNetworkMatcher::isLinkLocal($normalized)) {
            return false;
        }

        if ($this->blockPrivateNetworks && MqttIpNetworkMatcher::isPrivateNetwork($normalized)) {
            return false;
        }

        return true;
    }

    /**
     * @param  list<string>  $allowedSchemes
     */
    public function withAllowedSchemes(array $allowedSchemes): self
    {
        return (new self(
            allowedSchemes: $allowedSchemes,
            allowedHosts: $this->allowedHosts,
            deniedHosts: $this->deniedHosts,
            blockLinkLocal: $this->blockLinkLocal,
            blockPrivateNetworks: $this->blockPrivateNetworks,
        ))->withBlockUnresolvable($this->blockUnresolvable);
    }

    /**
     * @param  list<string>  $allowedHosts
     */
    public function withAllowedHosts(array $allowedHosts): self
    {
        return (new self(
            allowedSchemes: $this->allowedSchemes,
            allowedHosts: $allowedHosts,
            deniedHosts: $this->deniedHosts,
            blockLinkLocal: $this->blockLinkLocal,
            blockPrivateNetworks: $this->blockPrivateNetworks,
        ))->withBlockUnresolvable($this->blockUnresolvable);
    }

    /**
     * @param  list<string>  $deniedHosts
     */
    public function withDeniedHosts(array $deniedHosts): self
    {
        return (new self(
            allowedSchemes: $this->allowedSchemes,
            allowedHosts: $this->allowedHosts,
            deniedHosts: $deniedHosts,
            blockLinkLocal: $this->blockLinkLocal,
            blockPrivateNetworks: $this->blockPrivateNetworks,
        ))->withBlockUnresolvable($this->blockUnresolvable);
    }

    public function withBlockLinkLocal(bool $blockLinkLocal = true): self
    {
        return (new self(
            allowedSchemes: $this->allowedSchemes,
            allowedHosts: $this->allowedHosts,
            deniedHosts: $this->deniedHosts,
            blockLinkLocal: $blockLinkLocal,
            blockPrivateNetworks: $this->blockPrivateNetworks,
        ))->withBlockUnresolvable($this->blockUnresolvable);
    }

    public function withBlockPrivateNetworks(bool $blockPrivateNetworks = true): self
    {
        return (new self(
            allowedSchemes: $this->allowedSchemes,
            allowedHosts: $this->allowedHosts,
            deniedHosts: $this->deniedHosts,
            blockLinkLocal: $this->blockLinkLocal,
            blockPrivateNetworks: $blockPrivateNetworks,
        ))->withBlockUnresolvable($this->blockUnresolvable);
    }

    public function withBlockUnresolvable(bool $blockUnresolvable = true): self
    {
        if ($this->blockUnresolvable === $blockUnresolvable) {
            return $this;
        }

        return clone $this;
    }

    private function __clone(): void
    {
        $this->blockUnresolvable = !$this->blockUnresolvable;
    }

    private static function defaultBlockUnresolvable(): bool
    {
        return self::DEFAULT_BLOCK_UNRESOLVABLE;
    }

    /**
     * @param  list<string>  $schemes
     * @return list<string>
     */
    private static function normalizeSchemes(array $schemes): array
    {
        $normalized = [];
        foreach ($schemes as $scheme) {
            $clean = strtolower(trim($scheme));
            if ($clean === '') {
                continue;
            }
            if (!in_array($clean, self::DEFAULT_ALLOWED_SCHEMES, true)) {
                throw InvalidMqttPolicyException::unsupportedScheme($clean);
            }
            if (!in_array($clean, $normalized, true)) {
                $normalized[] = $clean;
            }
        }

        if ($normalized === []) {
            throw InvalidMqttPolicyException::emptyAllowedSchemes();
        }

        return $normalized;
    }

    /**
     * @param  list<string>  $hosts
     * @return list<string>
     */
    private static function normalizeHostList(array $hosts, string $field): array
    {
        $normalized = [];
        foreach ($hosts as $host) {
            $clean = MqttIpNetworkMatcher::normalizeHost($host);
            if ($clean !== '' && !in_array($clean, $normalized, true)) {
                $normalized[] = $clean;
            }
        }

        if ($hosts !== [] && $normalized === []) {
            throw InvalidMqttPolicyException::emptyNormalizedHostList($field);
        }

        return $normalized;
    }
}
