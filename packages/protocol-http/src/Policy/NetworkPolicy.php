<?php

declare(strict_types=1);

namespace Alama\Arazzo\Protocol\Http\Policy;

use Alama\Arazzo\Protocol\Http\Exceptions\InvalidHttpPolicyException;
use Alama\Arazzo\Protocol\Http\Execution\IpNetworkMatcher;

/**
 * Immutable SSRF target-filtering value object governing allowed URI schemes,
 * host allow/deny lists, link-local/metadata blocking, private-network blocking,
 * and opt-in fail-closed rejection of unresolvable hostnames.
 */
final readonly class NetworkPolicy
{
    /** @var list<string> */
    public const array DEFAULT_ALLOWED_SCHEMES = ['http', 'https'];

    public const bool DEFAULT_BLOCK_LINK_LOCAL = true;

    public const bool DEFAULT_BLOCK_PRIVATE_NETWORKS = false;

    public const bool DEFAULT_BLOCK_UNRESOLVABLE = false;

    /** @var list<string> */
    public array $allowedSchemes;

    /** @var list<string> */
    public array $allowedHosts;

    /** @var list<string> */
    public array $deniedHosts;

    /**
     * When true, hostnames that resolve to zero IP addresses across DNS and OS
     * host lookups are rejected fail-closed instead of failing open.
     */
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
        $normalizedSchemes = self::normalizeValues($allowedSchemes);
        if ($normalizedSchemes === []) {
            throw InvalidHttpPolicyException::emptyAllowedSchemes();
        }

        $this->allowedSchemes = $normalizedSchemes;
        $this->allowedHosts = self::normalizeValues($allowedHosts, asHost: true);
        $this->deniedHosts = self::normalizeValues($deniedHosts, asHost: true);
        $this->blockUnresolvable = self::defaultBlockUnresolvable();
    }

    public static function default(): self
    {
        return new self();
    }

    /**
     * Fail-closed preset for untrusted or multi-tenant environments: blocks
     * link-local, private/loopback networks, and unresolvable hostnames.
     */
    public static function strict(): self
    {
        return (new self(
            blockLinkLocal: true,
            blockPrivateNetworks: true,
        ))->withBlockUnresolvable(true);
    }

    public function allowsScheme(string $scheme): bool
    {
        return in_array(strtolower($scheme), $this->allowedSchemes, true);
    }

    public function allowsHost(string $host): bool
    {
        $normalized = IpNetworkMatcher::normalizeHost($host);
        if ($normalized === '' || IpNetworkMatcher::isNonCanonicalIpv4($normalized)) {
            return false;
        }

        if ($this->blockPrivateNetworks && IpNetworkMatcher::isLocalhost($normalized)) {
            return false;
        }

        if (IpNetworkMatcher::matchesAnyPattern($normalized, $this->deniedHosts)) {
            return false;
        }

        if ($this->allowedHosts !== [] && !IpNetworkMatcher::matchesAnyPattern($normalized, $this->allowedHosts)) {
            return false;
        }

        if (IpNetworkMatcher::isIpLiteral($normalized)) {
            return $this->allowsIp($normalized);
        }

        return true;
    }

    public function allowsIp(string $ip): bool
    {
        $normalized = IpNetworkMatcher::normalizeHost($ip);
        if (!IpNetworkMatcher::isIpLiteral($normalized)) {
            return false;
        }

        if (IpNetworkMatcher::matchesAnyPattern($normalized, $this->deniedHosts)) {
            return false;
        }

        if ($this->blockLinkLocal && IpNetworkMatcher::isLinkLocal($normalized)) {
            return false;
        }

        if ($this->blockPrivateNetworks && IpNetworkMatcher::isPrivateNetwork($normalized)) {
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
     * @param  list<string>  $items
     * @return list<string>
     */
    private static function normalizeValues(array $items, bool $asHost = false): array
    {
        $normalized = [];
        foreach ($items as $item) {
            $clean = $asHost ? IpNetworkMatcher::normalizeHost($item) : strtolower(trim($item));
            if ($clean !== '' && !in_array($clean, $normalized, true)) {
                $normalized[] = $clean;
            }
        }

        return $normalized;
    }
}
