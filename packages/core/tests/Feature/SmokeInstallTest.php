<?php

declare(strict_types=1);

use Alama\Arazzo\Arazzo;
use Alama\Arazzo\ArazzoFactory;
use Alama\Arazzo\Contracts\Composition\TransportContext;
use Alama\Arazzo\Contracts\Spec\Enum\SourceType;
use Alama\Arazzo\Contracts\Spec\SourceDocument;
use Alama\Arazzo\Protocol\Http\Plugins\Protocol\HttpProtocolExtension;
use Alama\Arazzo\Protocol\Http\Policy\HttpPolicy;
use Alama\Arazzo\Protocol\Http\Policy\OutboundSafetyPolicy;
use Alama\Arazzo\Protocol\Http\Policy\TransferPolicy;
use Alama\Arazzo\Sources\Sources;
use GuzzleHttp\Psr7\HttpFactory;
use GuzzleHttp\Psr7\Response;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

/**
 * S1 (#513): Installing `php-arazzo/arazzo-core` alone provides every runtime
 * package needed to parse, validate, and execute an HTTP Arazzo workflow via
 * `Arazzo::make()` / `ArazzoFactory` without requiring optional SOAP or RPC
 * protocol packages.
 */
test('it_executes_http_workflow_with_arazzo_core_alone', function (): void {
    $openApiSource = new SourceDocument(
        'petstore',
        SourceType::Openapi,
        'https://198.51.100.10/openapi.json',
        [
            'openapi' => '3.0.3',
            'info' => ['title' => 'Petstore', 'version' => '1.0.0'],
            'servers' => [['url' => 'https://198.51.100.10']],
            'paths' => [
                '/pets/{petId}' => [
                    'get' => [
                        'operationId' => 'getPetById',
                        'parameters' => [
                            ['name' => 'petId', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'string']],
                        ],
                        'responses' => [
                            '200' => ['description' => 'OK'],
                        ],
                    ],
                ],
            ],
        ],
    );

    $workflowYaml = <<<'YAML'
        arazzo: "1.0.1"
        info:
          title: Core Umbrella HTTP Smoke
          version: "1.0.0"
        sourceDescriptions:
          - name: petstore
            url: https://198.51.100.10/openapi.json
            type: openapi
        workflows:
          - workflowId: fetchPet
            inputs:
              type: object
              properties:
                petId:
                  type: string
            steps:
              - stepId: getPet
                operationId: getPetById
                parameters:
                  - name: petId
                    in: path
                    value: "$inputs.petId"
                successCriteria:
                  - condition: "$statusCode == 200"
                outputs:
                  petName: "$response.body#/name"
            outputs:
              petName: "$steps.getPet.outputs.petName"
        YAML;

    $makeClient = static fn (): ClientInterface => new class() implements ClientInterface
    {
        public ?RequestInterface $lastRequest = null;

        public function sendRequest(RequestInterface $request): ResponseInterface
        {
            $this->lastRequest = $request;

            return new Response(
                200,
                ['Content-Type' => 'application/json'],
                json_encode(['id' => '42', 'name' => 'Biscuit'], JSON_THROW_ON_ERROR),
            );
        }
    };

    $httpPolicy = HttpPolicy::default()->withSafety(
        OutboundSafetyPolicy::default()->withTransfer(
            TransferPolicy::default()->withAllowUnsafeClient(true),
        ),
    );

    // 1. Standalone core-only wiring: ONLY HttpProtocolExtension (no SOAP/RPC installed).
    $standaloneClient = $makeClient();
    $standaloneFactory = (new ArazzoFactory(
        transport: TransportContext::fromPsrClient($standaloneClient, new HttpFactory()),
        customSources: Sources::make()->withDocument($openApiSource),
        extensions: [new HttpProtocolExtension()],
    ))->withProtocolPolicy($httpPolicy);

    $document = $standaloneFactory->document()->loadFromYaml($workflowYaml);
    $validation = $standaloneFactory->document()->validate(
        $document,
        $standaloneFactory->sources()->knownOperations($document),
    );

    expect($validation->isValid())->toBeTrue();

    $standaloneResult = $standaloneFactory->runner()->run($document, 'fetchPet', ['petId' => '42']);

    expect($standaloneResult->isSucceeded())->toBeTrue()
        ->and($standaloneResult->outputs)->toBe(['petName' => 'Biscuit'])
        ->and($standaloneClient->lastRequest)->not->toBeNull()
        ->and((string) $standaloneClient->lastRequest?->getUri())->toBe('https://198.51.100.10/pets/42');

    // 2. Standard Arazzo::make() quickstart entry point executes the same HTTP workflow cleanly.
    $facadeClient = $makeClient();
    $facadeFactory = Arazzo::make()
        ->withTransport(TransportContext::fromPsrClient($facadeClient, new HttpFactory()))
        ->withSources(Sources::make()->withDocument($openApiSource))
        ->withProtocolPolicy($httpPolicy);

    $facadeResult = $facadeFactory->runner()->run($document, 'fetchPet', ['petId' => '42']);

    expect($facadeResult->isSucceeded())->toBeTrue()
        ->and($facadeResult->outputs)->toBe(['petName' => 'Biscuit'])
        ->and((string) $facadeClient->lastRequest?->getUri())->toBe('https://198.51.100.10/pets/42');

    // 3. Verify every php-arazzo/* class used in standalone core execution is covered by arazzo-core's require graph.
    $repoRoot = dirname(__DIR__, 4);
    /** @var array{require?: array<string, string>} $coreManifest */
    $coreManifest = json_decode((string) file_get_contents($repoRoot.'/packages/core/composer.json'), true, 512, JSON_THROW_ON_ERROR);
    $coreDirectRequires = array_keys($coreManifest['require'] ?? []);

    $usedRuntimeClasses = [
        Arazzo::class,
        ArazzoFactory::class,
        TransportContext::class,
        Sources::class,
        HttpProtocolExtension::class,
        $standaloneFactory->document()::class,
        $standaloneFactory->expression()::class,
        $standaloneFactory->runner()::class,
    ];

    foreach ($usedRuntimeClasses as $className) {
        $file = str_replace('\\', '/', (string) (new ReflectionClass($className))->getFileName());
        expect(preg_match('#/packages/([^/]+)/#', $file, $matches))->toBe(1);
        $packageSlug = $matches[1];
        $packageManifest = json_decode(
            (string) file_get_contents($repoRoot.'/packages/'.$packageSlug.'/composer.json'),
            true,
            512,
            JSON_THROW_ON_ERROR,
        );
        $ownerPackage = (string) $packageManifest['name'];

        if ($ownerPackage !== 'php-arazzo/arazzo-core') {
            expect($coreDirectRequires)->toContain($ownerPackage);
        }
    }
});

