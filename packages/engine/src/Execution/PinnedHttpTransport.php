<?php

declare(strict_types=1);

namespace Alama\Arazzo\Engine\Execution;

use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use ReflectionMethod;

/**
 * Shared vendor-free helper for IP-pinned, redirect-blocking, timeout-enforced,
 * byte-capped outbound HTTP transport across protocol plugins (SOAP, RPC)
 * without coupling them to `protocol-http`, `guzzlehttp/guzzle`, or `ext-curl`.
 *
 * @internal stays out of the advertised contract; not part of the public API surface
 */
final readonly class PinnedHttpTransport
{
    private const int STREAM_CHUNK_BYTES = 8192;

    /**
     * @param  list<string>  $resolvedIps
     */
    public static function buildCurlResolve(RequestInterface $request, array $resolvedIps): ?string
    {
        if ($resolvedIps === []) {
            return null;
        }

        $uri = $request->getUri();
        $host = strtolower(trim($uri->getHost()));
        if ($host === '') {
            return null;
        }

        $scheme = strtolower($uri->getScheme());
        $port = $uri->getPort() ?? ($scheme === 'https' ? 443 : 80);
        $formatted = array_map(
            static fn (string $ip): string => str_contains($ip, ':') && !str_starts_with($ip, '[') ? "[{$ip}]" : $ip,
            $resolvedIps,
        );

        return "{$host}:{$port}:".implode(',', $formatted);
    }

    /**
     * @return array<string, mixed>
     */
    public static function buildGuzzleOptions(
        RequestInterface $request,
        float $connectTimeout,
        float $totalTimeout,
        ?string $curlResolve = null,
        bool $stream = true,
    ): array {
        $options = [
            'headers' => self::normalizeHeaders($request),
            'body' => (string) $request->getBody(),
            'allow_redirects' => false,
            'stream' => $stream,
            'http_errors' => false,
            'connect_timeout' => $connectTimeout,
            'timeout' => $totalTimeout,
        ];

        if ($curlResolve !== null && defined('CURLOPT_RESOLVE')) {
            $options['curl'] = [constant('CURLOPT_RESOLVE') => [$curlResolve]];
        }

        return $options;
    }

    /**
     * Invokes Guzzle's `request()` method without importing Guzzle symbols.
     *
     * @param  array<string, mixed>  $options
     */
    public static function invokeGuzzleRequest(
        object $client,
        RequestInterface $request,
        array $options,
    ): ?ResponseInterface {
        if (!method_exists($client, 'request')) {
            return null;
        }

        $response = (new ReflectionMethod($client, 'request'))->invoke(
            $client,
            $request->getMethod(),
            (string) $request->getUri(),
            $options,
        );

        return $response instanceof ResponseInterface ? $response : null;
    }

    /**
     * Streams a PSR-7 response body up to `$maxResponseBytes`. Closes the
     * underlying stream and returns `null` if either the declared
     * `Content-Length` or the streamed byte count exceeds the limit.
     */
    public static function readBoundedBody(ResponseInterface $response, int $maxResponseBytes): ?string
    {
        $contentLength = trim($response->getHeaderLine('Content-Length'));
        if ($contentLength !== '' && preg_match('/^\d+$/', $contentLength) === 1 && (int) $contentLength > $maxResponseBytes) {
            $response->getBody()->close();

            return null;
        }

        $body = $response->getBody();
        if ($body->isSeekable()) {
            $body->rewind();
        }

        $buffer = '';
        $bytesRead = 0;

        while (!$body->eof()) {
            $remaining = ($maxResponseBytes - $bytesRead) + 1;
            $chunk = $body->read(min(self::STREAM_CHUNK_BYTES, max(1, $remaining)));
            if ($chunk === '') {
                break;
            }

            $bytesRead += strlen($chunk);
            if ($bytesRead > $maxResponseBytes) {
                $body->close();

                return null;
            }

            $buffer .= $chunk;
        }

        return $buffer;
    }

    public static function isRedirectStatus(int $statusCode): bool
    {
        return $statusCode >= 300 && $statusCode < 400;
    }

    /**
     * @return array<int|string, list<string>>
     */
    private static function normalizeHeaders(RequestInterface $request): array
    {
        return array_map(
            static fn (array $values): array => $values === [] ? [''] : array_values(array_map(strval(...), $values)),
            $request->getHeaders(),
        );
    }
}
