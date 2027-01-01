<?php

declare(strict_types=1);

namespace Alama\Arazzo\Protocol\Soap\Execution;

use Alama\Arazzo\Contracts\Security\IpNetworkMatcher;
use Alama\Arazzo\Protocol\Soap\Exceptions\SoapPolicyViolationException;
use Alama\Arazzo\Protocol\Soap\Policy\SoapPolicy;
use Psr\Http\Message\UriInterface;

/**
 * Enforces outbound SOAP target scheme, host, literal IP, and DNS/OS-resolved
 * IP SSRF checks against {@see SoapPolicy}.
 *
 * @internal stays out of the advertised contract; not part of the public API surface
 */
final readonly class SoapOutboundSafetyGuard
{
    public function __construct(
        private SoapHostResolver $hostResolver = new SoapHostResolver(),
    ) {}

    /**
     * Validates scheme, host, and resolved IP addresses against {@see SoapPolicy}.
     *
     * @return list<string> Validated resolved IPs for hostname targets, or empty list for IP literals
     */
    public function assertTargetAllowed(UriInterface $uri, SoapPolicy $policy): array
    {
        $url = (string) $uri;
        [$scheme, $host] = self::resolveAuthority($uri, $url);

        if (!$policy->allowsScheme($scheme)) {
            throw SoapPolicyViolationException::schemeRefused($url, $scheme);
        }

        if (!$policy->allowsHost($host)) {
            throw SoapPolicyViolationException::deniedHost($url, $host, 'host is not permitted');
        }

        if (IpNetworkMatcher::isIpLiteral($host)) {
            return [];
        }

        return $this->assertResolvedIps($url, $host, $policy);
    }

    /**
     * @return list<string>
     */
    private function assertResolvedIps(string $url, string $host, SoapPolicy $policy): array
    {
        $resolvedIps = $this->hostResolver->resolveIps($host);

        if ($resolvedIps === [] && $policy->blockUnresolvable) {
            throw SoapPolicyViolationException::unresolvableHost($host);
        }

        foreach ($resolvedIps as $resolvedIp) {
            if (!$policy->allowsIp($resolvedIp)) {
                throw SoapPolicyViolationException::deniedHost($url, $host, "resolved IP '{$resolvedIp}' is blocked");
            }
        }

        return $resolvedIps;
    }

    /**
     * @return array{0: string, 1: string}
     */
    private static function resolveAuthority(UriInterface $uri, string $url): array
    {
        $scheme = strtolower($uri->getScheme());
        $host = $uri->getHost();

        if ($scheme !== '' || $host !== '' || $url === '') {
            return [$scheme, $host];
        }

        $parsedScheme = parse_url($url, PHP_URL_SCHEME);
        $parsedHost = parse_url($url, PHP_URL_HOST);

        return [
            is_string($parsedScheme) ? strtolower($parsedScheme) : '',
            is_string($parsedHost) ? $parsedHost : '',
        ];
    }
}
