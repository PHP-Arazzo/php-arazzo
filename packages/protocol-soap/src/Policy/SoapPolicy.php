<?php

declare(strict_types=1);

namespace Alama\Arazzo\Protocol\Soap\Policy;

/**
 * Immutable outbound SOAP safety policy governing allowed URI schemes,
 * host allow/deny lists, link-local/metadata blocking, private/loopback
 * network blocking, unresolvable hostname rejection, and wire-transfer bounds
 * (response byte cap, connect/total timeouts, unsafe-client opt-in).
 */
final readonly class SoapPolicy
{
    /** @var list<string> */
    public const array DEFAULT_ALLOWED_SCHEMES = SoapNetworkPolicy::DEFAULT_ALLOWED_SCHEMES;

    public const bool DEFAULT_BLOCK_LINK_LOCAL = SoapNetworkPolicy::DEFAULT_BLOCK_LINK_LOCAL;

    public const bool DEFAULT_BLOCK_PRIVATE_NETWORKS = SoapNetworkPolicy::DEFAULT_BLOCK_PRIVATE_NETWORKS;

    public const bool DEFAULT_BLOCK_UNRESOLVABLE = SoapNetworkPolicy::DEFAULT_BLOCK_UNRESOLVABLE;

    public const int DEFAULT_MAX_RESPONSE_BYTES = SoapTransferPolicy::DEFAULT_MAX_RESPONSE_BYTES;

    public const float DEFAULT_CONNECT_TIMEOUT = SoapTransferPolicy::DEFAULT_CONNECT_TIMEOUT;

    public const float DEFAULT_TIMEOUT_SECONDS = SoapTransferPolicy::DEFAULT_TIMEOUT_SECONDS;

    public const bool DEFAULT_ALLOW_UNSAFE_CLIENT = SoapTransferPolicy::DEFAULT_ALLOW_UNSAFE_CLIENT;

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
        public SoapNetworkPolicy $network = new SoapNetworkPolicy(),
        public SoapTransferPolicy $transfer = new SoapTransferPolicy(),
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

    public function withNetwork(SoapNetworkPolicy $network): self
    {
        return new self($network, $this->transfer);
    }

    public function withTransfer(SoapTransferPolicy $transfer): self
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
