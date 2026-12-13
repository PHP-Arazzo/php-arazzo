<?php

declare(strict_types=1);

namespace Alama\Arazzo\Tests\Resolution;

use Alama\Arazzo\Contracts\Spec\Enum\SourceType;
use Alama\Arazzo\Contracts\Spec\SourceDescription;
use Alama\Arazzo\Contracts\Spec\SourceDocument;
use Alama\Arazzo\Document\Parser\DecodePolicy;
use Alama\Arazzo\Document\Parser\YamlPolicy;
use Alama\Arazzo\Sources\Exceptions\SourceFetchException;
use Alama\Arazzo\Sources\Exceptions\SourceParseException;
use Alama\Arazzo\Sources\Exceptions\UnresolvableReferenceException;
use Alama\Arazzo\Sources\Policy\FetchPolicy;
use Alama\Arazzo\Sources\Resolver\DefaultSourceResolver;
use Alama\Arazzo\Sources\Resolver\Fetchers\DefaultFetchers;
use Alama\Arazzo\Sources\Resolver\Fetchers\HttpFetcher;
use Alama\Arazzo\Sources\Resolver\Fetchers\LocalFetcher;
use Alama\Arazzo\Sources\Resolver\Interfaces\SourceFetcher;
use Alama\Arazzo\Sources\Resolver\SourcesRuntimeConfig;
use GuzzleHttp\Client;
use ReflectionProperty;

it('resolves http url using http fetcher and decodes json', function (): void {
    $httpFetcher = new class() implements SourceFetcher
    {
        public bool $called = false;

        public function fetch(string $urlOrPath, string $basePath): string
        {
            $this->called = true;

            return '{"test": "content"}';
        }
    };
    $resolver = new DefaultSourceResolver(['http' => $httpFetcher]);
    $source = new SourceDescription('test', 'http://example.com/api.json', SourceType::Openapi);
    $result = $resolver->resolve($source, '/base');

    expect($result->name)->toBe('test')
        ->and($result->canonicalUri)->toBe('http://example.com/api.json')
        ->and($result->content)->toBe(['test' => 'content'])
        ->and($httpFetcher->called)->toBeTrue();
});

it('routes url with no scheme to file fetcher', function (): void {
    $fileFetcher = new class() implements SourceFetcher
    {
        public bool $called = false;

        public function fetch(string $urlOrPath, string $basePath): string
        {
            $this->called = true;

            return '{"foo": "bar"}';
        }
    };
    $resolver = new DefaultSourceResolver(['file' => $fileFetcher]);
    $source = new SourceDescription('local', './local/api.json', SourceType::Openapi);
    $result = $resolver->resolve($source, '/base');

    expect($fileFetcher->called)->toBeTrue()
        ->and($result->canonicalUri)->toBe('file:///base/local/api.json');
});

it('throws SourceParseException when content is malformed', function (): void {
    $fetcher = new class() implements SourceFetcher
    {
        public function fetch(string $urlOrPath, string $basePath): string
        {
            return '{invalid json}';
        }
    };
    $resolver = new DefaultSourceResolver(['http' => $fetcher]);
    $source = new SourceDescription('test', 'http://example.com/api.json', SourceType::Openapi);

    expect(fn () => $resolver->resolve($source, '/base'))
        ->toThrow(SourceParseException::class);
});

it('throws SourceFetchException for unknown scheme', function (): void {
    $fetcher = new class() implements SourceFetcher
    {
        public function fetch(string $urlOrPath, string $basePath): string
        {
            return '{}';
        }
    };
    $resolver = new DefaultSourceResolver(['http' => $fetcher]);
    $source = new SourceDescription('s3', 's3://my-bucket/api.json', SourceType::Openapi);

    expect(fn () => $resolver->resolve($source, '/base'))
        ->toThrow(SourceFetchException::class, 's3');
});

it('resolves relative URLs with parent directories to canonical URIs', function (): void {
    $fileFetcher = new class() implements SourceFetcher
    {
        public function fetch(string $urlOrPath, string $basePath): string
        {
            return '{"foo": "bar"}';
        }
    };
    $resolver = new DefaultSourceResolver(['file' => $fileFetcher]);
    $source = new SourceDescription('local', '../sibling/api.json', SourceType::Openapi);
    $result = $resolver->resolve($source, '/path/to/base');

    expect($result->canonicalUri)->toBe('file:///path/to/sibling/api.json');
});

