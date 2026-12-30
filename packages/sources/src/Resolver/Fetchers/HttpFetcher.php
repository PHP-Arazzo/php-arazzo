<?php

declare(strict_types=1);

namespace Alama\Arazzo\Sources\Resolver\Fetchers;

use Alama\Arazzo\Contracts\Observability\NullTracer;
use Alama\Arazzo\Contracts\Observability\TracerInterface;
use Alama\Arazzo\Sources\Exceptions\SourceFetchException;
use Alama\Arazzo\Sources\Policy\FetchPolicy;
use Alama\Arazzo\Sources\Resolver\Interfaces\SourceFetcher;
use Alama\Arazzo\Sources\Resolver\UriReferenceResolver;
use GuzzleHttp\Psr7\HttpFactory;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * @internal stays out of the advertised contract; not part of the public API surface
 */
final class HttpFetcher implements SourceFetcher
{
    private readonly RequestFactoryInterface $requestFactory;

    private readonly FetchPolicy $policy;

    private readonly LoggerInterface $logger;

    private readonly TracerInterface $tracer;

    private SourceHostResolver $hostResolver;

    public function __construct(
        private readonly ClientInterface $client,
        ?RequestFactoryInterface $requestFactory = null,
        ?FetchPolicy $policy = null,
        ?LoggerInterface $logger = null,
        ?TracerInterface $tracer = null,
    ) {
        $this->requestFactory = $requestFactory ?? new HttpFactory();
        $this->policy = $policy ?? FetchPolicy::default();
        $this->logger = $logger ?? new NullLogger();
        $this->tracer = $tracer ?? new NullTracer();
        $this->hostResolver = new SourceHostResolver();
    }

    public function withHostResolver(SourceHostResolver $hostResolver): self
    {
        $clone = clone $this;
        $clone->hostResolver = $hostResolver;

        return $clone;
    }

    public function fetch(string $urlOrPath, string $basePath): string
    {
        $url = self::resolveUrl($urlOrPath, $basePath);
        $span = $this->tracer->startSpan('arazzo.source.fetch', ['url.full' => $url]);

        try {
            $carrier = [];
            $this->tracer->injectContext($carrier);

            $transport = new HttpSafeTransport(
                $this->client,
                $this->requestFactory,
                $this->policy,
                new HttpTargetGuard($this->hostResolver),
            );

            try {
                $result = $transport->execute($url, $carrier);
            } catch (SourceFetchException $e) {
                $span->recordException($e);
                $span->setStatus(false, $e->getMessage());
                $this->logFailure($url, $e);

                throw $e;
            }

            $span->setAttribute('http.response.status_code', $result['statusCode']);
            $span->setAttribute('http.response.body.size', $result['bytes']);
            $span->setStatus(true);
            $this->logger->debug('Fetched remote source.', [
                'url' => $url,
                'status' => $result['statusCode'],
                'bytes' => $result['bytes'],
            ]);

            return $result['body'];
        } finally {
            $span->end();
        }
    }

    private function logFailure(string $url, SourceFetchException $e): void
    {
        if (str_contains($e->getMessage(), 'exceeded maximum size of')) {
            $this->logger->warning('HTTP source response exceeded FetchPolicy::maxBytes.', [
                'url' => $url,
                'max_bytes' => $this->policy->maxBytes,
            ]);

            return;
        }

        $this->logger->warning('HTTP request failed while fetching source.', [
            'url' => $url,
            'error' => $e->getMessage(),
        ]);
    }

    private static function resolveUrl(string $urlOrPath, string $basePath): string
    {
        $urlScheme = self::extractScheme($urlOrPath);
        if ($urlScheme !== null) {
            if (!self::isHttpScheme($urlScheme)) {
                throw SourceFetchException::schemeDisallowed($urlScheme);
            }

            return UriReferenceResolver::resolve($urlOrPath, $basePath);
        }

        if (!self::isHttpScheme(self::extractScheme($basePath))) {
            throw SourceFetchException::relativeUrlRequiresHttpBase($urlOrPath);
        }

        return UriReferenceResolver::resolve($urlOrPath, $basePath);
    }

    private static function extractScheme(string $uri): ?string
    {
        $scheme = parse_url(trim($uri), PHP_URL_SCHEME);

        return is_string($scheme) && strlen($scheme) > 1 ? strtolower($scheme) : null;
    }

    private static function isHttpScheme(?string $scheme): bool
    {
        return $scheme === 'http' || $scheme === 'https';
    }
}
