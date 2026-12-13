<?php

declare(strict_types=1);

namespace Alama\Arazzo\Protocol\Http\Exceptions;

use Alama\Arazzo\Engine\Exceptions\EngineException;
use Alama\Arazzo\Protocol\Http\Policy\OutboundSafetyPolicy;

/**
 * Thrown when an outbound HTTP request or response violates configured
 * {@see OutboundSafetyPolicy} bounds.
 */
final class HttpPolicyViolationException extends EngineException
{
    public const string CODE_REDIRECT_LIMIT = 'transport.redirect_limit';

    public const string CODE_DOWNGRADE_REFUSED = 'transport.downgrade_refused';

    public const string CODE_RESPONSE_TOO_LARGE = 'transport.response_too_large';

    public const string CODE_SCHEME_REFUSED = 'transport.scheme_refused';

    public const string CODE_DENIED_HOST = 'transport.denied_host';

    public const string CODE_NON_GUZZLE_TIMEOUT = 'transport.non_guzzle_timeout_unsupported';

    public const string CODE_UNEXPECTED_REDIRECT = 'transport.unexpected_redirect';

    public const string CODE_UNPINNED_DISPATCH = 'transport.unpinned_dispatch_unsupported';

    public static function redirectLimitExceeded(string $url, int $maxRedirects): self
    {
        return new self(
            "Outbound HTTP request to '{$url}' exceeded the maximum redirect limit of {$maxRedirects}.",
            '/',
            self::CODE_REDIRECT_LIMIT,
        );
    }

    public static function downgradeRefused(string $fromUrl, string $toUrl): self
    {
        return new self(
            "Outbound HTTP redirect downgraded protocol from '{$fromUrl}' to '{$toUrl}'.",
            '/',
            self::CODE_DOWNGRADE_REFUSED,
        );
    }

    public static function responseTooLarge(string $url, int $maxResponseBytes): self
    {
        return new self(
            "Outbound HTTP response from '{$url}' exceeded the {$maxResponseBytes}-byte response limit.",
            '/',
            self::CODE_RESPONSE_TOO_LARGE,
        );
    }

    public static function schemeRefused(string $url, string $scheme): self
    {
        return new self(
            "Outbound HTTP target '{$url}' uses disallowed URI scheme '{$scheme}'.",
            '/',
            self::CODE_SCHEME_REFUSED,
        );
    }

    public static function deniedHost(string $url, string $host, string $reason): self
    {
        return new self(
            "Outbound HTTP target '{$url}' (host '{$host}') was refused by network policy: {$reason}.",
            '/',
            self::CODE_DENIED_HOST,
        );
    }

    public static function nonGuzzleCannotEnforceTimeout(string $url): self
    {
        return new self(
            "Outbound HTTP request to '{$url}' was refused because the injected non-Guzzle PSR-18 client cannot enforce timeout, connect_timeout, allow_redirects=false, stream=true, or IP pinning. Supply a GuzzleHttp\\ClientInterface or explicitly opt in via TransferPolicy::withAllowUnsafeClient(true).",
            '/',
            self::CODE_NON_GUZZLE_TIMEOUT,
        );
    }

    public static function unexpectedRedirect(string $url, int $statusCode): self
    {
        return new self(
            "Outbound HTTP request to '{$url}' received unexpected redirect status {$statusCode} from a non-Guzzle PSR-18 client without a validatable Location header.",
            '/',
            self::CODE_UNEXPECTED_REDIRECT,
        );
    }

    public static function unresolvableHost(string $host): self
    {
        return new self(
            "Outbound HTTP host '{$host}' could not be resolved to any IP address.",
            '/',
            self::CODE_DENIED_HOST,
        );
    }

    public static function unpinnedDispatchRefused(string $url): self
    {
        return new self(
            "Outbound HTTP request to '{$url}' was refused because the configured HTTP handler cannot enforce CURLOPT_RESOLVE IP pinning while private or link-local network blocking is active. Use a cURL-backed Guzzle handler or explicitly opt in via TransferPolicy::withAllowUnsafeClient(true).",
            '/',
            self::CODE_UNPINNED_DISPATCH,
        );
    }

    public function getErrorCode(): string
    {
        return $this->codeId;
    }
}
