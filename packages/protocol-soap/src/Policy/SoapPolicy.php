<?php

declare(strict_types=1);

namespace Alama\Arazzo\Protocol\Soap\Policy;

use Alama\Arazzo\Protocol\Soap\Exceptions\InvalidSoapPolicyException;
use Alama\Arazzo\Protocol\Soap\Execution\SoapNetworkMatcher;

/**
 * Immutable outbound SOAP safety policy governing allowed URI schemes,
 * host allow/deny lists, link-local/metadata blocking, and private/loopback
 * network blocking (enabled by default).
 */
final readonly class SoapPolicy
{
    /** @var list<string> */
    public const array DEFAULT_ALLOWED_SCHEMES = ['http', 'https'];

    public const bool DEFAULT_BLOCK_LINK_LOCAL = true;

    public const bool DEFAULT_BLOCK_PRIVATE_NETWORKS = true;

    /** @var list<string> */
    public array $allowedSchemes;

    /** @var list<string> */
    public array $allowedHosts;

    /** @var list<string> */
    public array $deniedHosts;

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
            throw InvalidSoapPolicyException::emptyAllowedSchemes();
        }

        $this->allowedSchemes = $normalizedSchemes;
        $this->allowedHosts = self::normalizeValues($allowedHosts, asHost: true);
        $this->deniedHosts = self::normalizeValues($deniedHosts, asHost: true);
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
        $normalized = SoapNetworkMatcher::normalizeHost($host);
        if ($normalized === '' || SoapNetworkMatcher::isNonCanonicalIpv4($normalized)) {
            return false;
        }

        if ($this->blockPrivateNetworks && SoapNetworkMatcher::isLocalhost($normalized)) {
            return false;
        }

        if (SoapNetworkMatcher::matchesAnyPattern($normalized, $this->deniedHosts)) {
            return false;
        }

        if ($this->allowedHosts !== [] && !SoapNetworkMatcher::matchesAnyPattern($normalized, $this->allowedHosts)) {
            return false;
        }

        if (SoapNetworkMatcher::isIpLiteral($normalized)) {
            return $this->allowsIp($normalized);
        }

        return true;
    }

    public function allowsIp(string $ip): bool
    {
        $normalized = SoapNetworkMatcher::normalizeHost($ip);
        if (!SoapNetworkMatcher::isIpLiteral($normalized)) {
            return false;
        }

        if (SoapNetworkMatcher::matchesAnyPattern($normalized, $this->deniedHosts)) {
            return false;
        }

        if ($this->blockLinkLocal && SoapNetworkMatcher::isLinkLocal($normalized)) {
            return false;
        }

        if ($this->blockPrivateNetworks && SoapNetworkMatcher::isPrivateNetwork($normalized)) {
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

    /**
     * @param  list<string>  $allowedHosts
     */
    public function withAllowedHosts(array $allowedHosts): self
    {
        return $this->with(allowedHosts: $allowedHosts);
    }

    /**
     * @param  list<string>  $deniedHosts
     */
    public function withDeniedHosts(array $deniedHosts): self
    {
        return $this->with(deniedHosts: $deniedHosts);
    }

    public function withBlockLinkLocal(bool $blockLinkLocal = true): self
    {
        return $this->with(blockLinkLocal: $blockLinkLocal);
    }

    public function withBlockPrivateNetworks(bool $blockPrivateNetworks = true): self
    {
        return $this->with(blockPrivateNetworks: $blockPrivateNetworks);
    }

    /**
     * @param  list<string>|null  $allowedSchemes
     * @param  list<string>|null  $allowedHosts
     * @param  list<string>|null  $deniedHosts
     */
    private function with(
        ?array $allowedSchemes = null,
        ?array $allowedHosts = null,
        ?array $deniedHosts = null,
        ?bool $blockLinkLocal = null,
        ?bool $blockPrivateNetworks = null,
    ): self {
        return new self(
            allowedSchemes: $allowedSchemes ?? $this->allowedSchemes,
            allowedHosts: $allowedHosts ?? $this->allowedHosts,
            deniedHosts: $deniedHosts ?? $this->deniedHosts,
            blockLinkLocal: $blockLinkLocal ?? $this->blockLinkLocal,
            blockPrivateNetworks: $blockPrivateNetworks ?? $this->blockPrivateNetworks,
        );
    }

    /**
     * @param  list<string>  $items
     * @return list<string>
     */
    private static function normalizeValues(array $items, bool $asHost = false): array
    {
        $normalized = [];
        foreach ($items as $item) {
            $clean = $asHost ? SoapNetworkMatcher::normalizeHost($item) : strtolower(trim($item));
            if ($clean !== '' && !in_array($clean, $normalized, true)) {
                $normalized[] = $clean;
            }
        }

        return $normalized;
    }
}
