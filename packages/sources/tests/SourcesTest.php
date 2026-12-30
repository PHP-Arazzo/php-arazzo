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
use Alama\Arazzo\Sources\Policy\FetchPolicy;
use Alama\Arazzo\Sources\Resolver\DefaultSourceResolver;
use Alama\Arazzo\Sources\Resolver\Fetchers\HttpFetcher;
use Alama\Arazzo\Sources\Resolver\SourcesRuntimeConfig;
use Alama\Arazzo\Sources\Sources;
use Alama\Arazzo\Sources\SourcesInterface;
use GuzzleHttp\Client;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Log\AbstractLogger;
use Psr\Log\NullLogger;
use ReflectionProperty;

it('creates a Sources instance implementing SourcesInterface', function (): void {
    $sources = Sources::make();

    expect($sources)->toBeInstanceOf(SourcesInterface::class)
        ->and($sources)->toBeInstanceOf(Sources::class);
});

it('resolves a local source description into a SourceDocument', function (): void {
    $file = __DIR__.'/fixtures/document/openapi30.yaml';
    $source = new SourceDescription('petstore', $file, SourceType::Openapi);

    $sources = Sources::make()->withPolicy(FetchPolicy::default()->withAllowAbsoluteLocalPaths(true));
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

    $sources = Sources::make()->withPolicy(FetchPolicy::default()->withAllowAbsoluteLocalPaths(true));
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

    $sources = Sources::make()->withPolicy(FetchPolicy::default()->withAllowAbsoluteLocalPaths(true));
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

    $sources = Sources::make()->withPolicy(FetchPolicy::default()->withAllowAbsoluteLocalPaths(true));
    $known = $sources->knownOperations($arazzoDoc, __DIR__);

    expect($known)->toBeInstanceOf(KnownOperations::class)
        ->and($known->has('petstore', 'listPets'))->toBeTrue()
        ->and($known->has('petstore', '/paths/~1pets/get'))->toBeTrue()
        ->and($known->has('petstore', '#/paths/~1pets/get'))->toBeTrue();
});

it('supports immutable rebinding of HTTP client and fetchers', function (): void {
    $sources = Sources::make();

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
    $sources = Sources::make();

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

    $sources = Sources::make()->withPolicy(FetchPolicy::default()->withAllowAbsoluteLocalPaths(true));
    $operations = $sources->normalizeSources($arazzoDoc, __DIR__);

    expect($operations)->toBeInstanceOf(ResolvedOperationCollection::class)
        ->and(count($operations))->toBe(0);
});

it('throws SourceFetchException when resolving an unknown scheme directly', function (): void {
    $source = new SourceDescription('bad', 'unknown://foo.bar', SourceType::Openapi);

    $sources = Sources::make();
    $sources->resolve($source);
})->throws(SourceFetchException::class);

it('immutably seeds in-memory documents via withDocument() and preserves them across withHttpClient()', function (): void {
    $seeded = new SourceDocument('petstore', SourceType::Openapi, 'https://mini.test/openapi.json', [
        'openapi' => '3.0.3',
        'info' => ['title' => 'Mini', 'version' => '1.0'],
        'paths' => [],
    ]);

    $base = Sources::make();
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

    $sources = Sources::make()->withDocument($seeded);

    // Source description specifies canonical self URL under different name
    $desc = new SourceDescription('aliased', 'https://specs.example.com/canonical-openapi.json', SourceType::Openapi);

    expect($sources->resolve($desc))->toBe($seeded);
});

