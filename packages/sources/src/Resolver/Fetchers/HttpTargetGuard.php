<?php

declare(strict_types=1);

namespace Alama\Arazzo\Sources\Resolver\Fetchers;

use Alama\Arazzo\Sources\Exceptions\HttpFetchSafetyException;
use Alama\Arazzo\Sources\Exceptions\SourceFetchException;
use Alama\Arazzo\Sources\Policy\FetchPolicy;

/**
 * Validates HTTP(S) source target schemes, host allow/deny lists, IP literals,
 * and resolved DNS/OS-hosts IP addresses against {@see FetchPolicy}.
 *
 * @internal stays out of the advertised contract; not part of the public API surface
 */
final readonly class HttpTargetGuard
{
    public function __construct(
        private SourceHostResolver $hostResolver = new SourceHostResolver(),
    ) {}

    /**
     * Validates a target URL and returns its validated resolved IP list (empty
     * for canonical IP literals or unresolved mock hostnames).
     *
     * @return list<string>
     */
    public function assertTargetAllowed(string $url, FetchPolicy $policy): array
    {
        $scheme = self::extractScheme($url);
        if (($scheme !== 'http' && $scheme !== 'https') || !$policy->allowsScheme($scheme)) {
            throw SourceFetchException::schemeDisallowed($scheme);
        }

        $rawHost = self::extractHost($url);
        $normalized = SourceIpNetworkMatcher::normalizeHost($rawHost);
        $this->assertHostPatternAllowed($url, $rawHost, $normalized, $policy);

        if (SourceIpNetworkMatcher::isIpLiteral($normalized)) {
            $this->assertIpAllowed($url, $rawHost, $normalized, $policy);

            return [];
        }

        $resolvedIps = $this->hostResolver->resolveIps($normalized);
        foreach ($resolvedIps as $ip) {
            $this->assertIpAllowed($url, $rawHost, $ip, $policy);
        }

        return $resolvedIps;
    }

    private function assertHostPatternAllowed(
        string $url,
        string $rawHost,
        string $normalized,
        FetchPolicy $policy,
    ): void {
        if ($normalized === '' || SourceIpNetworkMatcher::isNonCanonicalIpv4($normalized)) {
            throw HttpFetchSafetyException::hostDisallowed($url, $rawHost);
        }

        if ($policy->blockPrivateNetworks && SourceIpNetworkMatcher::isLocalhost($normalized)) {
            throw HttpFetchSafetyException::hostDisallowed($url, $rawHost);
        }

        if (SourceIpNetworkMatcher::matchesAnyPattern($normalized, $policy->deniedHosts)) {
            throw HttpFetchSafetyException::hostDisallowed($url, $rawHost);
        }

        if ($policy->allowedHosts !== [] && !SourceIpNetworkMatcher::matchesAnyPattern($normalized, $policy->allowedHosts)) {
            throw HttpFetchSafetyException::hostDisallowed($url, $rawHost);
        }
    }

    private function assertIpAllowed(string $url, string $host, string $ip, FetchPolicy $policy): void
    {
        $normalized = SourceIpNetworkMatcher::normalizeHost($ip);
        if (!SourceIpNetworkMatcher::isIpLiteral($normalized)) {
            throw HttpFetchSafetyException::resolvedIpDisallowed($url, $host, $ip);
        }

        if (SourceIpNetworkMatcher::matchesAnyPattern($normalized, $policy->deniedHosts)) {
            throw HttpFetchSafetyException::resolvedIpDisallowed($url, $host, $ip);
        }

        if (SourceIpNetworkMatcher::isLinkLocal($normalized)) {
            throw HttpFetchSafetyException::resolvedIpDisallowed($url, $host, $ip);
        }

        if ($policy->blockPrivateNetworks && SourceIpNetworkMatcher::isPrivateNetwork($normalized)) {
            throw HttpFetchSafetyException::resolvedIpDisallowed($url, $host, $ip);
        }
    }

    private static function extractScheme(string $url): string
    {
        $scheme = parse_url(trim($url), PHP_URL_SCHEME);

        return is_string($scheme) ? strtolower($scheme) : '';
    }

    private static function extractHost(string $url): string
    {
        $host = parse_url(trim($url), PHP_URL_HOST);

        return is_string($host) ? $host : '';
    }
}
