<?php

declare(strict_types=1);

namespace Alama\Arazzo;

use Alama\Arazzo\Contracts\Attributes\AsProtocolPlugin;
use Alama\Arazzo\Contracts\Composition\ObservabilityContext;
use Alama\Arazzo\Contracts\Composition\ProtocolExtensionInterface;
use Alama\Arazzo\Contracts\Composition\TransportContext;
use Alama\Arazzo\Contracts\Discovery\PluginDiscovery;
use Alama\Arazzo\Contracts\Interfaces\DocumentInterface;
use Alama\Arazzo\Contracts\Interfaces\ExpressionInterface;
use Alama\Arazzo\Runner\AsyncRunnerInterface;
use Alama\Arazzo\Runner\RunnerInterface;
use Alama\Arazzo\Sources\SourcesInterface;
use BadMethodCallException;
use GuzzleHttp\Client;
use GuzzleHttp\Psr7\HttpFactory;

/**
 * Laravel-style static facade proxying to an underlying {@see ArazzoFactory}
 * composition root without any DI container dependency.
 *
 * @method static ArazzoFactory withExtension(ProtocolExtensionInterface $extension)
 * @method static ArazzoFactory withTransport(TransportContext $transport)
 * @method static ArazzoFactory withObservability(ObservabilityContext $observability)
 * @method static ArazzoFactory withProtocolPolicy(object $policy)
 * @method static ArazzoFactory withSources(SourcesInterface $sources)
 * @method static DocumentInterface document()
 * @method static ExpressionInterface expression()
 * @method static SourcesInterface sources()
 * @method static RunnerInterface runner()
 * @method static AsyncRunnerInterface asyncRunner()
 */
final class Arazzo
{
    private static ?ArazzoFactory $instance = null;

    public static function make(): ArazzoFactory
    {
        return new ArazzoFactory(
            transport: TransportContext::fromPsrClient(new Client(), new HttpFactory()),
            observability: ObservabilityContext::make(),
            customSources: null,
            extensions: array_values(array_filter(
                PluginDiscovery::instantiate(AsProtocolPlugin::class),
                static fn (object $plugin): bool => $plugin instanceof ProtocolExtensionInterface,
            )),
            policies: [],
        );
    }

    public static function getFacadeRoot(): ArazzoFactory
    {
        return self::$instance ??= self::make();
    }

    public static function swap(ArazzoFactory $factory): void
    {
        self::$instance = $factory;
    }

    public static function reset(): void
    {
        self::$instance = null;
    }

    /**
     * @param  list<mixed>  $arguments
     */
    public static function __callStatic(string $method, array $arguments): mixed
    {
        $callable = [self::getFacadeRoot(), $method];
        if (!is_callable($callable)) {
            throw new BadMethodCallException(sprintf('Method %s::%s() does not exist.', ArazzoFactory::class, $method));
        }

        return $callable(...$arguments);
    }
}
