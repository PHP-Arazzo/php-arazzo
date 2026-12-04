<?php

declare(strict_types=1);

namespace Alama\Arazzo\Tests;

use Alama\Arazzo\Contracts\Data\KnownOperations;
use Alama\Arazzo\Contracts\Data\ResolvedOperationCollection;
use Alama\Arazzo\Contracts\Interfaces\SourceFetcherInterface;
use Alama\Arazzo\Contracts\Interfaces\SourceNormalizerInterface;
use Alama\Arazzo\Contracts\Interfaces\SourceResolverInterface;
use Alama\Arazzo\Contracts\Observability\NullSpan;
use Alama\Arazzo\Contracts\Observability\NullTracer;
use Alama\Arazzo\Contracts\Observability\SpanInterface;
use Alama\Arazzo\Contracts\Observability\TracerInterface;
use Alama\Arazzo\Contracts\Spec\ArazzoDocument;
use Alama\Arazzo\Contracts\Spec\Components;
use Alama\Arazzo\Contracts\Spec\Enum\SourceType;
use Alama\Arazzo\Contracts\Spec\Info;
use Alama\Arazzo\Contracts\Spec\NormalizedOpenApiOperation;
use Alama\Arazzo\Contracts\Spec\ResolvedOperation;
use Alama\Arazzo\Contracts\Spec\SourceDescription;
use Alama\Arazzo\Contracts\Spec\SourceDocument;
use Alama\Arazzo\Sources\Exceptions\SourceFetchException;
use Alama\Arazzo\Sources\Exceptions\SourceParseException;
use Alama\Arazzo\Sources\Policy\FetchPolicy;
use Alama\Arazzo\Sources\Sources;
use Alama\Arazzo\Sources\SourcesInterface;
use GuzzleHttp\Client;
use GuzzleHttp\Psr7\Response;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Log\AbstractLogger;
use Psr\Log\NullLogger;

it('creates a Sources instance implementing SourcesInterface', function (): void {
    $sources = Sources::create();

    expect($sources)->toBeInstanceOf(SourcesInterface::class)
        ->and($sources)->toBeInstanceOf(Sources::class);
});

it('resolves a local source description into a SourceDocument', function (): void {
    $file = __DIR__.'/fixtures/document/openapi30.yaml';
    $source = new SourceDescription('petstore', $file, SourceType::Openapi);

    $sources = Sources::create();
    $doc = $sources->resolve($source, __DIR__);

    expect($doc)->toBeInstanceOf(SourceDocument::class)
        ->and($doc->name)->toBe('petstore')
        ->and($doc->type)->toBe(SourceType::Openapi)
        ->and($doc->content)->toBeArray()
        ->and($doc->content)->toHaveKey('openapi');
});

it('normalizes sources declared by an ArazzoDocument into a ResolvedOperationCollection', function (): void {
    $file = __DIR__.'/fixtures/document/openapi30.yaml';
    $source = new SourceDescription('petstore', $file, SourceType::Openapi);

    $arazzoDoc = new ArazzoDocument(
        arazzo: '1.0.1',
        info: new Info('Test', null, null, '1.0.0'),
        sourceDescriptions: [$source],
        workflows: [],
        components: new Components([], [], [], []),
        specificationExtensions: [],
    );

    $sources = Sources::create();
    $operations = $sources->normalizeSources($arazzoDoc, __DIR__);

    expect($operations)->toBeInstanceOf(ResolvedOperationCollection::class)
        ->and(count($operations))->toBeGreaterThan(0)
        ->and($operations->has('listPets'))->toBeTrue()
        ->and($operations->has('$sourceDescriptions.petstore.listPets'))->toBeTrue();
});

