<?php

declare(strict_types=1);

namespace Alama\Arazzo\Tests\Sources\Inspection;

use Alama\Arazzo\Contracts\Data\SourceResolutionStatus;
use Alama\Arazzo\Contracts\Interfaces\SourceNormalizerInterface;
use Alama\Arazzo\Contracts\Spec\ArazzoDocument;
use Alama\Arazzo\Contracts\Spec\Components;
use Alama\Arazzo\Contracts\Spec\Enum\SourceType;
use Alama\Arazzo\Contracts\Spec\Info;
use Alama\Arazzo\Contracts\Spec\NormalizedOpenApiOperation;
use Alama\Arazzo\Contracts\Spec\ResolvedOperation;
use Alama\Arazzo\Contracts\Spec\SourceDescription;
use Alama\Arazzo\Sources\Inspection\SourceInspector;
use Alama\Arazzo\Sources\Policy\FetchPolicy;
use Alama\Arazzo\Sources\Sources;
use GuzzleHttp\Psr7\HttpFactory;
use GuzzleHttp\Psr7\Response;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Log\AbstractLogger;
use Psr\Log\NullLogger;

function makeInspectorDocument(array $sources, ?string $self = null): ArazzoDocument
{
    return new ArazzoDocument(
        arazzo: '1.1.0',
        info: new Info('Inspector Test', null, null, '1.0.0'),
        sourceDescriptions: $sources,
        workflows: [],
        components: new Components([], [], [], []),
        specificationExtensions: [],
        self: $self,
    );
}

function makeWsdlNormalizerStub(): SourceNormalizerInterface
{
    return new class() implements SourceNormalizerInterface
    {
        public function sourceType(): SourceType
        {
            return SourceType::Wsdl;
        }

        public function normalize(SourceDescription $source, string $rawContent, ?ArazzoDocument $document = null): array
        {
            if (!str_contains($rawContent, '<definitions')) {
                throw new \RuntimeException('Invalid WSDL document');
            }

            preg_match_all('/<operation\s+name="([^"]+)"/', $rawContent, $matches);
            $operations = [];

            foreach (array_unique($matches[1]) as $opName) {
                $resolved = new ResolvedOperation(
                    source: $source,
                    normalized: new NormalizedOpenApiOperation(
                        path: $opName,
                        method: 'POST',
                        resolvedServerUrl: 'http://localhost:8080/soap',
                    ),
                    operationName: $opName,
                );
                $operations[$opName] = $resolved;
                $operations['$sourceDescriptions.'.$source->name.'.'.$opName] = $resolved;
            }

            return $operations;
        }
    };
}

function makeProtoNormalizerStub(): SourceNormalizerInterface
{
    return new class() implements SourceNormalizerInterface
    {
        public function sourceType(): SourceType
        {
            return SourceType::Protobuf;
        }

        public function normalize(SourceDescription $source, string $rawContent, ?ArazzoDocument $document = null): array
        {
            if (!preg_match('/\bservice\s+([A-Za-z_]\w*)/', $rawContent, $serviceMatch)) {
                throw new \RuntimeException('Invalid proto syntax');
            }

            $service = $serviceMatch[1];
            preg_match_all('/\brpc\s+([A-Za-z_]\w*)\s*\(/', $rawContent, $rpcMatches);
            $operations = [];

            foreach ($rpcMatches[1] as $method) {
                $ref = $service.'/'.$method;
                $resolved = new ResolvedOperation(
                    source: $source,
                    normalized: new NormalizedOpenApiOperation(
                        path: $ref,
                        method: 'POST',
                        resolvedServerUrl: $source->url,
                    ),
                    rpcMethod: $ref,
                );
                $operations[$ref] = $resolved;
                $operations['$sourceDescriptions.'.$source->name.'.'.$ref] = $resolved;
            }

            return $operations;
        }
    };
}

