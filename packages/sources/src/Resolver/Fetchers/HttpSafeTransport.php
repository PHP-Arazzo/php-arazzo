<?php

declare(strict_types=1);

namespace Alama\Arazzo\Sources\Resolver\Fetchers;

use Alama\Arazzo\Sources\Exceptions\HttpFetchSafetyException;
use Alama\Arazzo\Sources\Exceptions\SourceFetchException;
use Alama\Arazzo\Sources\Policy\FetchPolicy;
use Closure;
use GuzzleHttp\ClientInterface as GuzzleClientInterface;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\Psr7\Uri;
use GuzzleHttp\Psr7\UriResolver;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestFactoryInterface;

/**
 * Executes HTTP source fetch hops with per-hop SSRF validation, manual redirect
 * loop/limit enforcement, cross-origin credential stripping, cURL IP pinning,
 * timeout forwarding, and bounded chunked streaming.
 *
 * @internal stays out of the advertised contract; not part of the public API surface
 */
final readonly class HttpSafeTransport
{
    private const int STREAM_CHUNK_BYTES = 8192;

    /** @var list<int> */
    private const array REDIRECT_STATUSES = [301, 302, 303, 307, 308];

    /** @var list<string> */
    private const array SENSITIVE_HEADERS = [
        'Authorization',
        'Proxy-Authorization',
        'Cookie',
    ];

    public function __construct(
        private ClientInterface $client,
        private RequestFactoryInterface $requestFactory,
        private FetchPolicy $policy,
        private HttpTargetGuard $guard,
    ) {}

    /**
     * @param  array<string, string>  $traceHeaders
     * @return array{body: string, statusCode: int, bytes: int}
     */
    public function execute(string $initialUrl, array $traceHeaders): array
    {
        $currentUrl = $initialUrl;
        $originUri = new Uri($initialUrl);
        $visited = [];
        $hops = 0;
        $crossedOrigin = false;

        while (true) {
            $visited[$currentUrl] = true;
            $resolvedIps = $this->guard->assertTargetAllowed($currentUrl, $this->policy);
            $crossedOrigin = $crossedOrigin || ($hops > 0 && self::isCrossOrigin($originUri, new Uri($currentUrl)));
            $hop = $this->dispatchHop($currentUrl, $traceHeaders, $resolvedIps, $crossedOrigin);

            if ($hop['redirect'] !== null) {
                $hops++;
                $currentUrl = $this->resolveNextHop($currentUrl, $hop['redirect'], $hops, $visited);

                continue;
            }

            return ['body' => $hop['body'], 'statusCode' => $hop['statusCode'], 'bytes' => $hop['bytes']];
        }
    }

    /**
     * @param  array<string, string>  $traceHeaders
     * @param  list<string>  $resolvedIps
     * @return array{statusCode: int, redirect: ?string, body: string, bytes: int}
     */
    private function dispatchHop(
        string $url,
        array $traceHeaders,
        array $resolvedIps,
        bool $stripCredentials,
    ): array {
        $request = $this->requestFactory->createRequest('GET', $url);
        foreach ($traceHeaders as $header => $value) {
            $request = $request->withHeader($header, $value);
        }

        if ($stripCredentials) {
            foreach (self::SENSITIVE_HEADERS as $header) {
                $request = $request->withoutHeader($header);
            }
        }

        try {
            $response = $this->client instanceof GuzzleClientInterface
                ? $this->client->request('GET', $url, $this->buildGuzzleOptions($url, self::normalizeHeaders($request->getHeaders()), $resolvedIps))
                : $this->client->sendRequest($request);
        } catch (GuzzleException|ClientExceptionInterface $e) {
            throw self::unwrapTransportError($url, $e);
        }

        $statusCode = $response->getStatusCode();
        if (in_array($statusCode, self::REDIRECT_STATUSES, true)) {
            $location = trim($response->getHeaderLine('Location'));
            $response->getBody()->close();

            return ['statusCode' => $statusCode, 'redirect' => self::requireLocation($url, $statusCode, $location), 'body' => '', 'bytes' => 0];
        }

        self::assertSuccessStatus($url, $statusCode);

        $stream = $response->getBody();
        if (self::exceedsContentLength($response->getHeaderLine('Content-Length'), $this->policy->maxBytes)) {
            $stream->close();

            throw SourceFetchException::responseTooLarge($url, $this->policy->maxBytes);
        }

        if ($stream->isSeekable()) {
            $stream->rewind();
        }

        $body = $this->readBoundedStream(
            $url,
            static fn (int $length): string => $stream->read($length),
            static fn (): bool => $stream->eof(),
            static function () use ($stream): void {
                $stream->close();
            },
        );

        return ['statusCode' => $statusCode, 'redirect' => null, 'body' => $body, 'bytes' => strlen($body)];
    }

    /**
     * @param  Closure(int): string  $readChunk
     * @param  Closure(): bool  $isEof
     * @param  Closure(): void  $close
     */
    private function readBoundedStream(string $url, Closure $readChunk, Closure $isEof, Closure $close): string
    {
        $body = '';
        $bytesRead = 0;

        while (!$isEof()) {
            $remaining = ($this->policy->maxBytes - $bytesRead) + 1;
            $chunk = $readChunk(min(self::STREAM_CHUNK_BYTES, max(1, $remaining)));
            if ($chunk === '') {
                break;
            }

            $bytesRead += strlen($chunk);
            if ($bytesRead > $this->policy->maxBytes) {
                $close();

                throw SourceFetchException::responseTooLarge($url, $this->policy->maxBytes);
            }

            $body .= $chunk;
        }

        return $body;
    }

    private static function unwrapTransportError(string $url, GuzzleException|ClientExceptionInterface $e): SourceFetchException
    {
        $previous = $e->getPrevious();

        return $previous instanceof SourceFetchException
            ? $previous
            : SourceFetchException::httpConnectionFailed($url, $e);
    }

    /**
     * @param  array<array<string>>  $headers
     * @return array<int|string, list<string>>
     */
    private static function normalizeHeaders(array $headers): array
    {
        return array_map(
            static fn (array $values): array => array_values($values),
            $headers,
        );
    }

    private static function requireLocation(string $url, int $statusCode, string $location): string
    {
        if ($location === '') {
            throw HttpFetchSafetyException::missingRedirectLocation($url, $statusCode);
        }

        return $location;
    }

    private static function assertSuccessStatus(string $url, int $statusCode): void
    {
        if ($statusCode < 200 || $statusCode >= 300) {
            throw SourceFetchException::httpErrorStatus($url, $statusCode);
        }
    }

    private static function exceedsContentLength(string $headerValue, int $maxBytes): bool
    {
        $trimmed = trim($headerValue);

        return $trimmed !== '' && preg_match('/^\d+$/', $trimmed) === 1 && (int) $trimmed > $maxBytes;
    }

    /**
     * @param  array<string, true>  $visited
     */
    private function resolveNextHop(string $currentUrl, string $location, int $hops, array $visited): string
    {
        if ($hops > $this->policy->maxRedirects) {
            throw HttpFetchSafetyException::redirectLimitExceeded($currentUrl, $this->policy->maxRedirects);
        }

        $nextUrl = (string) UriResolver::resolve(new Uri($currentUrl), new Uri($location));
        if (isset($visited[$nextUrl])) {
            throw HttpFetchSafetyException::redirectLoopDetected($nextUrl);
        }

        return $nextUrl;
    }

    /**
     * @param  array<int|string, list<string>>  $headers
     * @param  list<string>  $resolvedIps
     * @return array<string, mixed>
     */
    private function buildGuzzleOptions(string $url, array $headers, array $resolvedIps): array
    {
        assert($this->client instanceof GuzzleClientInterface);
        $curlResolve = SourceGuzzleHandlerInspector::buildCurlResolve($url, $resolvedIps);
        $canPin = SourceGuzzleHandlerInspector::canEnforceCurlResolve($this->client);
        $curlOpt = SourceGuzzleHandlerInspector::curlResolveOption();
        $stream = !($curlResolve !== null && $canPin && SourceGuzzleHandlerInspector::needsBufferedPinning($this->client));
        $maxBytes = $this->policy->maxBytes;

        $options = [
            'headers' => $headers,
            'allow_redirects' => false,
            'http_errors' => false,
            'stream' => $stream,
            'connect_timeout' => $this->policy->connectTimeout,
            'timeout' => $this->policy->timeout,
            'progress' => static function (int|float $dlTotal, int|float $dlNow) use ($url, $maxBytes): void {
                if ($dlTotal > $maxBytes || $dlNow > $maxBytes) {
                    throw SourceFetchException::responseTooLarge($url, $maxBytes);
                }
            },
        ];

        if ($curlResolve !== null && $canPin && $curlOpt !== null) {
            $options['curl'] = [$curlOpt => [$curlResolve]];
        }

        return $options;
    }

    private static function isCrossOrigin(Uri $origin, Uri $target): bool
    {
        $originScheme = strtolower($origin->getScheme());
        $targetScheme = strtolower($target->getScheme());

        return $originScheme !== $targetScheme
            || strtolower($origin->getHost()) !== strtolower($target->getHost())
            || ($origin->getPort() ?? ($originScheme === 'https' ? 443 : 80))
                !== ($target->getPort() ?? ($targetScheme === 'https' ? 443 : 80));
    }
}
