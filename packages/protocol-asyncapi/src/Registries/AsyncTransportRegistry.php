<?php

declare(strict_types=1);

namespace Alama\Arazzo\Protocol\AsyncApi\Registries;

use Alama\Arazzo\Contracts\Attributes\AsAsyncTransportPlugin;
use Alama\Arazzo\Contracts\Discovery\PluginDiscovery;
use Alama\Arazzo\Contracts\Interfaces\AsyncTransportPluginInterface;

/**
 * Immutable registry of AsyncAPI wire-transport plugins resolved by protocol scheme.
 */
final readonly class AsyncTransportRegistry
{
    /**
     * @param  list<AsyncTransportPluginInterface>  $transports
     */
    private function __construct(
        private array $transports = [],
    ) {}

    /**
     * @param  list<object>  $services
     */
    public static function make(array $services = []): self
    {
        $discovered = [];
        foreach (PluginDiscovery::instantiate(AsAsyncTransportPlugin::class, $services) as $plugin) {
            if ($plugin instanceof AsyncTransportPluginInterface) {
                $discovered[] = $plugin;
            }
        }

        return new self($discovered);
    }

    public static function empty(): self
    {
        return new self();
    }

    public function withTransport(AsyncTransportPluginInterface $transport): self
    {
        return new self([...$this->transports, $transport]);
    }

    public function has(string $protocol): bool
    {
        return $this->resolve($protocol) !== null;
    }

    public function resolve(string $protocol): ?AsyncTransportPluginInterface
    {
        $normalized = strtolower(trim($protocol));
        if ($normalized === '') {
            return null;
        }

        $best = null;
        $bestPriority = PHP_INT_MIN;

        foreach ($this->transports as $transport) {
            if (!$this->matchesProtocol($transport, $normalized)) {
                continue;
            }

            $priority = $transport->priority();
            if ($best === null || $priority >= $bestPriority) {
                $best = $transport;
                $bestPriority = $priority;
            }
        }

        return $best;
    }

    /**
     * @return list<AsyncTransportPluginInterface>
     */
    public function all(): array
    {
        return $this->transports;
    }

    private function matchesProtocol(AsyncTransportPluginInterface $transport, string $protocol): bool
    {
        if ($transport->supportsProtocol($protocol)) {
            return true;
        }

        foreach ($transport->protocols() as $supported) {
            if (strtolower(trim($supported)) === $protocol) {
                return true;
            }
        }

        return false;
    }
}