it('inspects and normalizes wsdl and protobuf sources', function (): void {
    $tempDir = sys_get_temp_dir().'/arazzo_inspector_'.uniqid();
    mkdir($tempDir, 0777, true);

    $wsdlFile = $tempDir.'/calculator.wsdl';
    $protoFile = $tempDir.'/greeter.proto';

    copy(__DIR__.'/../fixtures/calculator.wsdl', $wsdlFile);
    file_put_contents($protoFile, <<<'PROTO'
        syntax = "proto3";
        package greeter;
        service Greeter {
          rpc SayHello (HelloRequest) returns (HelloReply);
        }
        PROTO);

    try {
        $doc = makeInspectorDocument([
            new SourceDescription('soapExplicit', './calculator.wsdl', SourceType::Wsdl),
            new SourceDescription('protoExplicit', './greeter.proto', SourceType::Protobuf),
            new SourceDescription('soapOmitted', './calculator.wsdl', null),
            new SourceDescription('protoOmitted', './greeter.proto', null),
        ]);

        $sources = Sources::make()->withPolicy(FetchPolicy::default()->withAllowAbsoluteLocalPaths(true))
            ->withNormalizer(makeWsdlNormalizerStub())
            ->withNormalizer(makeProtoNormalizerStub());

        $inspector = new SourceInspector($sources, new NullLogger());
        $inspection = $inspector->inspect($doc, $tempDir);

        expect($inspection->resolutions->get('soapExplicit')?->status)->toBe(SourceResolutionStatus::Ok)
            ->and($inspection->resolutions->get('soapExplicit')?->detectedType)->toBe(SourceType::Wsdl)
            ->and($inspection->knownOperations->has('soapExplicit', 'Add'))->toBeTrue()
            ->and($inspection->resolutions->get('protoExplicit')?->status)->toBe(SourceResolutionStatus::Ok)
            ->and($inspection->resolutions->get('protoExplicit')?->detectedType)->toBe(SourceType::Protobuf)
            ->and($inspection->knownOperations->has('protoExplicit', 'Greeter/SayHello'))->toBeTrue()
            ->and($inspection->resolutions->get('soapOmitted')?->status)->toBe(SourceResolutionStatus::Ok)
            ->and($inspection->resolutions->get('soapOmitted')?->detectedType)->toBe(SourceType::Wsdl)
            ->and($inspection->knownOperations->has('soapOmitted', 'Add'))->toBeTrue()
            ->and($inspection->resolutions->get('protoOmitted')?->status)->toBe(SourceResolutionStatus::Ok)
            ->and($inspection->resolutions->get('protoOmitted')?->detectedType)->toBe(SourceType::Protobuf)
            ->and($inspection->knownOperations->has('protoOmitted', 'Greeter/SayHello'))->toBeTrue();

        $normalized = $sources->normalizeSources($doc, $tempDir);

        expect($normalized->has('$sourceDescriptions.soapExplicit.Add'))->toBeTrue()
            ->and($normalized->has('$sourceDescriptions.protoExplicit.Greeter/SayHello'))->toBeTrue()
            ->and($normalized->has('$sourceDescriptions.soapOmitted.Add'))->toBeTrue()
            ->and($normalized->has('$sourceDescriptions.protoOmitted.Greeter/SayHello'))->toBeTrue();
    } finally {
        @unlink($wsdlFile);
        @unlink($protoFile);
        @rmdir($tempDir);
    }
});

it('inspects and normalizes extensionless remote WSDL and Protobuf sources with omitted type via RFC 3986 $self', function (): void {
    $wsdlXml = (string) file_get_contents(__DIR__.'/../fixtures/calculator.wsdl');
    $protoText = "syntax = \"proto3\";\nservice Calc { rpc Multiply (Req) returns (Res); }\n";
    $requestedUrls = [];

    $client = new class($wsdlXml, $protoText, $requestedUrls) implements ClientInterface
    {
        /** @param list<string> $requestedUrls */
        public function __construct(
            private readonly string $wsdlXml,
            private readonly string $protoText,
            public array &$requestedUrls,
        ) {}

        public function sendRequest(RequestInterface $request): ResponseInterface
        {
            $url = (string) $request->getUri();
            $this->requestedUrls[] = $url;

            return match ($url) {
                'https://api.example.com/specs/soap-endpoint' => new Response(200, ['Content-Type' => 'text/xml'], $this->wsdlXml),
                'https://api.example.com/rpc-schema' => new Response(200, ['Content-Type' => 'text/plain'], $this->protoText),
                default => new Response(404, [], 'Not Found'),
            };
        }
    };

    $doc = makeInspectorDocument(
        sources: [
            new SourceDescription('remoteSoap', './soap-endpoint', null),
            new SourceDescription('remoteProto', '/rpc-schema', null),
        ],
        self: 'https://api.example.com/specs/arazzo.yaml',
    );

    $sources = Sources::make()->withPolicy(FetchPolicy::default()->withAllowAbsoluteLocalPaths(true))
        ->withHttpClient($client, new HttpFactory())
        ->withNormalizer(makeWsdlNormalizerStub())
        ->withNormalizer(makeProtoNormalizerStub());

    $inspection = (new SourceInspector($sources, new NullLogger()))->inspect($doc);
    $normalized = $sources->normalizeSources($doc);

    expect($inspection->resolutions->get('remoteSoap')?->isOk())->toBeTrue()
        ->and($inspection->resolutions->get('remoteSoap')?->detectedType)->toBe(SourceType::Wsdl)
        ->and($inspection->knownOperations->has('remoteSoap', 'Add'))->toBeTrue()
        ->and($inspection->resolutions->get('remoteProto')?->isOk())->toBeTrue()
        ->and($inspection->resolutions->get('remoteProto')?->detectedType)->toBe(SourceType::Protobuf)
        ->and($inspection->knownOperations->has('remoteProto', 'Calc/Multiply'))->toBeTrue()
        ->and($normalized->has('$sourceDescriptions.remoteSoap.Add'))->toBeTrue()
        ->and($normalized->has('$sourceDescriptions.remoteProto.Calc/Multiply'))->toBeTrue()
        ->and($requestedUrls)->toBe([
            'https://api.example.com/specs/soap-endpoint',
            'https://api.example.com/rpc-schema',
        ]);
});

