<?php

declare(strict_types=1);

use Alama\Arazzo\Contracts\Data\SourceResolutionStatus;
use Alama\Arazzo\Contracts\Interfaces\SourceFetcherInterface;
use Alama\Arazzo\Contracts\Interfaces\SourceNormalizerInterface;
use Alama\Arazzo\Contracts\Observability\SpanInterface;
use Alama\Arazzo\Contracts\Observability\TracerInterface;
use Alama\Arazzo\Contracts\Spec\ArazzoDocument;
use Alama\Arazzo\Contracts\Spec\Enum\SourceType;
use Alama\Arazzo\Contracts\Spec\NormalizedOpenApiOperation;
use Alama\Arazzo\Contracts\Spec\ResolvedOperation;
use Alama\Arazzo\Contracts\Spec\SourceDescription;
use Alama\Arazzo\Contracts\Spec\SourceDocument;
use Alama\Arazzo\Document\Document;
use Alama\Arazzo\Sources\Exceptions\SourceFetchException;
use Alama\Arazzo\Sources\Policy\FetchPolicy;
use Alama\Arazzo\Sources\Sources;
use GuzzleHttp\Psr7\HttpFactory;
use GuzzleHttp\Psr7\Response;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Log\AbstractLogger;

final class SourcesIntegrationHttpClient implements ClientInterface
{
    /** @var array<string, int> */
    public array $hits = [];

    /**
     * @param  array<string, ResponseInterface>  $responses
     */
    public function __construct(private readonly array $responses) {}

    public function sendRequest(RequestInterface $request): ResponseInterface
    {
        $url = (string) $request->getUri();
        $this->hits[$url] = ($this->hits[$url] ?? 0) + 1;

        return $this->responses[$url] ?? new Response(404, [], 'Not Found');
    }
}

final class SourcesRecordingTracer implements TracerInterface
{
    /** @var list<string> */
    public array $spans = [];

    public function startSpan(string $name, array $attributes = []): SpanInterface
    {
        $this->spans[] = $name;

        return new class() implements SpanInterface
        {
            public function setAttribute(string $key, mixed $value): void {}

            public function addEvent(string $name, array $attributes = []): void {}

            public function recordException(Throwable $exception): void {}

            public function setStatus(bool $ok, ?string $description = null): void {}

            public function end(): void {}
        };
    }

    public function injectContext(array &$carrier): void {}

    public function extractContext(array $carrier): ?array
    {
        return null;
    }
}

