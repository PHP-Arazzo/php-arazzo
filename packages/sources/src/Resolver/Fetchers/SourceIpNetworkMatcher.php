<?php

declare(strict_types=1);

namespace Alama\Arazzo\Sources\Resolver\Fetchers;

/**
 * Pure IPv4/IPv6 CIDR and host-pattern matcher for {@see HttpTargetGuard},
 * using only core PHP functions (no optional ext-filter or ext-ctype).
 *
 * @internal stays out of the advertised contract; not part of the public API surface
 */
final readonly class SourceIpNetworkMatcher
{
    /** @var list<string> */
    private const array LINK_LOCAL_CIDRS = [
        '169.254.0.0/16',
        '0.0.0.0/8',
        'fe80::/10',
        '::/128',
    ];

    /** @var list<string> */
    private const array PRIVATE_CIDRS = [
        '127.0.0.0/8',
        '10.0.0.0/8',
        '172.16.0.0/12',
        '192.168.0.0/16',
        '100.64.0.0/10',
        '::1/128',
        'fc00::/7',
    ];

    /** @var list<string> */
    private const array TAIL_IPV4_PREFIXES = [
        "\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\xff\xff", // ::ffff:0:0/96 (IPv4-mapped)
        "\x00\x64\xff\x9b\x00\x00\x00\x00\x00\x00\x00\x00", // 64:ff9b::/96 (NAT64 well-known)
        "\x00\x00\x00\x00\x00\x00\x00\x00\xff\xff\x00\x00", // ::ffff:0:0:0/96 (IPv4-translated)
    ];

    public static function normalizeHost(string $host): string
    {
        $trimmed = rtrim(strtolower(trim($host)), '.');
        if (str_starts_with($trimmed, '[') && str_ends_with($trimmed, ']')) {
            $trimmed = substr($trimmed, 1, -1);
        }

        if (str_contains($trimmed, ':')) {
            $trimmed = explode('%', $trimmed, 2)[0];
        }

        return rtrim($trimmed, '.');
    }

    public static function isIpLiteral(string $host): bool
    {
        $normalized = self::normalizeHost($host);
        $bin = @inet_pton($normalized);
        if (!is_string($bin)) {
            return false;
        }

        return strlen($bin) === 16 || preg_match('/^(?:0|[1-9]\d{0,2})(?:\.(?:0|[1-9]\d{0,2})){3}$/', $normalized) === 1;
    }

    public static function isLocalhost(string $host): bool
    {
        $normalized = self::normalizeHost($host);

        return $normalized === 'localhost' || str_ends_with($normalized, '.localhost');
    }

    public static function isNonCanonicalIpv4(string $host): bool
    {
        $normalized = self::normalizeHost($host);

        return $normalized !== ''
            && !self::isIpLiteral($normalized)
            && preg_match('/^(?:[0-9]+|0x[0-9a-f]+)(?:\.(?:[0-9]+|0x[0-9a-f]+)){0,3}$/', $normalized) === 1;
    }

    public static function isLinkLocal(string $ip): bool
    {
        return self::matchesAnyCidr(self::unwrapMappedIpv4($ip), self::LINK_LOCAL_CIDRS);
    }

    public static function isPrivateNetwork(string $ip): bool
    {
        return self::matchesAnyCidr(self::unwrapMappedIpv4($ip), self::PRIVATE_CIDRS);
    }

    /**
     * @param  list<string>  $patterns
     */
    public static function matchesAnyPattern(string $hostOrIp, array $patterns): bool
    {
        $normalized = self::normalizeHost($hostOrIp);
        $isIp = self::isIpLiteral($normalized);
        $unwrapped = $isIp ? self::unwrapMappedIpv4($normalized) : $normalized;

        foreach ($patterns as $pattern) {
            if (self::matchesSinglePattern($normalized, $unwrapped, $isIp, $pattern)) {
                return true;
            }
        }

        return false;
    }

    private static function matchesSinglePattern(string $normalized, string $unwrapped, bool $isIp, string $pattern): bool
    {
        $clean = self::normalizeHost($pattern);
        if ($clean === '') {
            return false;
        }

        if (str_contains($clean, '/')) {
            return $isIp && self::matchesCidr($unwrapped, $clean);
        }

        if (str_starts_with($clean, '*.')) {
            $suffix = substr($clean, 1);

            return str_ends_with($normalized, $suffix) && strlen($normalized) > strlen($suffix);
        }

        return $normalized === $clean || ($isIp && $unwrapped === self::unwrapMappedIpv4($clean));
    }

    /**
     * @param  list<string>  $cidrs
     */
    private static function matchesAnyCidr(string $ip, array $cidrs): bool
    {
        foreach ($cidrs as $cidr) {
            if (self::matchesCidr($ip, $cidr)) {
                return true;
            }
        }

        return false;
    }

    private static function matchesCidr(string $ip, string $cidr): bool
    {
        $parts = explode('/', $cidr, 2);
        if (count($parts) !== 2 || preg_match('/^\d+$/', $parts[1]) !== 1) {
            return false;
        }

        $ipBin = @inet_pton($ip);
        $netBin = @inet_pton($parts[0]);
        if ($ipBin === false || $netBin === false || strlen($ipBin) !== strlen($netBin)) {
            return false;
        }

        $prefix = (int) $parts[1];
        $maxBits = strlen($ipBin) * 8;
        if ($prefix < 0 || $prefix > $maxBits) {
            return false;
        }

        return self::binaryPrefixMatches($ipBin, $netBin, $prefix);
    }

    private static function binaryPrefixMatches(string $ipBin, string $netBin, int $prefix): bool
    {
        $fullBytes = intdiv($prefix, 8);
        if ($fullBytes > 0 && substr($ipBin, 0, $fullBytes) !== substr($netBin, 0, $fullBytes)) {
            return false;
        }

        $remainingBits = $prefix % 8;
        if ($remainingBits === 0) {
            return true;
        }

        $mask = (0xFF << (8 - $remainingBits)) & 0xFF;

        return (ord($ipBin[$fullBytes]) & $mask) === (ord($netBin[$fullBytes]) & $mask);
    }

    private static function unwrapMappedIpv4(string $ip): string
    {
        $normalized = self::normalizeHost($ip);
        $bin = @inet_pton($normalized);
        if ($bin === false || strlen($bin) !== 16) {
            return $normalized;
        }

        $embedded = self::extractEmbeddedIpv4($bin);
        if ($embedded === null) {
            return $normalized;
        }

        $ipv4 = @inet_ntop($embedded);

        return $ipv4 !== false ? $ipv4 : $normalized;
    }

    private static function extractEmbeddedIpv4(string $bin): ?string
    {
        $prefix12 = substr($bin, 0, 12);
        $tail = substr($bin, 12, 4);

        return match (true) {
            in_array($prefix12, self::TAIL_IPV4_PREFIXES, true),
            substr($bin, 0, 6) === "\x00\x64\xff\x9b\x00\x01" => $tail,
            $prefix12 === "\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00"
                && !in_array($tail, ["\x00\x00\x00\x00", "\x00\x00\x00\x01"], true) => $tail,
            substr($bin, 0, 2) === "\x20\x02" => substr($bin, 2, 4),
            default => null,
        };
    }
}
