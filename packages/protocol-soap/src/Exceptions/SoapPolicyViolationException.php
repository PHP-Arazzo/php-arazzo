<?php

declare(strict_types=1);

namespace Alama\Arazzo\Protocol\Soap\Exceptions;

use Alama\Arazzo\Engine\Exceptions\ExecutionException;
use Alama\Arazzo\Protocol\Soap\Policy\SoapPolicy;

/**
 * Thrown when an outbound SOAP request or response violates the configured
 * {@see SoapPolicy} safety bounds.
 */
final class SoapPolicyViolationException extends ExecutionException
{
    public const string CODE_SCHEME_REFUSED = 'soap.scheme_refused';

    public const string CODE_DENIED_HOST = 'soap.denied_host';

    public const string CODE_REDIRECT_REFUSED = 'soap.redirect_refused';

    public const string CODE_RESPONSE_TOO_LARGE = 'soap.response_too_large';

    public const string CODE_NON_GUZZLE_CLIENT = 'soap.non_guzzle_client_unsupported';

    public const string CODE_UNPINNED_DISPATCH = 'soap.unpinned_dispatch_unsupported';

    public static function schemeRefused(string $url, string $scheme): self
    {
        return new self(
            "Outbound SOAP target '{$url}' uses disallowed URI scheme '{$scheme}'.",
            '/',
            self::CODE_SCHEME_REFUSED,
        );
    }

    public static function deniedHost(string $url, string $host, string $reason): self
    {
        return new self(
            "Outbound SOAP target '{$url}' (host '{$host}') was refused by network policy: {$reason}.",
            '/',
            self::CODE_DENIED_HOST,
        );
    }

    public static function unresolvableHost(string $host): self
    {
        return new self(
            "Outbound SOAP host '{$host}' could not be resolved to any IP address.",
            '/',
            self::CODE_DENIED_HOST,
        );
    }

    public static function redirectRefused(string $url, int $statusCode, string $location = ''): self
    {
        $suffix = $location !== '' ? " (Location: '{$location}')" : '';

        return new self(
            "Outbound SOAP request to '{$url}' received disallowed {$statusCode} redirect{$suffix}.",
            '/',
            self::CODE_REDIRECT_REFUSED,
        );
    }

    public static function responseTooLarge(string $url, int $maxResponseBytes): self
    {
        return new self(
            "Outbound SOAP response from '{$url}' exceeded the {$maxResponseBytes}-byte response limit.",
            '/',
            self::CODE_RESPONSE_TOO_LARGE,
        );
    }

    public static function nonGuzzleClientRefused(string $url): self
    {
        return new self(
            "Outbound SOAP request to '{$url}' was refused because the injected non-Guzzle PSR-18 client cannot enforce timeout, connect_timeout, allow_redirects=false, stream=true, or IP pinning. Supply a GuzzleHttp\\ClientInterface or explicitly opt in via SoapPolicy::withAllowUnsafeClient(true).",
            '/',
            self::CODE_NON_GUZZLE_CLIENT,
        );
    }

    public static function unpinnedDispatchRefused(string $url): self
    {
        return new self(
            "Outbound SOAP request to '{$url}' was refused because the configured HTTP handler cannot enforce CURLOPT_RESOLVE IP pinning while private or link-local network blocking is active. Use a cURL-backed Guzzle handler or explicitly opt in via SoapPolicy::withAllowUnsafeClient(true).",
            '/',
            self::CODE_UNPINNED_DISPATCH,
        );
    }

    public function getErrorCode(): string
    {
        return $this->codeId;
    }
}
