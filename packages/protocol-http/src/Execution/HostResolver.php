<?php

declare(strict_types=1);

namespace Alama\Arazzo\Protocol\Http\Execution;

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
     * Returns an empty list on lookup miss or for IP literals (fail-open
     * contract: an unresolvable host is not an SSRF vector, so it must not
     * fail-closed and block legitimate local/test usage).
     *
     * @return list<string>
     */
    public function resolveIps(string $host): array
    {
        $normalized = IpNetworkMatcher::normalizeHost($host);
        if ($normalized === '' || IpNetworkMatcher::isIpLiteral($normalized)) {
            return [];
        }

        $ips = self::extractRecordIps($this->queryDnsRecords($normalized));
        $osHosts = $this->queryOsHosts($normalized);

        if (is_array($osHosts)) {
            $ips = self::mergeUniqueIps($ips, $osHosts);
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