test('it_lists_all_11_packages_in_smoke_install', function (): void {
    $repoRoot = dirname(__DIR__, 4);
    $smoke = (string) file_get_contents($repoRoot.'/scripts/smoke-install.sh');

    $expectedPackages = [
        'php-arazzo/arazzo-core',
        'php-arazzo/arazzo-cli',
        'php-arazzo/arazzo-contracts',
        'php-arazzo/arazzo-document',
        'php-arazzo/arazzo-engine',
        'php-arazzo/arazzo-expression',
        'php-arazzo/arazzo-protocol-http',
        'php-arazzo/arazzo-protocol-rpc',
        'php-arazzo/arazzo-protocol-soap',
        'php-arazzo/arazzo-runner',
        'php-arazzo/arazzo-sources',
    ];

    foreach ($expectedPackages as $packageName) {
        expect(str_contains($smoke, '"'.$packageName.'"'))->toBeTrue(
            "scripts/smoke-install.sh must require $packageName",
        );
    }

    // Every path repository must use "symlink": false so Composer mirrors
    // packages into the temp smoke project and works on clean CI checkouts
    // without $REPO_ROOT/vendor.
    preg_match_all('/"symlink"\s*:\s*(false|true)/', $smoke, $symlinks);
    expect(count($symlinks[0]))->toBe(count($expectedPackages));
    expect(array_unique($symlinks[1]))->toBe(['false']);
});
