<?php

declare(strict_types=1);

namespace Alama\Arazzo\Sources\Resolver\Fetchers;

use Alama\Arazzo\Contracts\Interfaces\SourceFetcherInterface;
use Alama\Arazzo\Sources\Policy\FetchPolicy;
use Alama\Arazzo\Sources\Resolver\SourcesRuntimeConfig;
use GuzzleHttp\Client;
use GuzzleHttp\Psr7\HttpFactory;

/**
 * Factory for standard default fetchers (http, https, file).
 *
 * @internal stays out of the advertised contract; not part of the public API surface
 */
final readonly class DefaultFetchers
{
    public static function httpClient(
        ?float $connectTimeout = null,
        ?float $timeout = null,
    ): Client {
        return new Client([
            'connect_timeout' => $connectTimeout ?? FetchPolicy::DEFAULT_CONNECT_TIMEOUT,
            'timeout' => $timeout ?? FetchPolicy::DEFAULT_TIMEOUT,
            'allow_redirects' => false,
        ]);
    }

    public static function httpFetcher(
        ?FetchPolicy $policy = null,
        ?SourcesRuntimeConfig $runtime = null,
    ): HttpFetcher {
        $policy ??= FetchPolicy::default();
        $runtime ??= new SourcesRuntimeConfig();
        $client = $runtime->httpClient ?? self::httpClient(
            $policy->connectTimeout,
            $policy->timeout,
        );
        $factory = $runtime->requestFactory ?? new HttpFactory();

        return new HttpFetcher($client, $factory, $policy, $runtime->logger, $runtime->tracer);
    }

    /**
     * @return array<string, SourceFetcherInterface>
     */
    public static function make(
        ?FetchPolicy $policy = null,
        ?SourcesRuntimeConfig $runtime = null,
    ): array {
        $httpFetcher = self::httpFetcher($policy, $runtime);

        return [
            'http' => $httpFetcher,
            'https' => $httpFetcher,
            'file' => new LocalFetcher($policy),
        ];
    }
}
