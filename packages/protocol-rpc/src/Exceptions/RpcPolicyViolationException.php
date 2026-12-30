<?php

declare(strict_types=1);

namespace Alama\Arazzo\Protocol\Rpc\Exceptions;

use Alama\Arazzo\Engine\Exceptions\ExecutionException;

/**
 * Thrown when an outbound RPC request or response violates configured SSRF,
 * redirect, size, or transport safety bounds.
 */
final class RpcPolicyViolationException extends ExecutionException
{
    public const string CODE_SCHEME_REFUSED = 'rpc.scheme_refused';

    public const string CODE_DENIED_HOST = 'rpc.denied_host';

    public const string CODE_REDIRECT_REFUSED = 'rpc.redirect_refused';

    public const string CODE_RESPONSE_TOO_LARGE = 'rpc.response_too_large';

    public const string CODE_NON_GUZZLE_CLIENT = 'rpc.non_guzzle_client_unsupported';

    public const string CODE_UNPINNED_DISPATCH = 'rpc.unpinned_dispatch_unsupported';

    public static function schemeRefused(string $url, string $scheme): self
    {
        return new self(
            "Outbound RPC target '{$url}' uses disallowed URI scheme '{$scheme}'.",
            '/',
            self::CODE_SCHEME_REFUSED,
        );
    }

    public static function deniedHost(string $url, string $host, string $reason): self
    {
        return new self(
            "Outbound RPC target '{$url}' (host '{$host}') was refused by safety policy: {$reason}.",
            '/',
            self::CODE_DENIED_HOST,
        );
    }

    public static function unresolvableHost(string $host): self
    {
        return new self(
            "Outbound RPC host '{$host}' could not be resolved to any IP address.",
            '/',
            self::CODE_DENIED_HOST,
        );
    }

    public static function redirectRefused(string $url, int $statusCode, string $location = ''): self
    {
        $suffix = $location !== '' ? " (Location: '{$location}')" : '';

        return new self(
            "Outbound RPC request to '{$url}' received disallowed {$statusCode} redirect{$suffix}.",
            '/',
            self::CODE_REDIRECT_REFUSED,
        );
    }

    public static function responseTooLarge(string $url, int $maxResponseBytes): self
    {
        return new self(
            "Outbound RPC response from '{$url}' exceeded the {$maxResponseBytes}-byte response limit.",
            '/',
            self::CODE_RESPONSE_TOO_LARGE,
        );
    }

    public static function nonGuzzleClientRefused(string $url): self
    {
        return new self(
            "Outbound RPC request to '{$url}' was refused because the injected non-Guzzle PSR-18 client cannot enforce timeout, connect_timeout, allow_redirects=false, stream=true, or IP pinning. Supply a GuzzleHttp\\ClientInterface or explicitly opt in via RpcOutboundSafetyPolicy::withAllowUnsafeClient(true).",
            '/',
            self::CODE_NON_GUZZLE_CLIENT,
        );
    }

    public static function unpinnedDispatchRefused(string $url): self
    {
        return new self(
            "Outbound RPC request to '{$url}' was refused because the configured HTTP handler cannot enforce CURLOPT_RESOLVE IP pinning while private or link-local network blocking is active. Use a cURL-backed Guzzle handler or explicitly opt in via RpcOutboundSafetyPolicy::withAllowUnsafeClient(true).",
            '/',
            self::CODE_UNPINNED_DISPATCH,
        );
    }

    public function getErrorCode(): string
    {
        return $this->codeId;
    }
}
