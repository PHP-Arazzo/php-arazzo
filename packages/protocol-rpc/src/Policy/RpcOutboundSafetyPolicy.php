<?php

declare(strict_types=1);

namespace Alama\Arazzo\Protocol\Rpc\Policy;

use Alama\Arazzo\Protocol\Rpc\Exceptions\InvalidRpcPolicyException;
use Alama\Arazzo\Protocol\Rpc\Execution\RpcIpNetworkMatcher;

/**
 * Immutable outbound SSRF target-filtering policy for RPC execution.
 *
 * Defaults restrict outbound RPC calls to `http`/`https` schemes while blocking
 * `localhost`/`*.localhost`, non-canonical IPv4 literals, link-local ranges,
 * loopback/private/CGNAT ranges, and IPv4-embedded IPv6/NAT64 equivalents.
 * Local test servers can explicitly opt in via `withBlockPrivateNetworks(false)`.
 */
final readonly class RpcOutboundSafetyPolicy
{
    /** @var list<string> */
    public const array DEFAULT_ALLOWED_SCHEMES = ['http', 'https'];

    public const bool DEFAULT_BLOCK_LINK_LOCAL = true;

    public const bool DEFAULT_BLOCK_PRIVATE = true;

    public const bool DEFAULT_BLOCK_UNRESOLVABLE = false;

    /** @var list<string> */
    public array $allowedSchemes;

    /**
     * @param  list<string>  $allowedSchemes
     */
    public function __construct(
        array $allowedSchemes = self::DEFAULT_ALLOWED_SCHEMES,
        public bool $blockLinkLocal = self::DEFAULT_BLOCK_LINK_LOCAL,
        public bool $blockPrivateNetworks = self::DEFAULT_BLOCK_PRIVATE,
        public bool $blockUnresolvable = self::DEFAULT_BLOCK_UNRESOLVABLE,
    ) {
        $normalized = self::normalizeSchemes($allowedSchemes);
        if ($normalized === []) {
            throw InvalidRpcPolicyException::emptyAllowedSchemes();
        }

        $this->allowedSchemes = $normalized;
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
        return $this->with(allowedSchemes: $allowedSchemes);
    }

    public function withBlockLinkLocal(bool $blockLinkLocal = true): self
    {
        return $this->with(blockLinkLocal: $blockLinkLocal);
    }

    public function withBlockPrivateNetworks(bool $blockPrivateNetworks = true): self
    {
        return $this->with(blockPrivateNetworks: $blockPrivateNetworks);
    }

    public function withBlockUnresolvable(bool $blockUnresolvable = true): self
    {
        return $this->with(blockUnresolvable: $blockUnresolvable);
    }

    /**
     * @param  list<string>|null  $allowedSchemes
     */
    private function with(
        ?array $allowedSchemes = null,
        ?bool $blockLinkLocal = null,
        ?bool $blockPrivateNetworks = null,
        ?bool $blockUnresolvable = null,
    ): self {
        return new self(
            allowedSchemes: $allowedSchemes ?? $this->allowedSchemes,
            blockLinkLocal: $blockLinkLocal ?? $this->blockLinkLocal,
            blockPrivateNetworks: $blockPrivateNetworks ?? $this->blockPrivateNetworks,
            blockUnresolvable: $blockUnresolvable ?? $this->blockUnresolvable,
        );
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
            if ($clean !== '' && !in_array($clean, $normalized, true)) {
                $normalized[] = $clean;
            }
        }

        return $normalized;
    }
}
