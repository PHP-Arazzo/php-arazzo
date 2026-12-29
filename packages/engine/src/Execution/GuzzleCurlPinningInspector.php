<?php

declare(strict_types=1);

namespace Alama\Arazzo\Engine\Execution;

use Closure;
use ReflectionFunction;
use ReflectionProperty;

/**
 * Vendor-free runtime inspector determining whether an outbound HTTP client is
 * a Guzzle client backed by a cURL handler capable of enforcing
 * `CURLOPT_RESOLVE` IP pinning.
 *
 * Uses string class checks instead of direct Guzzle imports so protocol
 * packages remain decoupled from `guzzlehttp/guzzle` and `ext-curl`.
 *
 * @internal stays out of the advertised contract; not part of the public API surface
 */
final readonly class GuzzleCurlPinningInspector
{
    private const string GUZZLE_CLIENT = 'GuzzleHttp\\Client';

    private const string GUZZLE_CLIENT_INTERFACE = 'GuzzleHttp\\ClientInterface';

    private const string CURL_HANDLER = 'GuzzleHttp\\Handler\\CurlHandler';

    private const string CURL_MULTI_HANDLER = 'GuzzleHttp\\Handler\\CurlMultiHandler';

    private const string HANDLER_PROXY = 'GuzzleHttp\\Handler\\Proxy';

    private const string HANDLER_STACK = 'GuzzleHttp\\HandlerStack';

    public static function isGuzzleClient(object $client): bool
    {
        return is_a($client, self::GUZZLE_CLIENT_INTERFACE);
    }

    /**
     * Returns true when `CURLOPT_RESOLVE` is available and the Guzzle client's
     * configured handler can enforce IP pinning (directly or by routing a
     * streaming proxy through its cURL default branch).
     */
    public static function canEnforceCurlResolve(object $client): bool
    {
        if (!defined('CURLOPT_RESOLVE')) {
            return false;
        }

        $handler = self::extractHandler($client);
        if ($handler === false) {
            return false;
        }

        if ($handler === null) {
            return true;
        }

        return self::isCurlCapable($handler, allowDefaultBranch: true);
    }

    /**
     * Returns true when the Guzzle client uses `Proxy::wrapStreaming()` with a
     * non-cURL streaming branch and a cURL default branch, requiring
     * `'stream' => false` on pinned hops so `CURLOPT_RESOLVE` is executed by
     * cURL rather than ignored by PHP streams.
     */
    public static function needsBufferedPinning(object $client): bool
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

    private static function extractHandler(object $client): mixed
    {
        if (!class_exists(self::GUZZLE_CLIENT) || !is_a($client, self::GUZZLE_CLIENT)) {
            return false;
        }

        $config = (new ReflectionProperty(self::GUZZLE_CLIENT, 'config'))->getValue($client);
        if ($config === null) {
            return null;
        }

        if (!is_array($config) || !array_key_exists('handler', $config)) {
            return false;
        }

        $handler = $config['handler'];
        if (is_object($handler) && class_exists(self::HANDLER_STACK) && is_a($handler, self::HANDLER_STACK)) {
            return (new ReflectionProperty(self::HANDLER_STACK, 'handler'))->getValue($handler);
        }

        return $handler;
    }

    private static function isCurlCapable(mixed $handler, bool $allowDefaultBranch): bool
    {
        if (is_object($handler) && (is_a($handler, self::CURL_HANDLER) || is_a($handler, self::CURL_MULTI_HANDLER))) {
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
        if ($reflection->getClosureScopeClass()?->getName() !== self::HANDLER_PROXY) {
            return null;
        }

        return $reflection->getStaticVariables();
    }
}
