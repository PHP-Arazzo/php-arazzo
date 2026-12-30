<?php

declare(strict_types=1);

namespace Alama\Arazzo\Sources\Resolver\Fetchers;

use Closure;
use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface as GuzzleClientInterface;
use GuzzleHttp\Handler\CurlHandler;
use GuzzleHttp\Handler\CurlMultiHandler;
use GuzzleHttp\Handler\Proxy;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Uri;
use ReflectionFunction;
use ReflectionProperty;

/**
 * Inspects a {@see GuzzleClientInterface} to determine whether its underlying
 * transfer handler can enforce `CURLOPT_RESOLVE` IP pinning.
 *
 * @internal stays out of the advertised contract; not part of the public API surface
 */
final readonly class SourceGuzzleHandlerInspector
{
    public static function canEnforceCurlResolve(GuzzleClientInterface $client): bool
    {
        $handler = self::extractHandler($client);
        if ($handler === false) {
            return false;
        }

        if ($handler === null) {
            return true;
        }

        return self::isCurlCapable($handler, allowDefaultBranch: true);
    }

    public static function needsBufferedPinning(GuzzleClientInterface $client): bool
    {
        $handler = self::extractHandler($client);
        if (!$handler instanceof Closure) {
            return false;
        }

        $proxyVars = self::proxyStaticVariables($handler);
        if ($proxyVars === null || !array_key_exists('streaming', $proxyVars)) {
            return false;
        }

        return !self::isCurlCapable($proxyVars['streaming'], allowDefaultBranch: false)
            && array_key_exists('default', $proxyVars)
            && self::isCurlCapable($proxyVars['default'], allowDefaultBranch: true);
    }

    /**
     * @param  list<string>  $resolvedIps
     */
    public static function buildCurlResolve(string $url, array $resolvedIps): ?string
    {
        if ($resolvedIps === []) {
            return null;
        }

        $uri = new Uri($url);
        $host = strtolower(trim($uri->getHost()));
        if ($host === '') {
            return null;
        }

        $scheme = strtolower($uri->getScheme());
        $port = $uri->getPort() ?? ($scheme === 'https' ? 443 : 80);
        $formatted = array_map(
            static fn (string $ip): string => str_contains($ip, ':') && !str_starts_with($ip, '[') ? "[{$ip}]" : $ip,
            $resolvedIps,
        );

        return "{$host}:{$port}:".implode(',', $formatted);
    }

    public static function curlResolveOption(): ?int
    {
        return defined('CURLOPT_RESOLVE') ? constant('CURLOPT_RESOLVE') : null;
    }

    private static function extractHandler(GuzzleClientInterface $client): mixed
    {
        if (!$client instanceof Client) {
            return false;
        }

        $config = (new ReflectionProperty(Client::class, 'config'))->getValue($client);
        if ($config === null) {
            return null;
        }

        if (!is_array($config) || !array_key_exists('handler', $config)) {
            return false;
        }

        $handler = $config['handler'];
        if ($handler instanceof HandlerStack) {
            return (new ReflectionProperty(HandlerStack::class, 'handler'))->getValue($handler);
        }

        return $handler;
    }

    private static function isCurlCapable(mixed $handler, bool $allowDefaultBranch): bool
    {
        if ($handler instanceof CurlHandler || $handler instanceof CurlMultiHandler) {
            return true;
        }

        if (!$handler instanceof Closure) {
            return false;
        }

        $proxyVars = self::proxyStaticVariables($handler);
        if ($proxyVars === null) {
            return false;
        }

        return self::isCurlProxy($proxyVars, $allowDefaultBranch);
    }

    /**
     * @param  array<int|string, mixed>  $proxyVars
     */
    private static function isCurlProxy(array $proxyVars, bool $allowDefaultBranch): bool
    {
        if (array_key_exists('sync', $proxyVars)) {
            return self::isCurlCapable($proxyVars['sync'], $allowDefaultBranch);
        }

        if (array_key_exists('streaming', $proxyVars)) {
            if (self::isCurlCapable($proxyVars['streaming'], false)) {
                return true;
            }

            return $allowDefaultBranch
                && array_key_exists('default', $proxyVars)
                && self::isCurlCapable($proxyVars['default'], true);
        }

        if (array_key_exists('fallback', $proxyVars) && array_key_exists('default', $proxyVars)) {
            return self::isCurlCapable($proxyVars['default'], $allowDefaultBranch);
        }

        return false;
    }

    /**
     * @return array<int|string, mixed>|null
     */
    private static function proxyStaticVariables(Closure $closure): ?array
    {
        $reflection = new ReflectionFunction($closure);
        if ($reflection->getClosureScopeClass()?->getName() !== Proxy::class) {
            return null;
        }

        return $reflection->getStaticVariables();
    }
}