it('derives KnownOperations suitable for Rule 03 validation', function (): void {
    $file = __DIR__.'/fixtures/document/openapi30.yaml';
    $source = new SourceDescription('petstore', $file, SourceType::Openapi);

    $arazzoDoc = new ArazzoDocument(
        arazzo: '1.0.1',
        info: new Info('Test', null, null, '1.0.0'),
        sourceDescriptions: [$source],
        workflows: [],
        components: new Components([], [], [], []),
        specificationExtensions: [],
    );

    $sources = Sources::create();
    $known = $sources->knownOperations($arazzoDoc, __DIR__);

    expect($known)->toBeInstanceOf(KnownOperations::class)
        ->and($known->has('petstore', 'listPets'))->toBeTrue();
});

it('infers OpenAPI source type from content when type is null and derives KnownOperations', function (): void {
    $file = __DIR__.'/fixtures/document/openapi30.yaml';
    $source = new SourceDescription('petstore', $file, null);

    $arazzoDoc = new ArazzoDocument(
        arazzo: '1.1.0',
        info: new Info('Test', null, null, '1.0.0'),
        sourceDescriptions: [$source],
        workflows: [],
        components: new Components([], [], [], []),
        specificationExtensions: [],
    );

    $sources = Sources::create();
    $known = $sources->knownOperations($arazzoDoc, __DIR__);

    expect($known)->toBeInstanceOf(KnownOperations::class)
        ->and($known->has('petstore', 'listPets'))->toBeTrue()
        ->and($known->has('petstore', '/paths/~1pets/get'))->toBeTrue()
        ->and($known->has('petstore', '#/paths/~1pets/get'))->toBeTrue();
});

it('supports immutable rebinding of HTTP client and fetchers', function (): void {
    $sources = Sources::create();

    $mockClient = new Client();
    $bound = $sources->withHttpClient($mockClient);

    expect($bound)->not->toBe($sources)
        ->and($bound)->toBeInstanceOf(Sources::class);

    $customFetcher = new class() implements SourceFetcherInterface
    {
        public function fetch(string $url, string $basePath): string
        {
            return '{"openapi": "3.0.0", "info": {"title": "custom", "version": "1.0"}, "paths": {}}';
        }
    };

    $withCustom = $bound->withFetcher('custom', $customFetcher);
    expect($withCustom)->not->toBe($bound)
        ->and($withCustom)->toBeInstanceOf(Sources::class);
});

it('supports immutable addition of custom source normalizers', function (): void {
    $sources = Sources::create();

    $customNormalizer = new class() implements SourceNormalizerInterface
    {
        public function sourceType(): SourceType
        {
            return SourceType::Graphql;
        }

        public function normalize(SourceDescription $source, string $rawContent, ?ArazzoDocument $document = null): array
        {
            return [];
        }
    };

    $withNorm = $sources->withNormalizer($customNormalizer);
    expect($withNorm)->not->toBe($sources)
        ->and($withNorm)->toBeInstanceOf(Sources::class)
        ->and($sources->findNormalizer(SourceType::Graphql))->toBeNull()
        ->and($withNorm->findNormalizer(SourceType::Graphql))->toBe($customNormalizer);
});

it('skips unresolvable sources gracefully in normalizeSources per R5', function (): void {
    $source = new SourceDescription('missing', '/path/to/nonexistent/openapi.json', SourceType::Openapi);

    $arazzoDoc = new ArazzoDocument(
        arazzo: '1.0.1',
        info: new Info('Test', null, null, '1.0.0'),
        sourceDescriptions: [$source],
        workflows: [],
        components: new Components([], [], [], []),
        specificationExtensions: [],
    );

    $sources = Sources::create();
    $operations = $sources->normalizeSources($arazzoDoc, __DIR__);

    expect($operations)->toBeInstanceOf(ResolvedOperationCollection::class)
        ->and(count($operations))->toBe(0);
});

it('throws SourceFetchException when resolving an unknown scheme directly', function (): void {
    $source = new SourceDescription('bad', 'unknown://foo.bar', SourceType::Openapi);

    $sources = Sources::create();
    $sources->resolve($source);
})->throws(SourceFetchException::class);