it('bounds default remote fetches so an unreachable source cannot hang validation', function (): void {
    $config = DefaultSourceResolver::defaultHttpClient()->getConfig();

    expect($config['connect_timeout'])->toBeFloat()->toBeGreaterThan(0.0)
        ->and($config['timeout'])->toBeFloat()->toBeGreaterThan(0.0);
});

it('applies yaml policy to source documents', function (): void {
    $fetcher = new class() implements SourceFetcher
    {
        public function fetch(string $urlOrPath, string $basePath): string
        {
            return "a: &a [1, 2]\nb: &b [*a, *a]\nc: &c [*b, *b]\nd: [*c, *c]\n";
        }
    };

    $policy = DecodePolicy::default()->withYamlPolicy(
        YamlPolicy::default()->withMaxAliases(5),
    );
    $resolver = new DefaultSourceResolver(['file' => $fetcher], $policy);
    $source = new SourceDescription('openapi', './openapi.yaml', SourceType::Openapi);

    expect(fn () => $resolver->resolve($source, '/base'))
        ->toThrow(SourceParseException::class, 'maxAliases');
});

it('creates resolver with custom fetchers via withFetchers', function (): void {
    $fetcher = new class() implements SourceFetcher
    {
        public function fetch(string $urlOrPath, string $basePath): string
        {
            return '{"ok": true}';
        }
    };
    $resolver = DefaultSourceResolver::withFetchers(['file' => $fetcher]);
    $source = new SourceDescription('local', 'file.json', SourceType::Openapi);
    $result = $resolver->resolve($source, '/base');

    expect($result->content)->toBe(['ok' => true]);
});

it('throws SourceParseException when decoded document is not an array', function (): void {
    $fetcher = new class() implements SourceFetcher
    {
        public function fetch(string $urlOrPath, string $basePath): string
        {
            return '"just a string"';
        }
    };
    $resolver = new DefaultSourceResolver(['file' => $fetcher]);
    $source = new SourceDescription('local', 'file.json', SourceType::Openapi);

    expect(fn () => $resolver->resolve($source, '/base'))
        ->toThrow(SourceParseException::class, 'must be an array');
});

it('registers and retrieves source documents by name', function (): void {
    $resolver = new DefaultSourceResolver([]);
    $doc = new SourceDocument('seeded', SourceType::Openapi, 'memory://seeded', ['openapi' => '3.0.0']);

    expect($resolver->get('seeded'))->toBeNull();

    $resolver->register($doc);

    expect($resolver->get('seeded'))->toBe($doc);
});

it('memoizes resolved documents so fetcher is called only once', function (): void {
    $fetchCount = 0;
    $fetcher = new class($fetchCount) implements SourceFetcher
    {
        public function __construct(public int &$count) {}

        public function fetch(string $urlOrPath, string $basePath): string
        {
            $this->count++;

            return '{"openapi": "3.0.0"}';
        }
    };

    $resolver = new DefaultSourceResolver(['file' => $fetcher]);
    $source = new SourceDescription('memo-api', 'api.json', SourceType::Openapi);

    $doc1 = $resolver->resolve($source, '/base');
    $doc2 = $resolver->resolve($source, '/base');

    expect($doc1)->toBe($doc2)
        ->and($fetchCount)->toBe(1)
        ->and($resolver->get('memo-api'))->toBe($doc1);
});

it('detects circular references during source acquisition', function (): void {
    $resolverRef = null;
    $fetcher = new class($resolverRef) implements SourceFetcher
    {
        public ?DefaultSourceResolver $resolver = null;

        public function __construct(?DefaultSourceResolver &$ref)
        {
            $this->resolver = &$ref;
        }

        public function fetch(string $urlOrPath, string $basePath): string
        {
            // Trigger a resolution of the SAME source to simulate circular dependency
            $this->resolver->resolve(new SourceDescription('circular-api', 'api.json', SourceType::Openapi), $basePath);

            return '{"openapi": "3.0.0"}';
        }
    };

    $resolver = new DefaultSourceResolver(['file' => $fetcher]);
    $resolverRef = $resolver;

    $source = new SourceDescription('circular-api', 'api.json', SourceType::Openapi);

    expect(fn () => $resolver->resolve($source, '/base'))
        ->toThrow(UnresolvableReferenceException::class, "Circular reference detected when resolving source 'circular-api'");
});

