<?php

declare(strict_types=1);

namespace Alama\Arazzo\Sources;

use Alama\Arazzo\Contracts\Data\KnownOperations;
use Alama\Arazzo\Contracts\Data\ResolvedOperationCollection;
use Alama\Arazzo\Contracts\Data\SourceInspectionResult;
use Alama\Arazzo\Contracts\Interfaces\SourceFetcherInterface;
use Alama\Arazzo\Contracts\Interfaces\SourceNormalizerInterface;
use Alama\Arazzo\Contracts\Interfaces\SourceResolverInterface;
use Alama\Arazzo\Contracts\Observability\TracerInterface;
use Alama\Arazzo\Contracts\Spec\ArazzoDocument;
use Alama\Arazzo\Contracts\Spec\Enum\SourceType;
use Alama\Arazzo\Contracts\Spec\SourceDescription;
use Alama\Arazzo\Contracts\Spec\SourceDocument;
use Alama\Arazzo\Document\Parser\DecodePolicy;
use Alama\Arazzo\Sources\Exceptions\SourceFetchException;
use Alama\Arazzo\Sources\Inspection\SourceInspector;
use Alama\Arazzo\Sources\Normalizer\DefaultNormalizers;
use Alama\Arazzo\Sources\Normalizer\SourceOperationsNormalizer;
use Alama\Arazzo\Sources\Policy\FetchPolicy;
use Alama\Arazzo\Sources\Resolver\DefaultSourceResolver;
use Alama\Arazzo\Sources\Resolver\Fetchers\DefaultFetchers;
use Alama\Arazzo\Sources\Resolver\Fetchers\LocalFetcher;
use Alama\Arazzo\Sources\Resolver\SourceSeedMap;
use Alama\Arazzo\Sources\Resolver\SourcesRuntimeConfig;
use Alama\Arazzo\Sources\Resolver\UriReferenceResolver;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Log\LoggerInterface;
use Throwable;

