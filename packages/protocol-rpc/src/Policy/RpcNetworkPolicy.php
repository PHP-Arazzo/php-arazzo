<?php

declare(strict_types=1);

namespace Alama\Arazzo\Protocol\Rpc\Policy;

use Alama\Arazzo\Protocol\Rpc\Exceptions\InvalidRpcPolicyException;
use Alama\Arazzo\Protocol\Rpc\Execution\RpcIpNetworkMatcher;

/**
 * Immutable outbound RPC network SSRF policy governing allowed URI schemes,
 * host allow/deny lists, link-local/metadata blocking, private/loopback
 * network blocking, and fail-closed unresolvable hostname rejection.
 */
final readonly class RpcNetworkPolicy
{
    /** @var list<string> */
    public const array DEFAULT_ALLOWED_SCHEMES = ['http', 'https'];

    public const bool DEFAULT_BLOCK_LINK_LOCAL = true;

    public const bool DEFAULT_BLOCK_PRIVATE = true;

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
        public bool $blockPrivateNetworks = self::DEFAULT_BLOCK_PRIVATE,
    ) {
        $normalizedSchemes = self::normalizeValues($allowedSchemes);
        if ($normalizedSchemes === []) {
            throw InvalidRpcPolicyException::emptyAllowedSchemes();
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

    public function allowsScheme(string $scheme): bool
    {
        return in_array(strtolower($scheme), $this->allowedSchemes, true);
    }

    public function allowsHost(string $host): bool
    {
        $normalized = RpcIpNetworkMatcher::normalizeHost($host);
        if ($normalized === '' || RpcIpNetworkMatcher::isNonCanonicalIpv4($normalized)) {
            return false;
        }

        if ($this->blockPrivateNetworks && RpcIpNetworkMatcher::isLocalhost($normalized)) {
            return false;
        }

        if (RpcIpNetworkMatcher::matchesAnyPattern($normalized, $this->deniedHosts)) {
            return false;
        }

        if ($this->allowedHosts !== [] && !RpcIpNetworkMatcher::matchesAnyPattern($normalized, $this->allowedHosts)) {
            return false;
        }

        if (RpcIpNetworkMatcher::isIpLiteral($normalized)) {
            return $this->allowsIp($normalized);
        }

        return true;
    }

    public function allowsIp(string $ip): bool
    {
        $normalized = RpcIpNetworkMatcher::normalizeHost($ip);
        if (!RpcIpNetworkMatcher::isIpLiteral($normalized)) {
            return false;
        }

        if (RpcIpNetworkMatcher::matchesAnyPattern($normalized, $this->deniedHosts)) {
            return false;
        }

        if ($this->blockLinkLocal && RpcIpNetworkMatcher::isLinkLocal($normalized)) {
            return false;
        }

        if ($this->blockPrivateNetworks && RpcIpNetworkMatcher::isPrivateNetwork($normalized)) {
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
            $clean = $asHost ? RpcIpNetworkMatcher::normalizeHost($item) : strtolower(trim($item));
            if ($clean !== '' && !in_array($clean, $normalized, true)) {
                $normalized[] = $clean;
            }
        }

        return $normalized;
    }
}