it('preserves seeded documents across withFetcher() while clearing fetched cache', function (): void {
    $firstFetcher = new class() implements SourceFetcher
    {
        public function fetch(string $urlOrPath, string $basePath): string
        {
            return '{"source": "first"}';
        }
    };
    $secondFetcher = new class() implements SourceFetcher
    {
        public function fetch(string $urlOrPath, string $basePath): string
        {
            return '{"source": "second"}';
        }
    };

    $seeded = new SourceDocument('seeded', SourceType::Openapi, 'file:///base/seeded.json', ['seeded' => true]);
    $resolver = (new DefaultSourceResolver(['file' => $firstFetcher]))->withDocument($seeded);

    // Fetch a remote/file doc into $cache
    $fetched1 = $resolver->resolve(new SourceDescription('dynamic', 'api.json', SourceType::Openapi), '/base');
    expect($fetched1->content)->toBe(['source' => 'first']);

    // Rebinding fetcher must preserve $seeded and clear $cache
    $rebound = $resolver->withFetcher('file', $secondFetcher);
    $fetched2 = $rebound->resolve(new SourceDescription('dynamic', 'api.json', SourceType::Openapi), '/base');
    $resolvedSeeded = $rebound->resolve(new SourceDescription('seeded', 'seeded.json', SourceType::Openapi), '/base');

    expect($fetched2->content)->toBe(['source' => 'second'])
        ->and($resolvedSeeded)->toBe($seeded)
        ->and($rebound->get('seeded'))->toBe($seeded);
});

it('captures self uri (S1)', function (): void {
    $fetcher = new class() implements SourceFetcher
    {
        public function fetch(string $urlOrPath, string $basePath): string
        {
            return '{"arazzo": "1.1.0", "$self": "https://example.com/doc.arazzo", "info": {"title": "T", "version": "1.0"}}';
        }
    };

    $resolver = new DefaultSourceResolver(['http' => $fetcher]);
    $source = new SourceDescription('doc', 'http://example.com/doc.arazzo', SourceType::Arazzo);
    $result = $resolver->resolve($source, 'http://example.com');

    expect($result->selfUri)->toBe('https://example.com/doc.arazzo')
        ->and($result->canonicalUri)->toBe('http://example.com/doc.arazzo')
        ->and($result->baseUri())->toBe('https://example.com/doc.arazzo');
});

it('resolves by self before location (S2)', function (): void {
    $fetchCount = 0;
    $fetcher = new class($fetchCount) implements SourceFetcher
    {
        public function __construct(public int &$count) {}

        public function fetch(string $urlOrPath, string $basePath): string
        {
            $this->count++;

            return '{"arazzo": "1.1.0"}';
        }
    };

    $indexedDoc = new SourceDocument(
        name: 'cached-copy',
        type: SourceType::Arazzo,
        canonicalUri: 'https://cache.example.com/copy.arazzo',
        content: ['arazzo' => '1.1.0'],
        selfUri: 'https://example.com/doc.arazzo',
    );

    $resolver = (new DefaultSourceResolver(['https' => $fetcher]))->withDocument($indexedDoc);

    // Resolving a different source description whose URL matches the known $self
    $source = new SourceDescription('payments', 'https://example.com/doc.arazzo', SourceType::Arazzo);
    $result = $resolver->resolve($source, 'https://example.com');

    expect($result)->toBe($indexedDoc)
        ->and($fetchCount)->toBe(0);
});

it('falls back to location on identity miss (S3)', function (): void {
    $fetchCount = 0;
    $fetcher = new class($fetchCount) implements SourceFetcher
    {
        public function __construct(public int &$count) {}

        public function fetch(string $urlOrPath, string $basePath): string
        {
            $this->count++;

            return '{"arazzo": "1.1.0", "info": {"title": "Fetched", "version": "1.0"}}';
        }
    };

    $resolver = new DefaultSourceResolver(['https' => $fetcher]);
    $source = new SourceDescription('fresh', 'https://example.com/fresh.arazzo', SourceType::Arazzo);
    $result = $resolver->resolve($source, 'https://example.com');

    expect($fetchCount)->toBe(1)
        ->and($result->name)->toBe('fresh')
        ->and($result->canonicalUri)->toBe('https://example.com/fresh.arazzo');
});

