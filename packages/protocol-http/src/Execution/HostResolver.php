<?php

declare(strict_types=1);

namespace Alama\Arazzo\Protocol\Http\Execution;

use Alama\Arazzo\Contracts\Security\IpNetworkMatcher;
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
     * Resolves A/AAAA DNS records and IPv4/IPv6 OS hosts entries for a hostname.
     * Returns an empty list on lookup miss or for IP literals (fail-open by
     * default; enable {@see NetworkPolicy::$blockUnresolvable} for strict
     * fail-closed enforcement in production).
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
     * Resolves OS host mappings across both IPv4 (`gethostbynamel`) and
     * IPv4/IPv6 entries in the local OS hosts file (`/etc/hosts` or Windows
     * `drivers\etc\hosts`).
     *
     * @return list<string>|false
     */
    protected function queryOsHosts(string $host): array|false
    {
        $ips = [];
        $ipv4 = $this->queryIpv4OsHosts($host);

        if (is_array($ipv4)) {
            $ips = self::mergeUniqueIps($ips, $ipv4);
        }

        $hostsFileIps = self::extractHostsFileIps($this->readHostsFile(), $host);

        return self::mergeUniqueIps($ips, $hostsFileIps);
    }

    /**
     * @return list<string>|false
     */
    protected function queryIpv4OsHosts(string $host): array|false
    {
        return @gethostbynamel($host);
    }

    protected function hostsFilePath(): string
    {
        if (PHP_OS_FAMILY === 'Windows') {
            $systemRoot = getenv('SystemRoot');
            $base = is_string($systemRoot) && $systemRoot !== '' ? $systemRoot : 'C:\\Windows';

            return $base.'\\System32\\drivers\\etc\\hosts';
        }

        return '/etc/hosts';
    }

    protected function readHostsFile(): ?string
    {
        $path = $this->hostsFilePath();
        if (!is_readable($path)) {
            return null;
        }

        $contents = @file_get_contents($path);

        return is_string($contents) ? $contents : null;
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
     * @return list<string>
     */
    private static function extractHostsFileIps(?string $contents, string $host): array
    {
        if ($contents === null || $contents === '') {
            return [];
        }

        $target = IpNetworkMatcher::normalizeHost($host);
        if ($target === '') {
            return [];
        }

        $lines = preg_split('/\r\n|\r|\n/', $contents);
        if (!is_array($lines)) {
            return [];
        }

        $ips = [];
        foreach ($lines as $line) {
            $ip = self::extractHostsLineIp($line, $target);
            if ($ip !== null && !in_array($ip, $ips, true)) {
                $ips[] = $ip;
            }
        }

        return $ips;
    }

    private static function extractHostsLineIp(string $line, string $target): ?string
    {
        $commentPos = strpos($line, '#');
        if ($commentPos !== false) {
            $line = substr($line, 0, $commentPos);
        }

        $trimmed = trim($line);
        if ($trimmed === '') {
            return null;
        }

        $tokens = preg_split('/\s+/', $trimmed);
        if (!is_array($tokens) || count($tokens) < 2) {
            return null;
        }

        $ip = self::normalizeHostsIp(array_shift($tokens));
        if ($ip === null) {
            return null;
        }

        foreach ($tokens as $alias) {
            if (IpNetworkMatcher::normalizeHost($alias) === $target) {
                return $ip;
            }
        }

        return null;
    }

    private static function normalizeHostsIp(string $rawIp): ?string
    {
        $withoutZone = explode('%', $rawIp, 2)[0];
        $normalized = IpNetworkMatcher::normalizeHost($withoutZone);

        return filter_var($normalized, FILTER_VALIDATE_IP) !== false ? $normalized : null;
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
