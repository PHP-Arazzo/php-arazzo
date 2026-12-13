<?php

declare(strict_types=1);

namespace Alama\Arazzo\Protocol\Rpc\Exceptions;

use Alama\Arazzo\Engine\Exceptions\ExecutionException;

/**
 * Thrown when an outbound RPC target violates configured SSRF/network safety bounds.
 */
final class RpcPolicyViolationException extends ExecutionException
{
    public const string CODE_SCHEME_REFUSED = 'rpc.scheme_refused';

    public const string CODE_DENIED_HOST = 'rpc.denied_host';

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

    public function getErrorCode(): string
    {
        return $this->codeId;
    }
}