it('ignores a seeded document whose target disagrees with the source description', function (): void {
    $fetcher = new class() implements SourceFetcherInterface
    {
        public int $calls = 0;

        public function fetch(string $urlOrPath, string $basePath): string
        {
            $this->calls++;

            return '{"openapi":"3.0.3","info":{"title":"Fetched","version":"1.0"},"paths":{}}';
        }
    };

    $seeded = new SourceDocument('api', SourceType::Openapi, 'https://a.test/spec.json', [
        'openapi' => '3.0.3',
        'info' => ['title' => 'Seeded', 'version' => '1.0'],
        'paths' => [],
    ]);

    $sources = Sources::make()->withFetcher('https', $fetcher)->withDocument($seeded);

    $resolved = $sources->resolve(new SourceDescription('api', 'https://b.test/spec.json', SourceType::Openapi));

    expect($resolved->content['info']['title'])->toBe('Fetched')
        ->and($fetcher->calls)->toBe(1);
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

    $sources = Sources::make();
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

    $baseSources = Sources::make()->withFetcher('https', $fetcher);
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

    $sources = Sources::make()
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

    // Local file maxBytes enforcement via LocalFetcher (pre-read), synced from FetchPolicy through rebindResolver
    $tinyPolicySources = Sources::make()
        ->withLogger($logger)
        ->withPolicy(FetchPolicy::default()->withAllowAbsoluteLocalPaths(true)->withMaxBytes(10));
    expect(fn () => $tinyPolicySources->resolve(new SourceDescription('petstore', __DIR__.'/fixtures/document/openapi30.yaml', SourceType::Openapi)))
        ->toThrow(SourceFetchException::class);

    // End-to-end: Sources::withPolicy() rebinds LocalFetcher, enforcing both allowedBaseDirs confinement and maxBytes
    $confinementDir = sys_get_temp_dir().'/arazzo-sources-confinement-'.uniqid('', true);
    mkdir($confinementDir);
    $outsideDir = sys_get_temp_dir().'/arazzo-sources-outside-'.uniqid('', true);
    mkdir($outsideDir);
    try {
        file_put_contents($confinementDir.'/allowed.json', '{"ok": true}');
        file_put_contents($outsideDir.'/secret.json', '{"s": 1}');
        file_put_contents($confinementDir.'/big.txt', str_repeat('x', 100));

        $confinedSources = Sources::make()
            ->withPolicy(FetchPolicy::default()
                ->withAllowedBaseDirs([$confinementDir])
                ->withMaxBytes(10));

        // Confinement: path outside allowed base dirs throws SourceFetchException
        expect(fn () => $confinedSources->fetch('../'.basename($outsideDir).'/secret.json', $confinementDir))
            ->toThrow(SourceFetchException::class);

        // maxBytes: oversized file throws SourceFetchException before reading contents
        expect(fn () => $confinedSources->fetch('big.txt', $confinementDir))
            ->toThrow(SourceFetchException::class);

        // In-root file under maxBytes is returned
        $small = $confinementDir.'/small.txt';
        file_put_contents($small, 'hi');
        expect($confinedSources->fetch('small.txt', $confinementDir))->toBe('hi');
    } finally {
        foreach ([$confinementDir, $outsideDir] as $dir) {
            foreach (glob($dir.'/*') ?: [] as $entry) {
                @unlink($entry);
            }
            @rmdir($dir);
        }
    }

    // strictReachability=true fails normalizeSources instead of skipping
    $arazzoDoc = new ArazzoDocument(
        arazzo: '1.0.1',
        info: new Info('Test', null, null, '1.0.0'),
        sourceDescriptions: [new SourceDescription('missing', '/no/such/spec.yaml', SourceType::Openapi)],
        workflows: [],
        components: new Components([], [], [], []),
        specificationExtensions: [],
    );

    $strictSources = Sources::make()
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

    $sources = Sources::make()
        ->withFetcher('https', $customHttpFetcher)
        ->withPolicy(FetchPolicy::default()->withTimeout(3.0))
        ->withLogger(new NullLogger())
        ->withTracer(new NullTracer());

    $doc = $sources->resolve(new SourceDescription('api', 'https://custom.test/spec.json', SourceType::Openapi));
    expect($customCalls)->toBe(1)
        ->and($doc->content['info']['title'])->toBe('Custom');

    // Custom 'file' fetcher survives subsequent withHttpClient() and withPolicy() rebinds
    $customFileCalls = 0;
    $customFileFetcher = new class($customFileCalls) implements SourceFetcherInterface
    {
        public function __construct(public int &$calls) {}

        public function fetch(string $url, string $basePath): string
        {
            $this->calls++;

            return '{"openapi":"3.0.0","info":{"title":"CustomFile","version":"1"},"paths":{}}';
        }
    };

    $customFileSources = Sources::make()
        ->withFetcher('file', $customFileFetcher)
        ->withHttpClient(new class() implements ClientInterface
        {
            public function sendRequest(RequestInterface $request): ResponseInterface
            {
                return new Response(200, [], '{}');
            }
        })
        ->withPolicy(FetchPolicy::default()->withMaxBytes(128));

    expect($customFileSources->fetch('virtual.json'))->toContain('CustomFile')
        ->and($customFileCalls)->toBe(1);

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
    expect(count(Sources::make()->normalizeSources($arazzoOnly)))->toBe(0);
});