it('handles missing normalizers, unparseable raw payloads, and structured normalizer failures cleanly', function (): void {
    $tempDir = sys_get_temp_dir().'/arazzo_inspector_edge_'.uniqid();
    mkdir($tempDir, 0777, true);

    $wsdlFile = $tempDir.'/calculator.wsdl';
    $corruptWsdl = $tempDir.'/broken.wsdl';
    $openapiFile = $tempDir.'/api.yaml';

    copy(__DIR__.'/../fixtures/calculator.wsdl', $wsdlFile);
    file_put_contents($corruptWsdl, '<not-wsdl/>');
    file_put_contents($openapiFile, "openapi: '3.0.3'\ninfo: { title: Broken, version: '1.0' }\npaths: {}\n");

    $warnings = [];
    $logger = new class($warnings) extends AbstractLogger
    {
        /** @param list<string> $warnings */
        public function __construct(public array &$warnings) {}

        public function log($level, string|\Stringable $message, array $context = []): void
        {
            if ($level === 'warning') {
                $this->warnings[] = (string) $message;
            }
        }
    };

    $failingOpenApiNormalizer = new class() implements SourceNormalizerInterface
    {
        public function sourceType(): SourceType
        {
            return SourceType::Openapi;
        }

        public function normalize(SourceDescription $source, string $rawContent, ?ArazzoDocument $document = null): array
        {
            throw new \RuntimeException('simulated openapi normalization failure');
        }
    };

    try {
        // 1. Raw source without registered normalizer succeeds as Ok with no operations
        $docNoNorm = makeInspectorDocument([
            new SourceDescription('soap', './calculator.wsdl', null),
        ]);
        $resNoNorm = (new SourceInspector(Sources::make()->withPolicy(FetchPolicy::default()->withAllowAbsoluteLocalPaths(true)), $logger))->inspect($docNoNorm, $tempDir);

        expect($resNoNorm->resolutions->get('soap')?->isOk())->toBeTrue()
            ->and($resNoNorm->resolutions->get('soap')?->detectedType)->toBe(SourceType::Wsdl)
            ->and($resNoNorm->knownOperations->covers('soap'))->toBeFalse();

        // 2. Corrupt raw source with registered normalizer becomes Unparseable, and failing structured normalizer logs warning
        $docMixed = makeInspectorDocument([
            new SourceDescription('brokenSoap', './broken.wsdl', null),
            new SourceDescription('api', './api.yaml', SourceType::Openapi),
            new SourceDescription('arazzo', __DIR__.'/../fixtures/document/valid.yaml', SourceType::Arazzo),
        ]);
        $sources = Sources::make()->withPolicy(FetchPolicy::default()->withAllowAbsoluteLocalPaths(true))
            ->withNormalizer(makeWsdlNormalizerStub())
            ->withNormalizer($failingOpenApiNormalizer);

        $resMixed = (new SourceInspector($sources, $logger))->inspect($docMixed, $tempDir);

        expect($resMixed->resolutions->get('brokenSoap')?->isUnparseable())->toBeTrue()
            ->and($resMixed->resolutions->get('brokenSoap')?->errorMessage)->toContain('Invalid WSDL document')
            ->and($resMixed->resolutions->get('api')?->isOk())->toBeTrue()
            ->and($resMixed->knownOperations->covers('api'))->toBeFalse()
            ->and($resMixed->resolutions->get('arazzo')?->isOk())->toBeTrue()
            ->and($warnings)->toContain('Failed to normalize source operations during inspection.');
    } finally {
        @unlink($wsdlFile);
        @unlink($corruptWsdl);
        @unlink($openapiFile);
        @rmdir($tempDir);
    }
});