it('resolves relative self against retrieval uri (S5)', function (): void {
    $fetcher = new class() implements SourceFetcher
    {
        public function fetch(string $urlOrPath, string $basePath): string
        {
            return '{"arazzo": "1.1.0", "$self": "./doc.arazzo"}';
        }
    };

    $resolver = new DefaultSourceResolver(['https' => $fetcher]);
    $source = new SourceDescription('rel-self', 'https://example.com/base/workflow.arazzo', SourceType::Arazzo);
    $result = $resolver->resolve($source, 'https://example.com/base/');

    expect($result->selfUri)->toBe('https://example.com/base/doc.arazzo')
        ->and($result->canonicalUri)->toBe('https://example.com/base/workflow.arazzo');
});

it('keeps retrieval base without self (S6)', function (): void {
    $fetcher = new class() implements SourceFetcher
    {
        public function fetch(string $urlOrPath, string $basePath): string
        {
            return '{"openapi": "3.0.0"}';
        }
    };

    $resolver = new DefaultSourceResolver(['file' => $fetcher]);
    $source = new SourceDescription('no-self', './specs/api.json', SourceType::Openapi);
    $result = $resolver->resolve($source, '/workspace');

    expect($result->selfUri)->toBeNull()
        ->and($result->canonicalUri)->toBe('file:///workspace/specs/api.json')
        ->and($result->baseUri())->toBe('file:///workspace/specs/api.json');
});

it('fetches raw content via configured scheme fetcher, memoizes by canonical URI, and rejects unknown schemes', function (): void {
    $calls = 0;
    $fetcher = new class($calls) implements SourceFetcher
    {
        public function __construct(public int &$calls) {}

        public function fetch(string $urlOrPath, string $basePath): string
        {
            $this->calls++;

            return '<definitions name="Billing"/>';
        }
    };

    $resolver = new DefaultSourceResolver(['file' => $fetcher]);

    expect($resolver->fetch('./billing.wsdl', '/workspace'))->toBe('<definitions name="Billing"/>')
        ->and($resolver->fetch('billing.wsdl', '/workspace'))->toBe('<definitions name="Billing"/>')
        ->and($calls)->toBe(1);

    $rebound = $resolver->withFetcher('file', $fetcher);
    expect($rebound->fetch('./billing.wsdl', '/workspace'))->toBe('<definitions name="Billing"/>')
        ->and($calls)->toBe(2);

    expect(fn () => $resolver->fetch('ftp://example.test/billing.wsdl', ''))
        ->toThrow(SourceFetchException::class);
});

it('builds default fetchers with FetchPolicy timeouts and shared HttpFetcher instance', function (): void {
    $defaultConfig = DefaultFetchers::httpClient()->getConfig();
    expect($defaultConfig['connect_timeout'])->toBe(FetchPolicy::DEFAULT_CONNECT_TIMEOUT)
        ->and($defaultConfig['timeout'])->toBe(FetchPolicy::DEFAULT_TIMEOUT);

    $policy = new FetchPolicy(connectTimeout: 1.5, timeout: 12.5, maxBytes: 10_000_000);
    $fetchers = DefaultFetchers::make($policy, new SourcesRuntimeConfig());

    expect($fetchers)->toHaveKeys(['http', 'https', 'file'])
        ->and($fetchers['http'])->toBeInstanceOf(HttpFetcher::class)
        ->and($fetchers['https'])->toBe($fetchers['http'])
        ->and($fetchers['file'])->toBeInstanceOf(LocalFetcher::class);

    $client = (new ReflectionProperty(HttpFetcher::class, 'client'))->getValue($fetchers['http']);
    expect($client)->toBeInstanceOf(Client::class);
    $config = $client->getConfig();
    expect($config['connect_timeout'])->toBe(1.5)
        ->and($config['timeout'])->toBe(12.5);
});

it('does not poison cache across documents sharing source name', function (): void {
    $fetcher = new class() implements SourceFetcher
    {
        public int $calls = 0;

        public function fetch(string $urlOrPath, string $basePath): string
        {
            $this->calls++;
            $title = $urlOrPath === 'https://a.test/spec.json' ? 'A' : 'B';

            return '{"openapi": "3.0.3", "info": {"title": "'.$title.'", "version": "1.0"}, "paths": {}}';
        }
    };

    $resolver = new DefaultSourceResolver(['https' => $fetcher]);

    $docA = $resolver->resolve(new SourceDescription('api', 'https://a.test/spec.json', SourceType::Openapi), '');
    $docB = $resolver->resolve(new SourceDescription('api', 'https://b.test/spec.json', SourceType::Openapi), '');

    expect($docA->content['info']['title'])->toBe('A')
        ->and($docB->content['info']['title'])->toBe('B')
        ->and($fetcher->calls)->toBe(2);
});

