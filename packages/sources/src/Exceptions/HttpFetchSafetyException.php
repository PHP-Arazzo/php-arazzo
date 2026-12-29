<?php

declare(strict_types=1);

namespace Alama\Arazzo\Sources\Exceptions;

use Alama\Arazzo\Sources\Policy\FetchPolicy;

/**
 * Thrown when an outbound HTTP source fetch violates SSRF host/IP safety
 * checks or redirect loop/hop limits defined by {@see FetchPolicy}.
 */
final class HttpFetchSafetyException extends SourceFetchException
{
    public static function hostDisallowed(string $url, string $host): self
    {
        return new self("Host '{$host}' for {$url} is disallowed by FetchPolicy.");
    }

    public static function resolvedIpDisallowed(string $url, string $host, string $ip): self
    {
        return new self("Host '{$host}' for {$url} resolved to disallowed IP '{$ip}'.");
    }

    public static function redirectLimitExceeded(string $url, int $maxRedirects): self
    {
        return new self("HTTP redirect limit of {$maxRedirects} exceeded while fetching {$url}.");
    }

    public static function redirectLoopDetected(string $url): self
    {
        return new self("Redirect loop detected while fetching {$url}.");
    }

    public static function missingRedirectLocation(string $url, int $statusCode): self
    {
        return new self("HTTP redirect status {$statusCode} for {$url} is missing a Location header.");
    }
}