it('fetches raw source content relative to basePath and enforces FetchPolicy allowedSchemes', function (): void {
    $sources = Sources::make();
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

it('honors fetch policy and runtime config in constructor', function (): void {
    $logs = [];
    $spyLogger = new class($logs) extends AbstractLogger
    {
        /** @param list<array{level: string, message: string}> $logs */
        public function __construct(public array &$logs) {}

        public function log($level, string|\Stringable $message, array $context = []): void
        {
            $this->logs[] = ['level' => (string) $level, 'message' => (string) $message];
        }
    };

    $spans = [];
    $spyTracer = new class($spans) implements TracerInterface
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
            $carrier['traceparent'] = '00-aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa-bbbbbbbbbbbbbbbb-01';
        }

        public function extractContext(array $carrier): ?array
        {
            return null;
        }
    };

    $factoryCalls = 0;
    $spyFactory = new class($factoryCalls) implements RequestFactoryInterface
    {
        public function __construct(public int &$calls) {}

        public function createRequest(string $method, $uri): RequestInterface
        {
            $this->calls++;

            return new Request($method, $uri, ['X-Custom-Factory' => 'used']);
        }
    };

    // Payload larger than FetchPolicy::DEFAULT_MAX_BYTES (5 MiB) but under 20 MiB
    $largePayload = '{"openapi":"3.0.3","info":{"title":"Large","version":"1.0","description":"'.str_repeat('a', 6_000_000).'"},"paths":{}}';
    $clientCalls = 0;
    $capturedTraceparent = null;
    $capturedFactoryHeader = null;

    $spyClient = new class($largePayload, $clientCalls, $capturedTraceparent, $capturedFactoryHeader) implements ClientInterface
    {
        public function __construct(
            private readonly string $body,
            public int &$calls,
            public ?string &$traceparent,
            public ?string &$factoryHeader,
        ) {}

        public function sendRequest(RequestInterface $request): ResponseInterface
        {
            $this->calls++;
            $this->traceparent = $request->getHeaderLine('traceparent');
            $this->factoryHeader = $request->getHeaderLine('X-Custom-Factory');

            return new Response(200, ['Content-Type' => 'application/json'], $this->body);
        }
    };

    $sources = new Sources(
        policy: new FetchPolicy(connectTimeout: 1.0, timeout: 10.0, maxBytes: 20_000_000),
        runtime: new SourcesRuntimeConfig(
            logger: $spyLogger,
            tracer: $spyTracer,
            httpClient: $spyClient,
            requestFactory: $spyFactory,
        ),
    );

    $doc = $sources->resolve(new SourceDescription('large-api', 'https://api.example.com/large.json', SourceType::Openapi));

    expect($doc->name)->toBe('large-api')
        ->and($doc->content['info']['title'])->toBe('Large')
        ->and($clientCalls)->toBe(1)
        ->and($factoryCalls)->toBe(1)
        ->and($capturedFactoryHeader)->toBe('used')
        ->and($capturedTraceparent)->toBe('00-aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa-bbbbbbbbbbbbbbbb-01')
        ->and($spans)->toContain('arazzo.source.resolve')
        ->and($spans)->toContain('arazzo.source.fetch')
        ->and(array_column($logs, 'message'))->toContain('Fetched remote source.');

    // Custom smaller maxBytes, allowedSchemes, and strictReachability also take effect via constructor
    $smallLogs = [];
    $smallLogger = new class($smallLogs) extends AbstractLogger
    {
        /** @param list<string> $logs */
        public function __construct(public array &$logs) {}

        public function log($level, string|\Stringable $message, array $context = []): void
        {
            $this->logs[] = (string) $message;
        }
    };
    $oversizedClient = new class() implements ClientInterface
    {
        public function sendRequest(RequestInterface $request): ResponseInterface
        {
            return new Response(200, [], '{"openapi":"3.0.3","info":{"title":"TooBig","version":"1.0","description":"'.str_repeat('b', 256).'"},"paths":{}}');
        }
    };

    $strictTiny = new Sources(
        policy: new FetchPolicy(
            connectTimeout: 1.0,
            timeout: 10.0,
            maxBytes: 128,
            allowedSchemes: ['https'],
            strictReachability: true,
        ),
        runtime: new SourcesRuntimeConfig(
            logger: $smallLogger,
            httpClient: $oversizedClient,
        ),
    );

    expect(fn () => $strictTiny->resolve(new SourceDescription('too-big', 'https://api.example.com/big.json', SourceType::Openapi)))
        ->toThrow(SourceFetchException::class, 'exceeded maximum size of 128 bytes')
        ->and($smallLogs)->toContain('HTTP source response exceeded FetchPolicy::maxBytes.');

    expect(fn () => $strictTiny->resolve(new SourceDescription('insecure', 'http://api.example.com/spec.json', SourceType::Openapi)))
        ->toThrow(SourceFetchException::class, "Scheme 'http' is disallowed by FetchPolicy");

    $strictDoc = new ArazzoDocument(
        arazzo: '1.1.0',
        info: new Info('Strict', null, null, '1.0.0'),
        sourceDescriptions: [new SourceDescription('too-big', 'https://api.example.com/big.json', SourceType::Openapi)],
        workflows: [],
        components: new Components([], [], [], []),
        specificationExtensions: [],
    );

    expect(fn () => $strictTiny->normalizeSources($strictDoc))
        ->toThrow(SourceFetchException::class, 'exceeded maximum size of 128 bytes');
});

