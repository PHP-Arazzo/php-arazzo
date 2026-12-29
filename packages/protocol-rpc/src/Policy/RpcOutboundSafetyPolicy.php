<?php

declare(strict_types=1);

namespace Alama\Arazzo\Protocol\Rpc\Policy;

/**
 * Immutable outbound SSRF target-filtering and wire-transfer safety policy
 * for RPC execution.
 *
 * Defaults restrict outbound RPC calls to `http`/`https` schemes while blocking
 * `localhost`/`*.localhost`, non-canonical IPv4 literals, link-local ranges,
 * loopback/private/CGNAT ranges, and IPv4-embedded IPv6/NAT64 equivalents,
 * alongside response byte caps, connect/total timeouts, and fail-closed client
 * pinning enforcement.
 */
final readonly class RpcOutboundSafetyPolicy
{
    /** @var list<string> */
    public const array DEFAULT_ALLOWED_SCHEMES = RpcNetworkPolicy::DEFAULT_ALLOWED_SCHEMES;

    public const bool DEFAULT_BLOCK_LINK_LOCAL = RpcNetworkPolicy::DEFAULT_BLOCK_LINK_LOCAL;

    public const bool DEFAULT_BLOCK_PRIVATE = RpcNetworkPolicy::DEFAULT_BLOCK_PRIVATE;

    public const bool DEFAULT_BLOCK_UNRESOLVABLE = RpcNetworkPolicy::DEFAULT_BLOCK_UNRESOLVABLE;

    public const int DEFAULT_MAX_RESPONSE_BYTES = RpcTransferPolicy::DEFAULT_MAX_RESPONSE_BYTES;

    public const float DEFAULT_CONNECT_TIMEOUT = RpcTransferPolicy::DEFAULT_CONNECT_TIMEOUT;

    public const float DEFAULT_TIMEOUT_SECONDS = RpcTransferPolicy::DEFAULT_TIMEOUT_SECONDS;

    public const bool DEFAULT_ALLOW_UNSAFE_CLIENT = RpcTransferPolicy::DEFAULT_ALLOW_UNSAFE_CLIENT;

    /** @var list<string> */
    public array $allowedSchemes;

    /** @var list<string> */
    public array $allowedHosts;

    /** @var list<string> */
    public array $deniedHosts;

    public bool $blockLinkLocal;

    public bool $blockPrivateNetworks;

    public bool $blockUnresolvable;

    public int $maxResponseBytes;

    public float $connectTimeout;

    public float $timeoutSeconds;

    public bool $allowUnsafeClient;

    public function __construct(
        public RpcNetworkPolicy $network = new RpcNetworkPolicy(),
        public RpcTransferPolicy $transfer = new RpcTransferPolicy(),
    ) {
        $this->allowedSchemes = $network->allowedSchemes;
        $this->allowedHosts = $network->allowedHosts;
        $this->deniedHosts = $network->deniedHosts;
        $this->blockLinkLocal = $network->blockLinkLocal;
        $this->blockPrivateNetworks = $network->blockPrivateNetworks;
        $this->blockUnresolvable = $network->blockUnresolvable;
        $this->maxResponseBytes = $transfer->maxResponseBytes;
        $this->connectTimeout = $transfer->connectTimeout;
        $this->timeoutSeconds = $transfer->timeoutSeconds;
        $this->allowUnsafeClient = $transfer->allowUnsafeClient;
    }

    public static function default(): self
    {
        return new self();
    }

    public function allowsScheme(string $scheme): bool
    {
        return $this->network->allowsScheme($scheme);
    }

    public function allowsHost(string $host): bool
    {
        return $this->network->allowsHost($host);
    }

    public function allowsIp(string $ip): bool
    {
        return $this->network->allowsIp($ip);
    }

    public function withNetwork(RpcNetworkPolicy $network): self
    {
        return new self($network, $this->transfer);
    }

    public function withTransfer(RpcTransferPolicy $transfer): self
    {
        return new self($this->network, $transfer);
    }

    /**
     * @param  list<string>  $allowedSchemes
     */
    public function withAllowedSchemes(array $allowedSchemes): self
    {
        return new self($this->network->withAllowedSchemes($allowedSchemes), $this->transfer);
    }

    /**
     * @param  list<string>  $allowedHosts
     */
    public function withAllowedHosts(array $allowedHosts): self
    {
        return new self($this->network->withAllowedHosts($allowedHosts), $this->transfer);
    }

    /**
     * @param  list<string>  $deniedHosts
     */
    public function withDeniedHosts(array $deniedHosts): self
    {
        return new self($this->network->withDeniedHosts($deniedHosts), $this->transfer);
    }

    public function withBlockLinkLocal(bool $blockLinkLocal = true): self
    {
        return new self($this->network->withBlockLinkLocal($blockLinkLocal), $this->transfer);
    }

    public function withBlockPrivateNetworks(bool $blockPrivateNetworks = true): self
    {
        return new self($this->network->withBlockPrivateNetworks($blockPrivateNetworks), $this->transfer);
    }

    public function withBlockUnresolvable(bool $blockUnresolvable = true): self
    {
        return new self($this->network->withBlockUnresolvable($blockUnresolvable), $this->transfer);
    }

    public function withMaxResponseBytes(int $maxResponseBytes): self
    {
        return new self($this->network, $this->transfer->withMaxResponseBytes($maxResponseBytes));
    }

    public function withConnectTimeout(float $seconds): self
    {
        return new self($this->network, $this->transfer->withConnectTimeout($seconds));
    }

    public function withTimeoutSeconds(float $seconds): self
    {
        return new self($this->network, $this->transfer->withTimeoutSeconds($seconds));
    }

    public function withAllowUnsafeClient(bool $allowUnsafeClient = true): self
    {
        return new self($this->network, $this->transfer->withAllowUnsafeClient($allowUnsafeClient));
    }
}
