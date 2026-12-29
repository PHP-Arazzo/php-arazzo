<?php

declare(strict_types=1);

namespace Alama\Arazzo\Protocol\Rpc\Execution;

use Alama\Arazzo\Protocol\Rpc\Exceptions\RpcPolicyViolationException;
use Alama\Arazzo\Protocol\Rpc\Policy\RpcOutboundSafetyPolicy;
use Psr\Http\Message\UriInterface;

/**
 * Enforces outbound RPC target scheme, host, IP literal, and DNS/OS-resolved IP
 * SSRF safety checks against {@see RpcOutboundSafetyPolicy}.
 *
 * @internal stays out of the advertised contract; not part of the public API surface
 */
final readonly class RpcOutboundSafetyGuard
{
    public function __construct(
        private RpcOutboundSafetyPolicy $policy = new RpcOutboundSafetyPolicy(),
        private RpcHostResolver $hostResolver = new RpcHostResolver(),
    ) {}

    public function policy(): RpcOutboundSafetyPolicy
    {
        return $this->policy;
    }

    public function withPolicy(RpcOutboundSafetyPolicy $policy): self
    {
        return new self($policy, $this->hostResolver);
    }

    /**
     * Validates scheme, host, and resolved IP addresses against {@see RpcOutboundSafetyPolicy}.
     *
     * @return list<string> Validated resolved IPs for hostname targets, or empty list for IP literals
     */
    public function assertTargetAllowed(UriInterface $uri): array
    {
        $url = (string) $uri;
        [$scheme, $host] = self::resolveAuthority($uri, $url);

        if (!$this->policy->allowsScheme($scheme)) {
            throw RpcPolicyViolationException::schemeRefused($url, $scheme);
        }

        if (!$this->policy->allowsHost($host)) {
            throw RpcPolicyViolationException::deniedHost($url, $host, 'host is not permitted');
        }

        if (RpcIpNetworkMatcher::isIpLiteral($host)) {
            return [];
        }

        return $this->assertResolvedIps($url, $host);
    }

    /**
     * @return list<string>
     */
    private function assertResolvedIps(string $url, string $host): array
    {
        $resolvedIps = $this->hostResolver->resolveIps($host);

        if ($resolvedIps === [] && $this->policy->blockUnresolvable) {
            throw RpcPolicyViolationException::unresolvableHost($host);
        }

        foreach ($resolvedIps as $resolvedIp) {
            if (!$this->policy->allowsIp($resolvedIp)) {
                throw RpcPolicyViolationException::deniedHost($url, $host, "resolved IP '{$resolvedIp}' is blocked");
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
