<?php

declare(strict_types=1);

namespace Alama\Arazzo;

use Alama\Arazzo\Contracts\Attributes\AsProtocolPlugin;
use Alama\Arazzo\Contracts\Composition\ProtocolExtensionInterface;
use Alama\Arazzo\Contracts\Discovery\PluginDiscovery;

/**
 * Discovers installed {@see ProtocolExtensionInterface} implementations
 * annotated with {@see AsProtocolPlugin}.
 *
 * @internal stays out of the advertised contract; not part of the public API surface
 */
final readonly class ProtocolExtensionDiscovery
{
    /**
     * @return list<ProtocolExtensionInterface>
     */
    public static function discover(): array
    {
        $extensions = [];

        foreach (PluginDiscovery::instantiate(AsProtocolPlugin::class) as $instance) {
            if ($instance instanceof ProtocolExtensionInterface) {
                $extensions[] = $instance;
            }
        }

        return $extensions;
    }
}