it('immutably seeds in-memory documents via withDocument() and preserves them across withHttpClient()', function (): void {
    $seeded = new SourceDocument('petstore', SourceType::Openapi, 'https://mini.test/openapi.json', [
        'openapi' => '3.0.3',
        'info' => ['title' => 'Mini', 'version' => '1.0'],
        'paths' => [],
    ]);

    $base = Sources::create();
    $withDoc = $base->withDocument($seeded);
    $rebound = $withDoc->withHttpClient(new Client());

    $desc = new SourceDescription('petstore', 'https://mini.test/openapi.json', SourceType::Openapi);

    expect($withDoc)->not->toBe($base)
        ->and($withDoc->resolve($desc))->toBe($seeded)
        ->and($rebound->resolve($desc))->toBe($seeded);
});

it('resolves by identity when seeded document has selfUri (S2)', function (): void {
    $seeded = new SourceDocument(
        name: 'remote-cache',
        type: SourceType::Openapi,
        canonicalUri: 'https://cache.example.com/openapi.json',
        content: [
            'openapi' => '3.0.3',
            'info' => ['title' => 'Identified', 'version' => '1.0'],
            'paths' => [],
        ],
        selfUri: 'https://specs.example.com/canonical-openapi.json',
    );

    $sources = Sources::create()->withDocument($seeded);

    // Source description specifies canonical self URL under different name
    $desc = new SourceDescription('aliased', 'https://specs.example.com/canonical-openapi.json', SourceType::Openapi);

    expect($sources->resolve($desc))->toBe($seeded);
});

it('uses document $self as base URI when normalizing sources (S4)', function (): void {
    $file = __DIR__.'/fixtures/document/openapi30.yaml';
    // Declare relative source
    $source = new SourceDescription('petstore', './openapi30.yaml', SourceType::Openapi);

    $arazzoDoc = new ArazzoDocument(
        arazzo: '1.1.0',
        info: new Info('Test', null, null, '1.0.0'),
        sourceDescriptions: [$source],
        workflows: [],
        components: new Components([], [], [], []),
        specificationExtensions: [],
        self: 'file:///'.ltrim(str_replace('\\', '/', __DIR__), '/').'/fixtures/document/workflow.arazzo.yaml',
    );

    $sources = Sources::create();
    $operations = $sources->normalizeSources($arazzoDoc, '/nonexistent/fallback');

    expect(count($operations))->toBeGreaterThan(0)
        ->and($operations->has('listPets'))->toBeTrue();
});

it('normalizes raw non-JSON/YAML protocol sources via Sources::fetch() and per-instance withNormalizer() without global leakage', function (): void {
    $seenRaw = null;
    $wsdlNormalizer = new class($seenRaw) implements SourceNormalizerInterface
    {
        public function __construct(public ?string &$seenRaw) {}

        public function sourceType(): SourceType
        {
            return SourceType::Wsdl;
        }

        public function normalize(SourceDescription $source, string $rawContent, ?ArazzoDocument $document = null): array
        {
            $this->seenRaw = $rawContent;
            $op = new ResolvedOperation($source, new NormalizedOpenApiOperation('/soap', 'POST'), operationName: 'Add');

            return [
                'Add' => $op,
                '$sourceDescriptions.'.$source->name.'.Add' => $op,
            ];
        }
    };

    $rawXml = '<definitions xmlns="http://schemas.xmlsoap.org/wsdl/" name="Calc"/>';
    $fetcher = new class($rawXml) implements SourceFetcherInterface
    {
        public function __construct(private readonly string $xml) {}

        public function fetch(string $urlOrPath, string $basePath): string
        {
            return $this->xml;
        }
    };

    $source = new SourceDescription('soap', 'https://soap.test/service.wsdl', SourceType::Wsdl);
    $arazzoDoc = new ArazzoDocument(
        arazzo: '1.1.0',
        info: new Info('Test', null, null, '1.0.0'),
        sourceDescriptions: [$source],
        workflows: [],
        components: new Components([], [], [], []),
        specificationExtensions: [],
    );

    $baseSources = Sources::create()->withFetcher('https', $fetcher);
    expect(count($baseSources->normalizeSources($arazzoDoc)))->toBe(0);

    $withWsdl = $baseSources->withNormalizer($wsdlNormalizer);
    $ops = $withWsdl->normalizeSources($arazzoDoc);

    expect($seenRaw)->toBe($rawXml)
        ->and($ops->has('Add'))->toBeTrue()
        ->and($withWsdl->knownOperations($arazzoDoc)->has('soap', 'Add'))->toBeTrue()
        ->and($baseSources->findNormalizer(SourceType::Wsdl))->toBeNull();
});

