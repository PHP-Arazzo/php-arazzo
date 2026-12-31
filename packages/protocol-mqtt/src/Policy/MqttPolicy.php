<?php

declare(strict_types=1);

namespace Alama\Arazzo\Protocol\Mqtt\Policy;

/**
 * Immutable outbound MQTT safety policy governing allowed URI schemes, host
 * allow/deny lists, link-local/private network blocking, unresolvable hostname
 * rejection, and wire-transfer bounds (packet byte cap, connect timeout, QoS,
 * keep-alive, and TLS peer verification).
 */
final readonly class MqttPolicy
{
    /** @var list<string> */
    public const array DEFAULT_ALLOWED_SCHEMES = MqttNetworkPolicy::DEFAULT_ALLOWED_SCHEMES;

    public const bool DEFAULT_BLOCK_LINK_LOCAL = MqttNetworkPolicy::DEFAULT_BLOCK_LINK_LOCAL;

    public const bool DEFAULT_BLOCK_PRIVATE_NETWORKS = MqttNetworkPolicy::DEFAULT_BLOCK_PRIVATE_NETWORKS;

    public const bool DEFAULT_BLOCK_UNRESOLVABLE = MqttNetworkPolicy::DEFAULT_BLOCK_UNRESOLVABLE;

    public const int DEFAULT_MAX_BYTES = MqttTransferPolicy::DEFAULT_MAX_BYTES;

    public const float DEFAULT_CONNECT_TIMEOUT = MqttTransferPolicy::DEFAULT_CONNECT_TIMEOUT;

    public const int DEFAULT_QOS = MqttTransferPolicy::DEFAULT_QOS;

    public const int DEFAULT_KEEP_ALIVE_SECONDS = MqttTransferPolicy::DEFAULT_KEEP_ALIVE_SECONDS;

    public const bool DEFAULT_VERIFY_PEER = MqttTransferPolicy::DEFAULT_VERIFY_PEER;

    /** @var list<string> */
    public array $allowedSchemes;

    /** @var list<string> */
    public array $allowedHosts;

    /** @var list<string> */
    public array $deniedHosts;

    public bool $blockLinkLocal;

    public bool $blockPrivateNetworks;

    public bool $blockUnresolvable;

    public int $maxBytes;

    public float $connectTimeout;

    public int $defaultQos;

    public int $keepAliveSeconds;

    public bool $verifyPeer;

    public function __construct(
        public MqttNetworkPolicy $network = new MqttNetworkPolicy(),
        public MqttTransferPolicy $transfer = new MqttTransferPolicy(),
    ) {
        $this->allowedSchemes = $network->allowedSchemes;
        $this->allowedHosts = $network->allowedHosts;
        $this->deniedHosts = $network->deniedHosts;
        $this->blockLinkLocal = $network->blockLinkLocal;
        $this->blockPrivateNetworks = $network->blockPrivateNetworks;
        $this->blockUnresolvable = $network->blockUnresolvable;
        $this->maxBytes = $transfer->maxBytes;
        $this->connectTimeout = $transfer->connectTimeout;
        $this->defaultQos = $transfer->defaultQos;
        $this->keepAliveSeconds = $transfer->keepAliveSeconds;
        $this->verifyPeer = $transfer->verifyPeer;
    }

    public static function default(): self
    {
        return new self();
    }

    public static function strict(): self
    {
        return new self(MqttNetworkPolicy::strict(), MqttTransferPolicy::default());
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

    public function withNetwork(MqttNetworkPolicy $network): self
    {
        return $this->with(network: $network);
    }

    public function withTransfer(MqttTransferPolicy $transfer): self
    {
        return $this->with(transfer: $transfer);
    }

    /**
     * @param  list<string>  $allowedSchemes
     */
    public function withAllowedSchemes(array $allowedSchemes): self
    {
        return $this->with(network: $this->network->withAllowedSchemes($allowedSchemes));
    }

    /**
     * @param  list<string>  $allowedHosts
     */
    public function withAllowedHosts(array $allowedHosts): self
    {
        return $this->with(network: $this->network->withAllowedHosts($allowedHosts));
    }

    /**
     * @param  list<string>  $deniedHosts
     */
    public function withDeniedHosts(array $deniedHosts): self
    {
        return $this->with(network: $this->network->withDeniedHosts($deniedHosts));
    }

    public function withBlockLinkLocal(bool $blockLinkLocal = true): self
    {
        return $this->with(network: $this->network->withBlockLinkLocal($blockLinkLocal));
    }

    public function withBlockPrivateNetworks(bool $block = true): self
    {
        return $this->with(network: $this->network->withBlockPrivateNetworks($block));
    }

    public function withBlockUnresolvable(bool $block = true): self
    {
        return $this->with(network: $this->network->withBlockUnresolvable($block));
    }

    public function withMaxBytes(int $maxBytes): self
    {
        return $this->with(transfer: $this->transfer->withMaxBytes($maxBytes));
    }

    public function withConnectTimeoutSeconds(float $seconds): self
    {
        return $this->with(transfer: $this->transfer->withConnectTimeout($seconds));
    }

    public function withDefaultQos(int $qos): self
    {
        return $this->with(transfer: $this->transfer->withDefaultQos($qos));
    }

    public function withKeepAliveSeconds(int $seconds): self
    {
        return $this->with(transfer: $this->transfer->withKeepAliveSeconds($seconds));
    }

    public function withVerifyPeer(bool $verifyPeer = true): self
    {
        return $this->with(transfer: $this->transfer->withVerifyPeer($verifyPeer));
    }

    private function with(
        ?MqttNetworkPolicy $network = null,
        ?MqttTransferPolicy $transfer = null,
    ): self {
        return new self(
            network: $network ?? $this->network,
            transfer: $transfer ?? $this->transfer,
        );
    }
}
