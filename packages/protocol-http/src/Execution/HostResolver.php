<?php

declare(strict_types=1);

namespace Alama\Arazzo\Protocol\Http\Execution;

use Alama\Arazzo\Protocol\Http\Exceptions\HttpPolicyViolationException;
use Alama\Arazzo\Protocol\Http\Policy\NetworkPolicy;

/**
 * Concrete DNS and OS host resolver used by {@see OutboundSafetyGuard} to verify
 * resolved IP addresses against {@see NetworkPolicy}.
 *
 * Intentionally non-final so test suites can substitute deterministic resolvers
 * without introducing a speculative single-implementation interface.
 *
 * @internal stays out of the advertised contract; not part of the public API surface
 */
class HostResolver
{
    /**
     * Resolves A/AAAA DNS records and OS hosts entries for a hostname.
     * Returns an empty list only for canonical IP literals; throws fail-closed
     * when a hostname cannot be resolved to any IP address.
     *
     * @return list<string>
     *
     * @throws HttpPolicyViolationException
     */
    public function resolveIps(string $host): array
    {
        $normalized = IpNetworkMatcher::normalizeHost($host);
        if ($normalized === '') {
            throw HttpPolicyViolationException::unresolvableHost($host);
        }

        if (IpNetworkMatcher::isIpLiteral($normalized)) {
            return [];
        }

        $ips = self::extractRecordIps($this->queryDnsRecords($normalized));
        $osHosts = $this->queryOsHosts($normalized);

        if (is_array($osHosts)) {
            $ips = self::mergeUniqueIps($ips, $osHosts);
        }

        if ($ips === []) {
            throw HttpPolicyViolationException::unresolvableHost($normalized);
        }

        return $ips;
    }

    /**
     * @return list<array<mixed>>|false
     */
    protected function queryDnsRecords(string $host): array|false
    {
        return @dns_get_record($host, DNS_A | DNS_AAAA);
    }

    /**
     * @return list<string>|false
     */
    protected function queryOsHosts(string $host): array|false
    {
        return @gethostbynamel($host);
    }

    /**
     * @param  list<array<mixed>>|false  $records
     * @return list<string>
     */
    private static function extractRecordIps(array|false $records): array
    {
        if (!is_array($records)) {
            return [];
        }

        $ips = [];
        foreach ($records as $record) {
            $ip = $record['ip'] ?? $record['ipv6'] ?? null;
            if (is_string($ip) && $ip !== '' && !in_array($ip, $ips, true)) {
                $ips[] = $ip;
            }
        }

        return $ips;
    }

    /**
     * @param  list<string>  $existing
     * @param  list<string>  $candidates
     * @return list<string>
     */
    private static function mergeUniqueIps(array $existing, array $candidates): array
    {
        foreach ($candidates as $ip) {
            if ($ip !== '' && !in_array($ip, $existing, true)) {
                $existing[] = $ip;
            }
        }

        return $existing;
    }
}