it('keys cached documents by resolved target so different bases stay distinct', function (): void {
    $fetcher = new class() implements SourceFetcher
    {
        public int $calls = 0;

        public function fetch(string $urlOrPath, string $basePath): string
        {
            $this->calls++;

            return '{"openapi": "3.0.3"}';
        }
    };

    $resolver = new DefaultSourceResolver(['file' => $fetcher]);

    $first = $resolver->resolve(new SourceDescription('api', 'api.json', SourceType::Openapi), '/base/a');
    $second = $resolver->resolve(new SourceDescription('api', 'api.json', SourceType::Openapi), '/base/b');
    $resolver->resolve(new SourceDescription('api', 'api.json', SourceType::Openapi), '/base/a');

    expect($first->canonicalUri)->toBe('file:///base/a/api.json')
        ->and($second->canonicalUri)->toBe('file:///base/b/api.json')
        ->and($fetcher->calls)->toBe(2);
});

it('fetches one document when the same target is declared under two names', function (): void {
    $fetcher = new class() implements SourceFetcher
    {
        public int $calls = 0;

        public function fetch(string $urlOrPath, string $basePath): string
        {
            $this->calls++;

            return '{"openapi": "3.0.3"}';
        }
    };

    $resolver = new DefaultSourceResolver(['https' => $fetcher]);

    $first = $resolver->resolve(new SourceDescription('billing', 'https://a.test/spec.json', SourceType::Openapi), '');
    $second = $resolver->resolve(new SourceDescription('payments', 'https://a.test/spec.json', SourceType::Openapi), '');

    expect($second)->toBe($first)
        ->and($fetcher->calls)->toBe(1);
});

it('does not report a circular reference for same-name sources at different targets', function (): void {
    $resolverRef = null;
    $fetcher = new class($resolverRef) implements SourceFetcher
    {
        public ?DefaultSourceResolver $resolver = null;

        public function __construct(?DefaultSourceResolver &$ref)
        {
            $this->resolver = &$ref;
        }

        public function fetch(string $urlOrPath, string $basePath): string
        {
            if ($urlOrPath === 'https://a.test/spec.json') {
                $this->resolver->resolve(
                    new SourceDescription('api', 'https://b.test/spec.json', SourceType::Openapi),
                    $basePath,
                );
            }

            return '{"openapi": "3.0.3"}';
        }
    };

    $resolver = new DefaultSourceResolver(['https' => $fetcher]);
    $resolverRef = $resolver;

    $result = $resolver->resolve(new SourceDescription('api', 'https://a.test/spec.json', SourceType::Openapi), '');

    expect($result->canonicalUri)->toBe('https://a.test/spec.json');
});

it('ignores a seeded document whose target disagrees and falls through to fetch', function (): void {
    $fetcher = new class() implements SourceFetcher
    {
        public int $calls = 0;

        public function fetch(string $urlOrPath, string $basePath): string
        {
            $this->calls++;

            return '{"openapi": "3.0.3", "info": {"title": "Fetched", "version": "1.0"}, "paths": {}}';
        }
    };

    $seeded = new SourceDocument('api', SourceType::Openapi, 'https://a.test/spec.json', [
        'openapi' => '3.0.3',
        'info' => ['title' => 'Seeded', 'version' => '1.0'],
        'paths' => [],
    ]);
    $resolver = (new DefaultSourceResolver(['https' => $fetcher]))->withDocument($seeded);

    $fetched = $resolver->resolve(new SourceDescription('api', 'https://b.test/spec.json', SourceType::Openapi), '');
    $matching = $resolver->resolve(new SourceDescription('api', 'https://a.test/spec.json', SourceType::Openapi), '');

    expect($fetched->content['info']['title'])->toBe('Fetched')
        ->and($matching)->toBe($seeded)
        ->and($fetcher->calls)->toBe(1);
});