it('enforces FetchPolicy allowedSchemes, maxBytes, and strictReachability while emitting logs and spans', function (): void {
    $logs = [];
    $logger = new class($logs) extends AbstractLogger
    {
        /** @param list<string> $logs */
        public function __construct(public array &$logs) {}

        public function log($level, string|\Stringable $message, array $context = []): void
        {
            $this->logs[] = (string) $message;
        }
    };

    $spans = [];
    $tracer = new class($spans) implements TracerInterface
    {
        /** @param list<string> $spans */
        public function __construct(public array &$spans) {}

        public function startSpan(string $name, array $attributes = []): SpanInterface
        {
            $this->spans[] = $name;

            return new NullSpan();
        }

        public function injectContext(array &$carrier): void
        {
            $carrier['traceparent'] = '00-0123456789abcdef0123456789abcdef-0123456789abcdef-01';
        }

        public function extractContext(array $carrier): ?array
        {
            return null;
        }
    };

    $capturedTraceparent = null;
    $httpClient = new class($capturedTraceparent) implements ClientInterface
    {
        public function __construct(public ?string &$traceparent) {}

        public function sendRequest(RequestInterface $request): ResponseInterface
        {
            $this->traceparent = $request->getHeaderLine('traceparent');

            return new Response(200, [], '{"openapi":"3.0.3","info":{"title":"T","version":"1"},"paths":{}}');
        }
    };

    $sources = Sources::create()
        ->withLogger($logger)
        ->withTracer($tracer)
        ->withHttpClient($httpClient)
        ->withPolicy(FetchPolicy::default()->withAllowedSchemes(['https']));

    $doc = $sources->resolve(new SourceDescription('remote', 'https://api.example.com/spec.json', SourceType::Openapi));
    expect($doc->name)->toBe('remote')
        ->and($capturedTraceparent)->toBe('00-0123456789abcdef0123456789abcdef-0123456789abcdef-01')
        ->and($spans)->toContain('arazzo.source.resolve')
        ->and($spans)->toContain('arazzo.source.fetch');

    // Disallowed scheme throws SourceFetchException and logs warning
    expect(fn () => $sources->resolve(new SourceDescription('insecure', 'http://api.example.com/spec.json', SourceType::Openapi)))
        ->toThrow(SourceFetchException::class, "Scheme 'http' is disallowed by FetchPolicy");

    // Local file maxBytes enforcement via DecodePolicy synced from FetchPolicy
    $tinyPolicySources = Sources::create()
        ->withLogger($logger)
        ->withPolicy(FetchPolicy::default()->withMaxBytes(10));
    expect(fn () => $tinyPolicySources->resolve(new SourceDescription('petstore', __DIR__.'/fixtures/document/openapi30.yaml', SourceType::Openapi)))
        ->toThrow(SourceParseException::class);

    // strictReachability=true fails normalizeSources instead of skipping
    $arazzoDoc = new ArazzoDocument(
        arazzo: '1.0.1',
        info: new Info('Test', null, null, '1.0.0'),
        sourceDescriptions: [new SourceDescription('missing', '/no/such/spec.yaml', SourceType::Openapi)],
        workflows: [],
        components: new Components([], [], [], []),
        specificationExtensions: [],
    );

    $strictSources = Sources::create()
        ->withLogger($logger)
        ->withPolicy(FetchPolicy::default()->withStrictReachability());

    expect(fn () => $strictSources->normalizeSources($arazzoDoc, __DIR__))
        ->toThrow(SourceFetchException::class);
    expect($logs)->not->toBeEmpty();
});