final readonly class Sources implements SourcesInterface
{
    private SourceResolverInterface $resolver;

    /** @var array<string, SourceNormalizerInterface> */
    private array $normalizers;

    /** @var array<string, SourceDocument> */
    private array $documents;

    private FetchPolicy $policy;

    private SourcesRuntimeConfig $runtime;

    /**
     * @param  array<string, SourceNormalizerInterface>  $normalizers
     * @param  array<string, SourceDocument>  $documents
     */
    public function __construct(
        ?SourceResolverInterface $resolver = null,
        array $normalizers = [],
        array $documents = [],
        ?FetchPolicy $policy = null,
        ?SourcesRuntimeConfig $runtime = null,
    ) {
        $this->policy = $policy ?? FetchPolicy::default();
        $baseRuntime = $runtime ?? new SourcesRuntimeConfig();
        $this->runtime = $resolver === null ? $baseRuntime->withoutCustomFetchers() : $baseRuntime;
        $this->resolver = $resolver ?? new DefaultSourceResolver(
            fetchers: DefaultFetchers::make($this->policy, $this->runtime),
            decodePolicy: DecodePolicy::default()->withMaxBytes($this->policy->maxBytes),
            seeded: $documents,
        );
        $this->normalizers = $normalizers !== [] ? $normalizers : DefaultNormalizers::make();
        $this->documents = $documents;
    }

    public static function make(): self
    {
        return new self();
    }

    public function fetch(string $urlOrPath, string $basePath = ''): string
    {
        $scheme = $this->extractScheme($urlOrPath, $basePath);
        $this->assertAllowedSchemeName($scheme, $urlOrPath);

        if ($this->resolver instanceof SourceFetcherInterface) {
            return $this->resolver->fetch($urlOrPath, $basePath);
        }

        throw SourceFetchException::noFetcherForScheme($scheme);
    }

    public function resolve(SourceDescription $source, string $basePath = ''): SourceDocument
    {
        $span = $this->runtime->tracer->startSpan('arazzo.source.resolve', [
            'arazzo.source.name' => $source->name,
            'arazzo.source.type' => $source->type === null ? 'unknown' : $source->type->value,
        ]);

        try {
            $target = UriReferenceResolver::resolve($source->url, $basePath);
            $seeded = SourceSeedMap::find($this->documents, $source->name, $target);

            if ($seeded instanceof SourceDocument) {
                $span->setAttribute('arazzo.source.seeded', true);
                $span->setStatus(true);

                return $seeded;
            }

            $this->assertAllowedScheme($source, $basePath, $target);

            $document = $this->resolver->resolve($source, $basePath);
            $span->setAttribute('arazzo.source.seeded', false);
            $span->setStatus(true);

            return $document;
        } catch (Throwable $e) {
            $span->recordException($e);
            $span->setStatus(false, $e->getMessage());

            throw $e;
        } finally {
            $span->end();
        }
    }

    public function normalizeSources(ArazzoDocument $document, string $basePath = ''): ResolvedOperationCollection
    {
        return (new SourceOperationsNormalizer($this, $this->policy, $this->runtime->logger))->normalizeSources($document, $basePath);
    }

    public function knownOperations(ArazzoDocument $document, string $basePath = ''): KnownOperations
    {
        return $this->normalizeSources($document, $basePath)->toKnownOperations();
    }

    public function inspectSources(ArazzoDocument $document, string $basePath = ''): SourceInspectionResult
    {
        return (new SourceInspector($this, $this->runtime->logger))->inspect($document, $basePath);
    }

    public function withPolicy(FetchPolicy $policy): static
    {
        $resolver = $this->rebindResolver($this->resolver, $policy, $this->runtime);

        return new self($resolver, $this->normalizers, $this->documents, $policy, $this->runtime);
    }

    public function withLogger(LoggerInterface $logger): static
    {
        $runtime = $this->runtime->withLogger($logger);
        $resolver = $this->rebindResolver($this->resolver, $this->policy, $runtime);

        return new self($resolver, $this->normalizers, $this->documents, $this->policy, $runtime);
    }

    public function withTracer(TracerInterface $tracer): static
    {
        $runtime = $this->runtime->withTracer($tracer);
        $resolver = $this->rebindResolver($this->resolver, $this->policy, $runtime);

        return new self($resolver, $this->normalizers, $this->documents, $this->policy, $runtime);
    }

    public function withHttpClient(ClientInterface $client, ?RequestFactoryInterface $requestFactory = null): static
    {
        $runtime = $this->runtime->withHttpClient($client, $requestFactory);
        $resolver = $this->rebindResolver($this->resolver, $this->policy, $runtime);

        return new self($resolver, $this->normalizers, $this->documents, $this->policy, $runtime);
    }

    public function withFetcher(string $scheme, SourceFetcherInterface $fetcher): static
    {
        $normalizedScheme = strtolower($scheme);
        $runtime = $this->runtime->withCustomFetcherScheme($normalizedScheme);

        $resolver = $this->resolver instanceof DefaultSourceResolver
            ? $this->resolver->withFetcher($normalizedScheme, $fetcher)
            : $this->resolver;

        return new self($resolver, $this->normalizers, $this->documents, $this->policy, $runtime);
    }

    public function withNormalizer(SourceNormalizerInterface $normalizer): static
    {
        $normalizers = $this->normalizers;
        $normalizers[$normalizer->sourceType()->value] = $normalizer;

        return new self($this->resolver, $normalizers, $this->documents, $this->policy, $this->runtime);
    }

    public function withDocument(SourceDocument $document): static
    {
        $documents = $this->documents;
        $documents[$document->name] = $document;

        $resolver = $this->resolver instanceof DefaultSourceResolver
            ? $this->resolver->withDocument($document)
            : $this->resolver;

        return new self($resolver, $this->normalizers, $documents, $this->policy, $this->runtime);
    }

    private function assertAllowedScheme(SourceDescription $source, string $basePath = '', ?string $canonicalTarget = null): void
    {
        $scheme = $this->extractScheme($source->url, $basePath, $source->scheme(), $canonicalTarget);
        $this->assertAllowedSchemeName($scheme, $source->name);
    }

    private function extractScheme(string $urlOrPath, string $basePath = '', ?string $fallbackScheme = null, ?string $canonicalTarget = null): string
    {
        $canonicalTarget ??= UriReferenceResolver::resolve($urlOrPath, $basePath);
        if (str_starts_with($canonicalTarget, 'file://')) {
            return 'file';
        }

        $parsed = parse_url($canonicalTarget, PHP_URL_SCHEME);
        if (is_string($parsed) && strlen($parsed) > 1) {
            return strtolower($parsed);
        }

        if ($fallbackScheme !== null) {
            return $fallbackScheme;
        }

        $rawParsed = parse_url($urlOrPath, PHP_URL_SCHEME);

        return is_string($rawParsed) && strlen($rawParsed) > 1 ? strtolower($rawParsed) : 'file';
    }

    private function assertAllowedSchemeName(string $scheme, string $sourceLabel): void
    {
        if (!$this->policy->allowsScheme($scheme)) {
            $this->runtime->logger->warning('Source scheme disallowed by FetchPolicy.', [
                'source' => $sourceLabel,
                'scheme' => $scheme,
                'allowed_schemes' => $this->policy->allowedSchemes,
            ]);

            throw SourceFetchException::schemeDisallowed($scheme);
        }
    }

    private function rebindResolver(
        SourceResolverInterface $resolver,
        FetchPolicy $policy,
        SourcesRuntimeConfig $runtime,
    ): SourceResolverInterface {
        if (!$resolver instanceof DefaultSourceResolver) {
            return $resolver;
        }

        $resolver = $resolver->withDecodePolicy(DecodePolicy::default()->withMaxBytes($policy->maxBytes));

        if (!$runtime->hasCustomFetcherScheme('http') && !$runtime->hasCustomFetcherScheme('https')) {
            $httpFetcher = DefaultFetchers::httpFetcher($policy, $runtime);
            $resolver = $resolver
                ->withFetcher('http', $httpFetcher)
                ->withFetcher('https', $httpFetcher);
        }

        if (!$runtime->hasCustomFetcherScheme('file')) {
            $resolver = $resolver->withFetcher('file', new LocalFetcher($policy));
        }

        return $resolver;
    }

    public function findNormalizer(SourceType $type): ?SourceNormalizerInterface
    {
        return $this->normalizers[$type->value] ?? null;
    }
}
