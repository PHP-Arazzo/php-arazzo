<?php

declare(strict_types=1);

use Alama\Arazzo\Arazzo;
use Alama\Arazzo\Contracts\Attributes\AsProtocolPlugin;
use Alama\Arazzo\Contracts\Clock\SystemClock;
use Alama\Arazzo\Contracts\Composition\ObservabilityContext;
use Alama\Arazzo\Contracts\Composition\ProtocolBindings;
use Alama\Arazzo\Contracts\Composition\ProtocolContext;
use Alama\Arazzo\Contracts\Composition\ProtocolExtensionInterface;
use Alama\Arazzo\Contracts\Composition\TransportContext;
use Alama\Arazzo\Contracts\Discovery\PluginDiscovery;
use Alama\Arazzo\Contracts\Interfaces\DocumentInterface;
use Alama\Arazzo\Contracts\Observability\NullTracer;
use Alama\Arazzo\Contracts\Spec\Enum\SourceType;
use Alama\Arazzo\Contracts\Spec\SourceDescription;
use Alama\Arazzo\Contracts\Spec\SourceDocument;
use Alama\Arazzo\Contracts\Support\Events\Dispatcher\NullEventDispatcher;
use Alama\Arazzo\Protocol\Http\Execution\AsyncApiStepExecutor;
use Alama\Arazzo\Protocol\Http\Execution\HttpStepExecutor;
use Alama\Arazzo\Protocol\Http\Plugins\Protocol\HttpProtocolExtension;
use Alama\Arazzo\Protocol\Http\Policy\HttpPolicy;
use Alama\Arazzo\Protocol\Rpc\Execution\RpcOperationExecutor;
use Alama\Arazzo\Protocol\Rpc\Normalizer\ProtoSourceNormalizer;
use Alama\Arazzo\Protocol\Rpc\Plugins\Protocol\RpcProtocolExtension;
use Alama\Arazzo\Protocol\Soap\Execution\SoapOperationExecutor;
use Alama\Arazzo\Protocol\Soap\Normalizer\WsdlSourceNormalizer;
use Alama\Arazzo\Protocol\Soap\Plugins\Protocol\SoapProtocolExtension;
use Alama\Arazzo\Runner\AsyncRunnerInterface;
use Alama\Arazzo\Runner\RunnerInterface;
use Alama\Arazzo\Sources\Sources;
use Alama\Arazzo\Sources\SourcesInterface;
use GuzzleHttp\Psr7\HttpFactory;
use GuzzleHttp\Psr7\Response;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Log\NullLogger;

it('auto-discovers installed protocol extensions via AsProtocolPlugin', function (): void {
    $classes = PluginDiscovery::classesWith(AsProtocolPlugin::class);

    expect($classes)->toContain(HttpProtocolExtension::class)
        ->and($classes)->toContain(SoapProtocolExtension::class)
        ->and($classes)->toContain(RpcProtocolExtension::class);
});

it('wires all facades, protocols, transport, observability, and policies through Arazzo::create()', function (): void {
    $client = new class() implements ClientInterface
    {
        public ?RequestInterface $lastRequest = null;

        public function sendRequest(RequestInterface $request): ResponseInterface
        {
            $this->lastRequest = $request;

            return new Response(202, ['Content-Type' => 'application/json'], '{}');
        }
    };

    $capturedBindings = null;
    $spyExtension = new class($capturedBindings) implements ProtocolExtensionInterface
    {
        public function __construct(private ?ProtocolBindings &$captured) {}

        public function register(ProtocolContext $context, ProtocolBindings $bindings): ProtocolBindings
        {
            $this->captured = $bindings;

            return $bindings;
        }
    };

    $observability = ObservabilityContext::create()
        ->withLogger(new NullLogger())
        ->withTracer(new NullTracer())
        ->withEventDispatcher(new NullEventDispatcher())
        ->withClock(new SystemClock());

    $base = Arazzo::create();
    $configured = $base
        ->withTransport(TransportContext::fromPsrClient($client, new HttpFactory()))
        ->withObservability($observability)
        ->withProtocolPolicy(HttpPolicy::default()->withStrictValidation(true))
        ->withExtension($spyExtension);

    expect($configured->runner())->toBeInstanceOf(RunnerInterface::class)
        ->and($configured->runner())->toBe($configured->runner())
        ->and($configured->runner())->not->toBe($base->runner())
        ->and($configured->asyncRunner())->toBeInstanceOf(AsyncRunnerInterface::class)
        ->and($configured->document())->toBeInstanceOf(DocumentInterface::class)
        ->and($configured->sources())->toBeInstanceOf(SourcesInterface::class);

    expect($capturedBindings)->toBeInstanceOf(ProtocolBindings::class);
    $executorClasses = array_map(static fn (object $e): string => $e::class, $capturedBindings->executors);
    $normalizerClasses = array_map(static fn (object $n): string => $n::class, $capturedBindings->normalizers);

    expect($executorClasses)->toContain(HttpStepExecutor::class)
        ->and($executorClasses)->toContain(AsyncApiStepExecutor::class)
        ->and($executorClasses)->toContain(SoapOperationExecutor::class)
        ->and($executorClasses)->toContain(RpcOperationExecutor::class)
        ->and($normalizerClasses)->toContain(WsdlSourceNormalizer::class)
        ->and($normalizerClasses)->toContain(ProtoSourceNormalizer::class);

    // Execute an AsyncAPI send workflow through the composed runner to verify end-to-end wiring.
    $doc = $configured->document()->loadFromYaml(<<<'YAML'
        arazzo: "1.1.0"
        info:
          title: AsyncAPI Smoke
          version: "1"
        sourceDescriptions: []
        workflows:
          - workflowId: sendEvent
            steps:
              - stepId: publish
                action: send
                channelPath: https://broker.test/events
                successCriteria:
                  - condition: "$statusCode == 202"
        YAML);

    $result = $configured->runner()->run($doc, 'sendEvent');

    expect($result->isSucceeded())->toBeTrue()
        ->and($client->lastRequest)->not->toBeNull()
        ->and((string) $client->lastRequest?->getUri())->toBe('https://broker.test/events');
});

it('supports custom Sources via Arazzo::withSources() while layering protocol source normalizers', function (): void {
    $seeded = new SourceDocument(
        'seeded',
        SourceType::Openapi,
        'https://seeded.test/openapi.json',
        ['openapi' => '3.0.3', 'info' => ['title' => 'T', 'version' => '1'], 'paths' => []],
    );
    $customSources = Sources::create()->withDocument($seeded);
    $arazzo = Arazzo::create()->withSources($customSources);

    $resolved = $arazzo->sources()->resolve(
        new SourceDescription('seeded', 'https://seeded.test/openapi.json', SourceType::Openapi),
    );

    expect($resolved)->toBe($seeded)
        ->and($arazzo->sources())->toBeInstanceOf(Sources::class)
        ->and($arazzo->sources()->findNormalizer(SourceType::Wsdl))->toBeInstanceOf(WsdlSourceNormalizer::class)
        ->and($arazzo->sources()->findNormalizer(SourceType::Protobuf))->toBeInstanceOf(ProtoSourceNormalizer::class);
});
