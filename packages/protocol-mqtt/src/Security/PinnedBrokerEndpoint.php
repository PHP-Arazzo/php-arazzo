<?php

declare(strict_types=1);

namespace Alama\Arazzo\Protocol\Mqtt\Security;

/**
 * Validated, pre-connect IP-pinned MQTT broker endpoint ready for socket connection.
 *
 * @internal stays out of the advertised contract; not part of the public API surface
 */
final readonly class PinnedBrokerEndpoint
{
    public function __construct(
        public bool $tls,
        public string $pinnedIp,
        public string $originalHost,
        public int $port,
        public bool $verifyPeer = true,
    ) {}

    public function socketUri(): string
    {
        $scheme = $this->tls ? 'tls' : 'tcp';
        $host = str_contains($this->pinnedIp, ':') ? '['.$this->pinnedIp.']' : $this->pinnedIp;

        return "{$scheme}://{$host}:{$this->port}";
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public function streamContextOptions(): array
    {
        if (!$this->tls) {
            return [];
        }

        return [
            'ssl' => [
                'peer_name' => $this->originalHost,
                'verify_peer' => $this->verifyPeer,
                'verify_peer_name' => $this->verifyPeer,
            ],
        ];
    }
}