it('preserves custom http fetcher across subsequent withPolicy/withLogger/withTracer calls and wraps non-SourceResolutionException when strict', function (): void {
    $customCalls = 0;
    $customHttpFetcher = new class($customCalls) implements SourceFetcherInterface
    {
        public function __construct(public int &$calls) {}

        public function fetch(string $url, string $basePath): string
        {
            $this->calls++;

            return '{"openapi":"3.0.0","info":{"title":"Custom","version":"1"},"paths":{}}';
        }
    };

    $sources = Sources::create()
        ->withFetcher('https', $customHttpFetcher)
        ->withPolicy(FetchPolicy::default()->withTimeout(3.0))
        ->withLogger(new NullLogger())
        ->withTracer(new NullTracer());

    $doc = $sources->resolve(new SourceDescription('api', 'https://custom.test/spec.json', SourceType::Openapi));
    expect($customCalls)->toBe(1)
        ->and($doc->content['info']['title'])->toBe('Custom');

    // Non-DefaultSourceResolver custom resolver stays intact on withPolicy() and wraps RuntimeException under strictReachability
    $failingResolver = new class() implements SourceResolverInterface
    {
        public function resolve(SourceDescription $source, string $basePath): SourceDocument
        {
            throw new \RuntimeException('boom');
        }
    };

    $arazzoDoc = new ArazzoDocument(
        arazzo: '1.0.1',
        info: new Info('Test', null, null, '1.0.0'),
        sourceDescriptions: [new SourceDescription('broken', 'https://broken.test/spec.json', SourceType::Openapi)],
        workflows: [],
        components: new Components([], [], [], []),
        specificationExtensions: [],
    );

    $strictCustom = (new Sources($failingResolver))
        ->withPolicy(FetchPolicy::default()->withStrictReachability());

    expect(fn () => $strictCustom->normalizeSources($arazzoDoc))
        ->toThrow(SourceFetchException::class, "Failed to resolve source 'broken': boom");

    // Non-DefaultSourceResolver preserves custom resolver on withFetcher()/withDocument()
    $seededDoc = new SourceDocument('seeded', SourceType::Openapi, 'https://seeded.test/spec.json', ['openapi' => '3.0.0']);
    $withCustomOps = (new Sources($failingResolver))
        ->withFetcher('custom', $customHttpFetcher)
        ->withDocument($seededDoc);
    expect($withCustomOps->resolve(new SourceDescription('seeded', 'https://seeded.test/spec.json', SourceType::Openapi)))
        ->toBe($seededDoc);

    // normalizeSources skips SourceTypes that have no registered normalizer (e.g. Arazzo)
    $arazzoOnly = new ArazzoDocument(
        arazzo: '1.0.1',
        info: new Info('Test', null, null, '1.0.0'),
        sourceDescriptions: [new SourceDescription('sub', 'https://sub.test/arazzo.yaml', SourceType::Arazzo)],
        workflows: [],
        components: new Components([], [], [], []),
        specificationExtensions: [],
    );
    expect(count(Sources::create()->normalizeSources($arazzoOnly)))->toBe(0);
});

it('fetches raw source content relative to basePath and enforces FetchPolicy allowedSchemes', function (): void {
    $sources = Sources::create();
    $raw = $sources->fetch('fixtures/document/openapi30.yaml', __DIR__);

    expect($raw)->toContain('openapi:');

    $offlineOnly = $sources->withPolicy(FetchPolicy::default()->withAllowedSchemes(['file']));

    expect(fn () => $offlineOnly->fetch('https://example.test/service.wsdl'))
        ->toThrow(SourceFetchException::class, "Scheme 'https' is disallowed by FetchPolicy.");

    $nonFetcherResolver = new class() implements SourceResolverInterface
    {
        public function resolve(SourceDescription $source, string $basePath): SourceDocument
        {
            return new SourceDocument($source->name, SourceType::Openapi, $source->url, []);
        }
    };

    expect(fn () => (new Sources($nonFetcherResolver))->fetch('https://example.test/service.wsdl'))
        ->toThrow(SourceFetchException::class);
});