it('produces identical runtime wiring between constructor injection and fluent with* builders (C1)', function (): void {
    $policy = new FetchPolicy(
        connectTimeout: 1.0,
        timeout: 10.0,
        maxBytes: 20_000_000,
        allowedSchemes: ['https'],
    );
    $payload = '{"openapi":"3.0.3","info":{"title":"Parity","version":"1.0","description":"'.str_repeat('p', 5_500_000).'"},"paths":{}}';

    $makeRecorder = static function (string $body): array {
        $logs = [];
        $spans = [];
        $requests = [];

        $logger = new class($logs) extends AbstractLogger
        {
            /** @param list<string> $logs */
            public function __construct(public array &$logs) {}

            public function log($level, string|\Stringable $message, array $context = []): void
            {
                $this->logs[] = (string) $message;
            }
        };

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
                $carrier['traceparent'] = '00-11111111111111111111111111111111-2222222222222222-01';
            }

            public function extractContext(array $carrier): ?array
            {
                return null;
            }
        };

        $factory = new class() implements RequestFactoryInterface
        {
            public function createRequest(string $method, $uri): RequestInterface
            {
                return new Request($method, $uri, ['X-Parity' => 'yes']);
            }
        };

        $client = new class($body, $requests) implements ClientInterface
        {
            /** @param list<array{uri: string, traceparent: string, parity: string}> $requests */
            public function __construct(private readonly string $body, public array &$requests) {}

            public function sendRequest(RequestInterface $request): ResponseInterface
            {
                $this->requests[] = [
                    'uri' => (string) $request->getUri(),
                    'traceparent' => $request->getHeaderLine('traceparent'),
                    'parity' => $request->getHeaderLine('X-Parity'),
                ];

                return new Response(200, ['Content-Type' => 'application/json'], $this->body);
            }
        };

        return [
            'logger' => $logger,
            'tracer' => $tracer,
            'factory' => $factory,
            'client' => $client,
            'logs' => &$logs,
            'spans' => &$spans,
            'requests' => &$requests,
        ];
    };

    $ctorRec = $makeRecorder($payload);
    $fluentRec = $makeRecorder($payload);

    $ctorSources = new Sources(
        policy: $policy,
        runtime: new SourcesRuntimeConfig(
            logger: $ctorRec['logger'],
            tracer: $ctorRec['tracer'],
            httpClient: $ctorRec['client'],
            requestFactory: $ctorRec['factory'],
        ),
    );

    $fluentSources = Sources::make()
        ->withPolicy($policy)
        ->withLogger($fluentRec['logger'])
        ->withTracer($fluentRec['tracer'])
        ->withHttpClient($fluentRec['client'], $fluentRec['factory']);

    $source = new SourceDescription('parity', 'https://parity.example.com/openapi.json', SourceType::Openapi);
    $ctorDoc = $ctorSources->resolve($source);
    $fluentDoc = $fluentSources->resolve($source);

    expect($ctorDoc->name)->toBe($fluentDoc->name)
        ->and($ctorDoc->canonicalUri)->toBe($fluentDoc->canonicalUri)
        ->and($ctorDoc->content['info']['title'])->toBe($fluentDoc->content['info']['title'])
        ->and($ctorRec['requests'])->toBe($fluentRec['requests'])
        ->and($ctorRec['spans'])->toBe($fluentRec['spans'])
        ->and($ctorRec['logs'])->toBe($fluentRec['logs']);

    // Default Guzzle client timeouts also match identically when no custom httpClient is provided
    $ctorDefaultClient = new Sources(policy: new FetchPolicy(connectTimeout: 1.0, timeout: 10.0));
    $fluentDefaultClient = Sources::make()->withPolicy(new FetchPolicy(connectTimeout: 1.0, timeout: 10.0));

    $extractHttpConfigs = static function (Sources $sources): array {
        $resolver = (new ReflectionProperty(Sources::class, 'resolver'))->getValue($sources);
        expect($resolver)->toBeInstanceOf(DefaultSourceResolver::class);
        $fetchers = (new ReflectionProperty(DefaultSourceResolver::class, 'fetchers'))->getValue($resolver);
        expect($fetchers['http'])->toBeInstanceOf(HttpFetcher::class)
            ->and($fetchers['https'])->toBe($fetchers['http']);
        $client = (new ReflectionProperty(HttpFetcher::class, 'client'))->getValue($fetchers['http']);
        expect($client)->toBeInstanceOf(Client::class);

        return $client->getConfig();
    };

    $ctorConfig = $extractHttpConfigs($ctorDefaultClient);
    $fluentConfig = $extractHttpConfigs($fluentDefaultClient);

    expect($ctorConfig['connect_timeout'])->toBe(1.0)
        ->and($ctorConfig['timeout'])->toBe(10.0)
        ->and($fluentConfig['connect_timeout'])->toBe(1.0)
        ->and($fluentConfig['timeout'])->toBe(10.0);
});

