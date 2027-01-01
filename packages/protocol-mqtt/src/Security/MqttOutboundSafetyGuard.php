<?php

declare(strict_types=1);

namespace Alama\Arazzo\Protocol\Mqtt\Security;

use Alama\Arazzo\Contracts\Security\IpNetworkMatcher;
use Alama\Arazzo\Protocol\Mqtt\Exceptions\MqttPolicyViolationException;
use Alama\Arazzo\Protocol\Mqtt\Policy\MqttPolicy;

/**
 * Enforces outbound MQTT broker scheme, host, literal IP, DNS/OS-resolved IP
 * SSRF checks, and pre-connect IP pinning against {@see MqttPolicy}.
 *
 * @internal stays out of the advertised contract; not part of the public API surface
 */
final readonly class MqttOutboundSafetyGuard
{
    public function __construct(
        private MqttHostResolver $hostResolver = new MqttHostResolver(),
    ) {}

    public function assertTargetAllowed(string $targetUrl, MqttPolicy $policy): PinnedBrokerEndpoint
    {
        [$scheme, $rawHost, $port] = self::parseAndValidateTarget($targetUrl, $policy);
        $normalizedHost = IpNetworkMatcher::normalizeHost($rawHost);
        $isTls = $scheme === 'mqtts';

        if (IpNetworkMatcher::isIpLiteral($rawHost)) {
            return new PinnedBrokerEndpoint($isTls, $normalizedHost, $normalizedHost, $port, $policy->verifyPeer);
        }

        $resolvedIps = $this->assertResolvedIps($targetUrl, $rawHost, $policy);
        $pinnedIp = $resolvedIps[0] ?? $normalizedHost;

        return new PinnedBrokerEndpoint($isTls, $pinnedIp, $normalizedHost, $port, $policy->verifyPeer);
    }

    /**
     * @return array{0: string, 1: string, 2: int}
     */
    private static function parseAndValidateTarget(string $targetUrl, MqttPolicy $policy): array
    {
        if (trim($targetUrl) === '' || preg_match('/[\x00-\x1F\x7F]/', $targetUrl) === 1) {
            throw MqttPolicyViolationException::invalidTarget($targetUrl, 'URI is empty or contains control characters');
        }

        $parts = @parse_url($targetUrl);
        if (!is_array($parts)) {
            throw MqttPolicyViolationException::invalidTarget($targetUrl, 'URI could not be parsed');
        }

        $scheme = isset($parts['scheme']) ? strtolower((string) $parts['scheme']) : '';
        if (!$policy->allowsScheme($scheme)) {
            throw MqttPolicyViolationException::schemeRefused($targetUrl, $scheme);
        }

        $rawHost = isset($parts['host']) ? (string) $parts['host'] : '';
        if ($rawHost === '') {
            throw MqttPolicyViolationException::invalidTarget($targetUrl, 'missing broker host');
        }

        if (!$policy->allowsHost($rawHost)) {
            throw MqttPolicyViolationException::deniedHost($targetUrl, $rawHost, 'host is not permitted');
        }

        return [$scheme, $rawHost, self::resolvePort($parts['port'] ?? null, $scheme, $targetUrl)];
    }

    /**
     * @return list<string>
     */
    private function assertResolvedIps(string $url, string $host, MqttPolicy $policy): array
    {
        $resolvedIps = $this->hostResolver->resolveIps($host);

        if ($resolvedIps === [] && $policy->blockUnresolvable) {
            throw MqttPolicyViolationException::unresolvableHost($host);
        }

        foreach ($resolvedIps as $resolvedIp) {
            if (!$policy->allowsIp($resolvedIp)) {
                throw MqttPolicyViolationException::deniedHost($url, $host, "resolved IP '{$resolvedIp}' is blocked");
            }
        }

        return $resolvedIps;
    }

    private static function resolvePort(mixed $port, string $scheme, string $targetUrl): int
    {
        if ($port === null) {
            return $scheme === 'mqtts' ? 8883 : 1883;
        }

        if (!is_int($port) || $port < 1 || $port > 65535) {
            throw MqttPolicyViolationException::invalidTarget($targetUrl, 'invalid broker port');
        }

        return $port;
    }
}