it('matches a seeded document by its self uri as well as its retrieval uri', function (): void {
    $seeded = new SourceDocument(
        name: 'api',
        type: SourceType::Openapi,
        canonicalUri: 'https://cache.test/spec.json',
        content: ['openapi' => '3.0.3'],
        selfUri: 'https://specs.test/spec.json',
    );
    $resolver = (new DefaultSourceResolver([]))->withDocument($seeded);

    $bySelf = $resolver->resolve(new SourceDescription('api', 'https://specs.test/spec.json', SourceType::Openapi), '');
    $byRetrieval = $resolver->resolve(new SourceDescription('api', 'https://cache.test/spec.json', SourceType::Openapi), '');

    expect($bySelf)->toBe($seeded)
        ->and($byRetrieval)->toBe($seeded);
});

it('does not match a seed through its un-resolved relative canonical uri', function (): void {
    $fetcher = new class() implements SourceFetcher
    {
        public int $calls = 0;

        public function fetch(string $urlOrPath, string $basePath): string
        {
            $this->calls++;

            return '{"openapi":"3.0.3","info":{"title":"Fetched","version":"1.0"},"paths":{}}';
        }
    };

    $seeded = new SourceDocument('api', SourceType::Openapi, 'api.json', [
        'openapi' => '3.0.3',
        'info' => ['title' => 'Seeded', 'version' => '1.0'],
        'paths' => [],
    ]);
    $resolver = (new DefaultSourceResolver(['file' => $fetcher]))->withDocument($seeded);

    $resolved = $resolver->resolve(new SourceDescription('api', 'api.json', SourceType::Openapi), '/base');

    expect($resolved->content['info']['title'])->toBe('Fetched')
        ->and($fetcher->calls)->toBe(1);
});

it('resolves raw WSDL and Protobuf sources without JSON/YAML SourceParseException', function (): void {
    $wsdlXml = (string) file_get_contents(__DIR__.'/../fixtures/calculator.wsdl');
    $protoText = "syntax = \"proto3\";\npackage calc;\nservice Calculator {\n  rpc Add (AddRequest) returns (AddResponse);\n}\n";

    $fetcher = new class($wsdlXml, $protoText) implements SourceFetcher
    {
        public function __construct(
            private readonly string $wsdlXml,
            private readonly string $protoText,
        ) {}

        public function fetch(string $urlOrPath, string $basePath): string
        {
            if (str_contains($urlOrPath, 'wsdl') || str_contains($urlOrPath, 'soap')) {
                return $this->wsdlXml;
            }

            return $this->protoText;
        }
    };

    $resolver = new DefaultSourceResolver(['file' => $fetcher, 'https' => $fetcher]);

    // Explicit types
    $explicitWsdl = $resolver->resolve(new SourceDescription('calc', './calculator.wsdl', SourceType::Wsdl), '/specs');
    $explicitProto = $resolver->resolve(new SourceDescription('rpc', './calculator.proto', SourceType::Protobuf), '/specs');

    expect($explicitWsdl->type)->toBe(SourceType::Wsdl)
        ->and($explicitWsdl->content)->toBe(['raw' => $wsdlXml])
        ->and($explicitProto->type)->toBe(SourceType::Protobuf)
        ->and($explicitProto->content)->toBe(['raw' => $protoText]);

    // Omitted types inferred from extension
    $inferredExtWsdl = $resolver->resolve(new SourceDescription('calc-ext', './other.wsdl', null), '/specs');
    $inferredExtProto = $resolver->resolve(new SourceDescription('rpc-ext', './other.proto', null), '/specs');

    expect($inferredExtWsdl->type)->toBe(SourceType::Wsdl)
        ->and($inferredExtWsdl->content)->toBe(['raw' => $wsdlXml])
        ->and($inferredExtProto->type)->toBe(SourceType::Protobuf)
        ->and($inferredExtProto->content)->toBe(['raw' => $protoText]);

    // Omitted types inferred from raw payload content when URL has no extension
    $inferredContentWsdl = $resolver->resolve(new SourceDescription('soap-url', 'https://api.example.com/soap', null), '');
    $inferredContentProto = $resolver->resolve(new SourceDescription('rpc-url', 'https://api.example.com/schema', null), '');

    expect($inferredContentWsdl->type)->toBe(SourceType::Wsdl)
        ->and($inferredContentWsdl->content)->toBe(['raw' => $wsdlXml])
        ->and($inferredContentProto->type)->toBe(SourceType::Protobuf)
        ->and($inferredContentProto->content)->toBe(['raw' => $protoText]);
});