it('preserves explicit resolver, seeds constructor documents for $self lookup, and resets stale customHttpFetcher when resolver is null', function (): void {
    // 1. Explicit resolver is never overwritten by constructor policy/runtime
    $clientCalled = false;
    $spyClient = new class($clientCalled) implements ClientInterface
    {
        public function __construct(public bool &$called) {}

        public function sendRequest(RequestInterface $request): ResponseInterface
        {
            $this->called = true;

            return new Response(200, [], '{"openapi":"3.0.3","info":{"title":"Spy","version":"1"},"paths":{}}');
        }
    };

    $explicitOffline = new Sources(
        resolver: new DefaultSourceResolver([]),
        policy: new FetchPolicy(maxBytes: 20_000_000),
        runtime: new SourcesRuntimeConfig(httpClient: $spyClient),
    );

    expect(fn () => $explicitOffline->resolve(new SourceDescription('remote', 'https://example.test/api.json', SourceType::Openapi)))
        ->toThrow(SourceFetchException::class, "No fetcher configured for scheme 'https'.")
        ->and($clientCalled)->toBeFalse();

    // 2. Constructor-seeded documents support $self URI identity lookup identically to withDocument()
    $seeded = new SourceDocument(
        name: 'remote-cache',
        type: SourceType::Openapi,
        canonicalUri: 'https://cache.example.com/openapi.json',
        content: ['openapi' => '3.0.3', 'info' => ['title' => 'Seeded', 'version' => '1.0'], 'paths' => []],
        selfUri: 'https://specs.example.com/canonical-openapi.json',
    );
    $seededSources = new Sources(documents: [$seeded->name => $seeded]);
    $aliased = new SourceDescription('aliased', 'https://specs.example.com/canonical-openapi.json', SourceType::Openapi);

    expect($seededSources->resolve($aliased))->toBe($seeded);

    // 3. Stale customHttpFetcher: true on constructor runtime when resolver is null still wires default HttpFetcher and allows subsequent withPolicy() rebinding
    $responseBody = '{"openapi":"3.0.3","info":{"title":"Rebindable","version":"1.0","description":"'.str_repeat('r', 200).'"},"paths":{}}';
    $rebindClient = new class($responseBody) implements ClientInterface
    {
        public function __construct(private readonly string $body) {}

        public function sendRequest(RequestInterface $request): ResponseInterface
        {
            return new Response(200, [], $this->body);
        }
    };

    $staleFlagSources = new Sources(
        policy: new FetchPolicy(maxBytes: 20_000_000),
        runtime: new SourcesRuntimeConfig(httpClient: $rebindClient, customFetcherSchemes: ['http', 'https']),
    );

    $resolved = $staleFlagSources->resolve(new SourceDescription('rebindable', 'https://rebind.example.com/api.json', SourceType::Openapi));
    expect($resolved->content['info']['title'])->toBe('Rebindable');

    $tightened = $staleFlagSources->withPolicy(new FetchPolicy(maxBytes: 64));
    expect(fn () => $tightened->resolve(new SourceDescription('rebindable-2', 'https://rebind.example.com/api2.json', SourceType::Openapi)))
        ->toThrow(SourceFetchException::class, 'exceeded maximum size of 64 bytes');
});
