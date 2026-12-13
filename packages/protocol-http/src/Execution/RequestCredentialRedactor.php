<?php

declare(strict_types=1);

namespace Alama\Arazzo\Protocol\Http\Execution;

use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\UriInterface;

/**
 * Redacts or strips credential-bearing query parameters, headers, cookies, and
 * URI userinfo before URLs or request records reach logs, traces, workflow
 * context, or failure outcomes.
 *
 * @internal stays out of the advertised contract; not part of the public API surface
 */
final readonly class RequestCredentialRedactor
{
    public const string REDACTED = 'REDACTED';

    /** @var list<string> */
    private const array SENSITIVE_QUERY_KEYS = [
        'api_key',
        'apikey',
        'api-key',
        'access_token',
        'auth_token',
        'id_token',
        'refresh_token',
        'token',
        'secret',
        'client_secret',
        'password',
        'passwd',
        'private_key',
        'authorization',
    ];

    /**
     * Returns a sanitized URI string safe for PSR-3 logs and OTel `url.full`
     * attributes, redacting userinfo passwords and credential query values.
     *
     * @param  list<string>  $queryKeys  Explicit query credential parameter names
     */
    public static function redactUrl(UriInterface $uri, array $queryKeys = []): string
    {
        $uri = self::redactUserInfo($uri);
        $query = $uri->getQuery();
        if ($query === '') {
            return (string) $uri;
        }

        $secretKeys = self::buildSecretKeyMap($queryKeys);
        $redacted = [];
        foreach (explode('&', $query) as $segment) {
            $redacted[] = self::redactQuerySegment($segment, $secretKeys);
        }

        return (string) $uri->withQuery(implode('&', $redacted));
    }

    /**
     * Replaces credential-bearing URLs and query credential pairs inside an
     * error message before writing it to logs or trace span attributes.
     *
     * @param  list<string>  $queryKeys  Explicit query credential parameter names
     */
    public static function redactMessage(string $message, UriInterface $rawUri, array $queryKeys = []): string
    {
        $rawUrl = (string) $rawUri;
        $safeUrl = self::redactUrl($rawUri, $queryKeys);
        if ($rawUrl !== '' && $rawUrl !== $safeUrl) {
            $message = str_replace($rawUrl, $safeUrl, $message);
        }

        $query = $rawUri->getQuery();
        if ($query === '') {
            return $message;
        }

        return self::redactQueryPairsInMessage($message, $query, self::buildSecretKeyMap($queryKeys));
    }

    /**
     * Strips injected credential headers, query parameters, and cookies from a
     * captured request record so secrets never enter WorkflowContext or failure
     * StepExecutionOutcome payloads.
     *
     * @param  list<string>  $headers
     * @param  list<string>  $queryKeys
     * @param  list<string>  $cookieNames
     */
    public static function stripCredentials(
        RequestInterface $request,
        array $headers = [],
        array $queryKeys = [],
        array $cookieNames = [],
    ): RequestInterface {
        foreach ($headers as $headerName) {
            if ($headerName !== '') {
                $request = $request->withoutHeader($headerName);
            }
        }

        if ($queryKeys !== []) {
            $request = self::stripQueryParams($request, $queryKeys);
        }

        if ($cookieNames !== []) {
            $request = self::stripCookies($request, $cookieNames);
        }

        return $request;
    }

    private static function redactUserInfo(UriInterface $uri): UriInterface
    {
        $userInfo = $uri->getUserInfo();
        if (!str_contains($userInfo, ':')) {
            return $uri;
        }

        [$user] = explode(':', $userInfo, 2);

        return $uri->withUserInfo($user, self::REDACTED);
    }

    /**
     * @param  list<string>  $queryKeys
     * @return array<string, true>
     */
    private static function buildSecretKeyMap(array $queryKeys): array
    {
        $map = [];
        foreach (self::SENSITIVE_QUERY_KEYS as $key) {
            $map[$key] = true;
        }

        foreach ($queryKeys as $key) {
            $normalized = strtolower(trim($key));
            if ($normalized !== '') {
                $map[$normalized] = true;
            }
        }

        return $map;
    }

    /**
     * @param  array<string, true>  $secretKeys
     */
    private static function redactQuerySegment(string $segment, array $secretKeys): string
    {
        if ($segment === '') {
            return '';
        }

        $parts = explode('=', $segment, 2);
        $rawKey = $parts[0];
        $decodedKey = strtolower(rawurldecode($rawKey));

        if (isset($secretKeys[$decodedKey])) {
            return $rawKey.'='.self::REDACTED;
        }

        return $segment;
    }

    /**
     * @param  array<string, true>  $secretKeys
     */
    private static function redactQueryPairsInMessage(string $message, string $query, array $secretKeys): string
    {
        foreach (explode('&', $query) as $segment) {
            if (!str_contains($segment, '=')) {
                continue;
            }

            [$rawKey, $rawVal] = explode('=', $segment, 2);
            $decodedKey = rawurldecode($rawKey);
            if ($rawVal === '' || !isset($secretKeys[strtolower($decodedKey)])) {
                continue;
            }

            $message = str_replace($segment, $rawKey.'='.self::REDACTED, $message);
            $decodedPair = $decodedKey.'='.rawurldecode($rawVal);
            $message = str_replace($decodedPair, $decodedKey.'='.self::REDACTED, $message);
        }

        return $message;
    }

    /**
     * @param  list<string>  $queryKeys
     */
    private static function stripQueryParams(RequestInterface $request, array $queryKeys): RequestInterface
    {
        $uri = $request->getUri();
        $query = $uri->getQuery();
        if ($query === '') {
            return $request;
        }

        $targets = [];
        foreach ($queryKeys as $key) {
            $normalized = strtolower(trim($key));
            if ($normalized !== '') {
                $targets[$normalized] = true;
            }
        }

        $kept = [];
        foreach (explode('&', $query) as $segment) {
            [$rawKey] = explode('=', $segment, 2);
            if (!isset($targets[strtolower(rawurldecode($rawKey))])) {
                $kept[] = $segment;
            }
        }

        return $request->withUri($uri->withQuery(implode('&', $kept)));
    }

    /**
     * @param  list<string>  $cookieNames
     */
    private static function stripCookies(RequestInterface $request, array $cookieNames): RequestInterface
    {
        if (!$request->hasHeader('Cookie')) {
            return $request;
        }

        $targets = [];
        foreach ($cookieNames as $name) {
            $normalized = strtolower(trim($name));
            if ($normalized !== '') {
                $targets[$normalized] = true;
            }
        }

        $kept = [];
        foreach (explode(';', $request->getHeaderLine('Cookie')) as $pair) {
            $trimmed = trim($pair);
            if ($trimmed === '') {
                continue;
            }

            [$cookieName] = explode('=', $trimmed, 2);
            if (!isset($targets[strtolower(trim($cookieName))])) {
                $kept[] = $trimmed;
            }
        }

        if ($kept === []) {
            return $request->withoutHeader('Cookie');
        }

        return $request->withHeader('Cookie', implode('; ', $kept));
    }
}
