<?php

declare(strict_types=1);

namespace Alama\Arazzo\Protocol\Http\Execution;

use Alama\Arazzo\Contracts\Policy\Credential;
use Alama\Arazzo\Contracts\Policy\CredentialType;
use Alama\Arazzo\Contracts\Policy\SourcePolicy;
use Alama\Arazzo\Protocol\AsyncApi\Execution\AsyncApiSourcePolicyApplicator as BaseApplicator;
use Psr\Http\Message\RequestInterface;

/**
 * Applies a source-addressed {@see SourcePolicy} to AsyncAPI HTTP requests:
 * server URL / template variable substitution, default static headers, and
 * outbound credential injection.
 *
 * @internal stays out of the advertised contract; not part of the public API surface
 */
final readonly class AsyncApiSourcePolicyApplicator extends BaseApplicator
{
    public function applyToRequest(RequestInterface $request, ?SourcePolicy $policy): RequestInterface
    {
        if ($policy === null) {
            return $request;
        }

        foreach ($policy->headers as $name => $value) {
            if (!$request->hasHeader($name)) {
                $request = $request->withHeader($name, $value);
            }
        }

        foreach ($policy->credentials as $schemeName => $credential) {
            $request = self::applyCredential($request, $schemeName, $credential);
        }

        return $request;
    }

    /**
     * Returns custom API-key credential header names injected from {@see SourcePolicy}
     * so cross-origin redirects strip them automatically.
     *
     * @return list<string>
     */
    public function injectedHeaderNames(?SourcePolicy $policy): array
    {
        if ($policy === null) {
            return [];
        }

        $headers = [];
        foreach ($policy->credentials as $schemeName => $credential) {
            $trimmed = trim($schemeName);
            if ($credential->type === CredentialType::ApiKey && $trimmed !== '') {
                $headers[] = $trimmed;
            }
        }

        return $headers;
    }

    private static function applyCredential(
        RequestInterface $request,
        string $schemeName,
        Credential $credential,
    ): RequestInterface {
        $trimmed = trim($schemeName);

        return match ($credential->type) {
            CredentialType::ApiKey => $trimmed !== ''
                ? $request->withHeader($trimmed, $credential->value ?? '')
                : $request,
            CredentialType::Bearer, CredentialType::OAuth2 => $request->withHeader(
                'Authorization',
                ($credential->tokenType ?? 'Bearer').' '.($credential->value ?? ''),
            ),
            CredentialType::Basic => $request->withHeader(
                'Authorization',
                'Basic '.base64_encode(($credential->username ?? '').':'.($credential->password ?? '')),
            ),
        };
    }
}
