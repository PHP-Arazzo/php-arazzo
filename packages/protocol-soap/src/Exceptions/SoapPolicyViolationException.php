<?php

declare(strict_types=1);

namespace Alama\Arazzo\Protocol\Soap\Exceptions;

use Alama\Arazzo\Engine\Exceptions\ExecutionException;
use Alama\Arazzo\Protocol\Soap\Policy\SoapPolicy;

/**
 * Thrown when an outbound SOAP target URL violates the configured
 * {@see SoapPolicy} SSRF safety bounds.
 */
final class SoapPolicyViolationException extends ExecutionException
{
    public const string CODE_SCHEME_REFUSED = 'soap.scheme_refused';

    public const string CODE_DENIED_HOST = 'soap.denied_host';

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

    public function getErrorCode(): string
    {
        return $this->codeId;
    }
}