it('loads, normalizes, memoizes, and inspects file-backed, HTTP-backed, seeded, and custom-normalizer sources end-to-end', function (): void {
    $dir = sys_get_temp_dir().'/arazzo_src_int_'.uniqid();
    mkdir($dir, 0777, true);

    try {
        $openapi31File = $dir.'/orders.openapi.yaml';
        file_put_contents($openapi31File, <<<'YAML'
            openapi: "3.1.0"
            info:
              title: Orders API
              version: "1.0.0"
            servers:
              - url: https://orders.test/v1
            paths:
              /orders/{id}:
                get:
                  operationId: getOrder
                  responses:
                    "200":
                      description: OK
            YAML);

        $customProtoFile = $dir.'/billing.proto';
        file_put_contents($customProtoFile, "service BillingService {\n  rpc Charge (Req) returns (Res);\n}\n");

        $httpOpenApi30 = json_encode([
            'openapi' => '3.0.3',
            'info' => ['title' => 'Users API', 'version' => '1.0.0'],
            'servers' => [['url' => 'https://users.test']],
            'paths' => [
                '/users' => [
                    'post' => [
                        'operationId' => 'createUser',
                        'responses' => ['201' => ['description' => 'Created']],
                    ],
                ],
            ],
        ], JSON_THROW_ON_ERROR);

        $httpClient = new SourcesIntegrationHttpClient([
            'https://users.example.com/openapi.json' => new Response(200, ['Content-Type' => 'application/json'], $httpOpenApi30),
        ]);

        $seededAsync = new SourceDocument(
            name: 'events',
            type: SourceType::Asyncapi,
            canonicalUri: 'https://events.test/asyncapi.json',
            content: [
                'asyncapi' => '3.0.0',
                'info' => ['title' => 'Events', 'version' => '1.0.0'],
                'servers' => ['prod' => ['host' => 'broker.test', 'protocol' => 'https']],
                'channels' => ['orderPaid' => ['address' => 'orders/paid']],
                'operations' => ['sendPaid' => ['action' => 'send', 'channel' => ['$ref' => '#/channels/orderPaid']]],
            ],
        );

        $customProtoNormalizer = new class() implements SourceNormalizerInterface
        {
            public function sourceType(): SourceType
            {
                return SourceType::Protobuf;
            }

            public function normalize(SourceDescription $source, string $rawContent, ?ArazzoDocument $document = null): array
            {
                preg_match_all('/rpc\s+([A-Za-z0-9_]+)/', $rawContent, $m);
                $ops = [];
                foreach ($m[1] as $method) {
                    $resolved = new ResolvedOperation(
                        source: $source,
                        normalized: new NormalizedOpenApiOperation(
                            path: 'BillingService/'.$method,
                            method: 'POST',
                            resolvedServerUrl: 'https://billing.test',
                        ),
                    );
                    $ops['BillingService/'.$method] = $resolved;
                    $ops['$sourceDescriptions.'.$source->name.'.BillingService/'.$method] = $resolved;
                }

                return $ops;
            }
        };

        $tracer = new SourcesRecordingTracer();
        $sources = Sources::make()
            ->withHttpClient($httpClient, new HttpFactory())
            ->withDocument($seededAsync)
            ->withNormalizer($customProtoNormalizer)
            ->withTracer($tracer);

        $arazzoDoc = Document::make()->loadFromYaml(<<<'YAML'
            arazzo: "1.2.0"
            info: { title: Sources Pipeline, version: "1.0" }
            sourceDescriptions:
              - { name: orders, url: ./orders.openapi.yaml, type: openapi }
              - { name: users, url: https://users.example.com/openapi.json, type: openapi }
              - { name: events, url: https://events.test/asyncapi.json, type: asyncapi }
              - { name: billing, url: ./billing.proto, type: protobuf }
            workflows:
              - workflowId: wf
                steps:
                  - { stepId: s1, operationId: "$sourceDescriptions.orders.getOrder" }
                  - { stepId: s2, operationId: "$sourceDescriptions.users.createUser" }
            YAML);

        $inspection = $sources->inspectSources($arazzoDoc, $dir);

        expect($inspection->resolutions->get('orders')?->isOk())->toBeTrue()
            ->and($inspection->resolutions->get('users')?->isOk())->toBeTrue()
            ->and($inspection->resolutions->get('events')?->isOk())->toBeTrue()
            ->and($inspection->resolutions->get('billing')?->isOk())->toBeTrue()
            ->and($inspection->knownOperations->has('orders', 'getOrder'))->toBeTrue()
            ->and($inspection->knownOperations->has('users', 'createUser'))->toBeTrue()
            ->and($inspection->knownOperations->has('billing', 'BillingService/Charge'))->toBeTrue()
            ->and($httpClient->hits['https://users.example.com/openapi.json'] ?? 0)->toBe(1)
            ->and($tracer->spans)->toContain('arazzo.source.resolve');

        // Sibling Sources::make() instance stays isolated from the custom Protobuf normalizer.
        expect(Sources::make()->findNormalizer(SourceType::Protobuf))->toBeNull()
            ->and($sources->findNormalizer(SourceType::Protobuf))->toBe($customProtoNormalizer);
    } finally {
        array_map('unlink', glob($dir.'/*') ?: []);
        @rmdir($dir);
    }
});

it('enforces FetchPolicy limits and reports Unreadable, Unparseable, and TypeMismatch diagnostics accurately', function (): void {
    $dir = sys_get_temp_dir().'/arazzo_src_diag_'.uniqid();
    mkdir($dir, 0777, true);

    try {
        $corruptYaml = $dir.'/corrupt.yaml';
        file_put_contents($corruptYaml, "openapi: [unclosed\n  bad: :");

        $openapiFile = $dir.'/actually-openapi.yaml';
        file_put_contents($openapiFile, "openapi: '3.0.3'\ninfo: { title: A, version: '1' }\npaths: {}\n");

        $warnings = [];
        $logger = new class($warnings) extends AbstractLogger
        {
            /** @param list<string> $warnings */
            public function __construct(private array &$warnings) {}

            public function log($level, Stringable|string $message, array $context = []): void
            {
                if ($level === 'warning') {
                    $this->warnings[] = (string) $message;
                }
            }
        };

        $httpClient = new SourcesIntegrationHttpClient([
            'https://down.example.com/openapi.json' => new Response(503, [], 'Service Unavailable'),
            'https://huge.example.com/openapi.json' => new Response(200, ['Content-Type' => 'application/json'], str_repeat('x', 512)),
        ]);

        // 1. Scheme policy denies disallowed schemes and logs a warning.
        $httpsOnly = Sources::make()
            ->withPolicy(FetchPolicy::default()->withAllowedSchemes(['https']))
            ->withLogger($logger);

        expect(fn () => $httpsOnly->fetch('http://insecure.test/spec.yaml'))
            ->toThrow(SourceFetchException::class);
        expect($warnings)->not->toBeEmpty();

        // 2. Custom scheme fetcher works once allowlisted in FetchPolicy.
        $memFetcher = new class() implements SourceFetcherInterface
        {
            public function fetch(string $urlOrPath, string $basePath = ''): string
            {
                return '{"openapi":"3.0.3","info":{"title":"Mem","version":"1"},"paths":{}}';
            }
        };
        $withMem = Sources::make()
            ->withPolicy(FetchPolicy::default()->withAllowedSchemes(['mem']))
            ->withFetcher('mem', $memFetcher);
        expect($withMem->fetch('mem://spec.json'))->toContain('"Mem"');

        // 3. maxBytes policy rejects oversized HTTP responses.
        $tiny = Sources::make()
            ->withPolicy(FetchPolicy::default()->withMaxBytes(64))
            ->withHttpClient($httpClient, new HttpFactory());
        expect(fn () => $tiny->fetch('https://huge.example.com/openapi.json'))
            ->toThrow(SourceFetchException::class);

        // 4. inspectSources classifies Unreadable, Unparseable, and TypeMismatch cleanly.
        $diagSources = Sources::make()
            ->withHttpClient($httpClient, new HttpFactory())
            ->withLogger($logger);

        $diagDoc = Document::make()->loadFromYaml(<<<'YAML'
            arazzo: "1.1.0"
            info: { title: Diagnostics, version: "1.0" }
            sourceDescriptions:
              - { name: missingFile, url: ./does-not-exist.yaml, type: openapi }
              - { name: httpDown, url: https://down.example.com/openapi.json, type: openapi }
              - { name: brokenYaml, url: ./corrupt.yaml, type: openapi }
              - { name: wrongType, url: ./actually-openapi.yaml, type: asyncapi }
            workflows:
              - workflowId: wf
                steps:
                  - { stepId: s1, operationId: "$sourceDescriptions.missingFile.ping" }
            YAML);

        $inspection = $diagSources->inspectSources($diagDoc, $dir);

        expect($inspection->resolutions->get('missingFile')?->status)->toBe(SourceResolutionStatus::Unreadable)
            ->and($inspection->resolutions->get('httpDown')?->status)->toBe(SourceResolutionStatus::Unreadable)
            ->and($inspection->resolutions->get('brokenYaml')?->status)->toBe(SourceResolutionStatus::Unparseable)
            ->and($inspection->resolutions->get('wrongType')?->status)->toBe(SourceResolutionStatus::TypeMismatch);
    } finally {
        array_map('unlink', glob($dir.'/*') ?: []);
        @rmdir($dir);
    }
});
