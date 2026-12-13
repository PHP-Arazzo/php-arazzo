<?php

declare(strict_types=1);

namespace Alama\Arazzo\Tests\Protocol\Http\Resolver;

use Alama\Arazzo\Contracts\Interfaces\SourceResolverInterface;
use Alama\Arazzo\Contracts\Spec\Enum\SourceType;
use Alama\Arazzo\Contracts\Spec\SourceDescription;
use Alama\Arazzo\Contracts\Spec\SourceDocument;
use Alama\Arazzo\Protocol\Http\Exceptions\OpenApiResolutionException;
use Alama\Arazzo\Protocol\Http\Resolver\InternalOnlyReferenceContext;
use Alama\Arazzo\Protocol\Http\Resolver\OpenApiDocumentLoader;
use cebe\openapi\spec\OpenApi;
use cebe\openapi\spec\Parameter;
use cebe\openapi\spec\Response;
use cebe\openapi\spec\Schema;

/**
 * @param  array<string, array<string, mixed>>  $documents
 */
function loaderSourceResolver(array $documents): SourceResolverInterface
{
    return new class($documents) implements SourceResolverInterface
    {
        public int $calls = 0;

        /**
         * @param  array<string, array<string, mixed>>  $documents
         */
        public function __construct(private readonly array $documents) {}

        public function resolve(SourceDescription $source, string $basePath): SourceDocument
        {
            $this->calls++;

            return new SourceDocument(
                name: $source->name,
                type: $source->type,
                canonicalUri: $source->url,
                content: $this->documents[$source->url],
            );
        }
    };
}

/**
 * @return array<string, mixed>
 */
function loaderSpec(string $title, string $path, string $operationId): array
{
    return [
        'openapi' => '3.0.3',
        'info' => ['title' => $title, 'version' => '1.0'],
        'paths' => [
            $path => [
                'get' => [
                    'operationId' => $operationId,
                    'responses' => ['200' => ['description' => 'OK']],
                ],
            ],
        ],
    ];
}

it('caches by canonical uri not source alias name', function (): void {
    $sourceResolver = loaderSourceResolver([
        'https://a.test/openapi.json' => loaderSpec('A', '/a', 'opA'),
        'https://b.test/openapi.json' => loaderSpec('B', '/b', 'opB'),
    ]);
    $loader = new OpenApiDocumentLoader($sourceResolver);

    $first = $loader->load(new SourceDescription('api', 'https://a.test/openapi.json', SourceType::Openapi), '');
    $second = $loader->load(new SourceDescription('api', 'https://b.test/openapi.json', SourceType::Openapi), '');

    expect($first?->info->title)->toBe('A')
        ->and($second?->info->title)->toBe('B')
        ->and($second?->paths->getPath('/a'))->toBeNull()
        ->and($sourceResolver->calls)->toBe(2);
});

it('keys empty canonical uris by content hash', function (): void {
    $firstDoc = new class() implements SourceResolverInterface
    {
        public function resolve(SourceDescription $source, string $basePath): SourceDocument
        {
            return new SourceDocument(
                name: $source->name,
                type: SourceType::Openapi,
                canonicalUri: '',
                content: $source->url === 'memory://a'
                    ? loaderSpec('A', '/a', 'opA')
                    : loaderSpec('B', '/b', 'opB'),
            );
        }
    };
    $loader = new OpenApiDocumentLoader($firstDoc);

    $first = $loader->load(new SourceDescription('api', 'memory://a', SourceType::Openapi), '');
    $second = $loader->load(new SourceDescription('api', 'memory://b', SourceType::Openapi), '');

    expect($first?->info->title)->toBe('A')
        ->and($second?->info->title)->toBe('B');
});

it('reuses the parsed document for a repeated canonical uri', function (): void {
    $sourceResolver = loaderSourceResolver([
        'https://a.test/openapi.json' => loaderSpec('A', '/a', 'opA'),
    ]);
    $loader = new OpenApiDocumentLoader($sourceResolver);

    $first = $loader->load(new SourceDescription('api', 'https://a.test/openapi.json', SourceType::Openapi), '');
    $second = $loader->load(new SourceDescription('api', 'https://a.test/openapi.json', SourceType::Openapi), '');

    expect($second)->toBe($first)
        ->and($sourceResolver->calls)->toBe(2);
});

it('does not cache a failed parse under the canonical uri', function (): void {
    $sourceResolver = new class() implements SourceResolverInterface
    {
        public int $calls = 0;

        public function resolve(SourceDescription $source, string $basePath): SourceDocument
        {
            $this->calls++;

            return new SourceDocument(
                name: $source->name,
                type: SourceType::Openapi,
                canonicalUri: $source->url,
                content: $this->calls === 1
                    ? ['openapi' => '3.0.3', 'paths' => 'not-an-object']
                    : loaderSpec('Recovered', '/recovered', 'opRecovered'),
            );
        }
    };
    $loader = new OpenApiDocumentLoader($sourceResolver);
    $source = new SourceDescription('api', 'https://a.test/openapi.json', SourceType::Openapi);

    $failed = $loader->load($source, '');
    $recovered = $loader->load($source, '');

    expect($failed)->toBeNull()
        ->and($recovered?->info->title)->toBe('Recovered');
});

test('it_blocks_unguarded_external_ref_fetching', function (): void {
    $secretFile = tempnam(sys_get_temp_dir(), 'openapi_ssrf_').'.json';
    file_put_contents($secretFile, json_encode([
        'type' => 'string',
        'description' => 'LEAKED_LOCAL_SECRET',
    ], JSON_THROW_ON_ERROR));

    $fileUri = 'file:///'.ltrim(str_replace('\\', '/', $secretFile), '/');

    $streamWrapperClass = new class()
    {
        public static int $openCalls = 0;

        /** @var resource|null */
        public $context;

        public function stream_open(string $path, string $mode, int $options, ?string &$openedPath): bool
        {
            self::$openCalls++;

            return false;
        }
    };
    $wrapperClassName = $streamWrapperClass::class;
    $wrapperClassName::$openCalls = 0;
    stream_wrapper_register('ssrfspy', $wrapperClassName);

    $specWithSchemaRef = static fn (string $ref): array => [
        'openapi' => '3.0.3',
        'info' => ['title' => 'T', 'version' => '1'],
        'paths' => [
            '/x' => [
                'get' => [
                    'responses' => [
                        '200' => [
                            'description' => 'ok',
                            'content' => [
                                'application/json' => [
                                    'schema' => ['$ref' => $ref],
                                ],
                            ],
                        ],
                    ],
                ],
            ],
        ],
    ];

    try {
        // Real existing local file URI must fail with domain exception instead of calling file_get_contents().
        $fileLoader = new OpenApiDocumentLoader(loaderSourceResolver([
            'https://api.test/file-ref.json' => $specWithSchemaRef($fileUri),
        ]));
        expect(fn () => $fileLoader->load(
            new SourceDescription('api', 'https://api.test/file-ref.json', SourceType::Openapi),
            '',
        ))->toThrow(OpenApiResolutionException::class, 'External OpenAPI $ref');

        $blockedRefs = [
            'ssrfspy://169.254.169.254/latest/meta-data/',
            'file:///etc/passwd',
            'http://169.254.169.254/latest/meta-data/',
            'https://evil.example/schema.json',
            'phar:///tmp/exploit.phar/schema.json',
            './sibling.json#/components/schemas/Leak',
            '/etc/passwd',
        ];

        foreach ($blockedRefs as $index => $externalRef) {
            $uri = "https://api.test/ext-{$index}.json";
            $loader = new OpenApiDocumentLoader(loaderSourceResolver([
                $uri => $specWithSchemaRef($externalRef),
            ]));

            $thrown = null;
            try {
                $loader->load(new SourceDescription('api', $uri, SourceType::Openapi), '');
            } catch (OpenApiResolutionException $e) {
                $thrown = $e;
            }

            expect($thrown)->toBeInstanceOf(OpenApiResolutionException::class)
                ->and($thrown?->codeId)->toBe('http.external_ref_blocked');
        }

        // External $ref via PathItem and via transitive internal component ref must also be blocked.
        $pathItemLoader = new OpenApiDocumentLoader(loaderSourceResolver([
            'https://api.test/path-ref.json' => [
                'openapi' => '3.0.3',
                'info' => ['title' => 'T', 'version' => '1'],
                'paths' => [
                    '/ext' => ['$ref' => 'http://169.254.169.254/latest/meta-data/'],
                ],
            ],
        ]));
        expect(fn () => $pathItemLoader->load(
            new SourceDescription('api', 'https://api.test/path-ref.json', SourceType::Openapi),
            '',
        ))->toThrow(OpenApiResolutionException::class);

        $transitiveLoader = new OpenApiDocumentLoader(loaderSourceResolver([
            'https://api.test/transitive-ref.json' => [
                'openapi' => '3.0.3',
                'info' => ['title' => 'T', 'version' => '1'],
                'paths' => [
                    '/x' => [
                        'get' => [
                            'responses' => [
                                '200' => [
                                    'description' => 'ok',
                                    'content' => [
                                        'application/json' => [
                                            'schema' => ['$ref' => '#/components/schemas/Indirect'],
                                        ],
                                    ],
                                ],
                            ],
                        ],
                    ],
                ],
                'components' => [
                    'schemas' => [
                        'Indirect' => ['$ref' => 'http://169.254.169.254/latest/meta-data/'],
                    ],
                ],
            ],
        ]));
        expect(fn () => $transitiveLoader->load(
            new SourceDescription('api', 'https://api.test/transitive-ref.json', SourceType::Openapi),
            '',
        ))->toThrow(OpenApiResolutionException::class);

        expect($wrapperClassName::$openCalls)->toBe(0);
    } finally {
        stream_wrapper_unregister('ssrfspy');
        @unlink($secretFile);
    }
});

test('it_resolves_internal_openapi_references', function (): void {
    $spec = [
        'openapi' => '3.0.3',
        'info' => ['title' => 'Petstore', 'version' => '1.0'],
        'paths' => [
            '/pets/{petId}' => [
                'get' => [
                    'operationId' => 'getPet',
                    'parameters' => [
                        ['$ref' => '#/components/parameters/PetId'],
                    ],
                    'responses' => [
                        '200' => ['$ref' => '#/components/responses/PetResponse'],
                    ],
                ],
            ],
        ],
        'components' => [
            'parameters' => [
                'PetId' => [
                    'name' => 'petId',
                    'in' => 'path',
                    'required' => true,
                    'schema' => ['type' => 'string'],
                ],
            ],
            'responses' => [
                'PetResponse' => [
                    'description' => 'Pet found',
                    'content' => [
                        'application/json' => [
                            'schema' => ['$ref' => '#/components/schemas/PetAlias'],
                        ],
                    ],
                ],
            ],
            'schemas' => [
                'PetAlias' => ['$ref' => '#/components/schemas/Pet'],
                'Pet' => [
                    'type' => 'object',
                    'required' => ['id', 'name'],
                    'properties' => [
                        'id' => ['type' => 'integer'],
                        'name' => ['type' => 'string'],
                    ],
                ],
                'TreeNode' => [
                    'type' => 'object',
                    'properties' => [
                        'label' => ['type' => 'string'],
                        'next' => ['$ref' => '#/components/schemas/TreeNode'],
                    ],
                ],
            ],
        ],
    ];

    $loader = new OpenApiDocumentLoader(loaderSourceResolver([
        'https://api.test/petstore.json' => $spec,
    ]));

    $openApi = $loader->load(new SourceDescription('petstore', 'https://api.test/petstore.json', SourceType::Openapi), '');

    expect($openApi)->toBeInstanceOf(OpenApi::class);

    $operation = $openApi?->paths->getPath('/pets/{petId}')?->get;
    $parameter = $operation?->parameters[0] ?? null;
    $response = $operation?->responses?->getResponse('200');
    $schema = $response instanceof Response ? $response->content['application/json']->schema : null;
    $treeNode = $openApi?->components?->schemas['TreeNode'] ?? null;

    expect($parameter)->toBeInstanceOf(Parameter::class)
        ->and($parameter?->name)->toBe('petId')
        ->and($response)->toBeInstanceOf(Response::class)
        ->and($schema)->toBeInstanceOf(Schema::class)
        ->and($schema?->type)->toBe('object')
        ->and($schema?->properties['id']->type)->toBe('integer')
        ->and($schema?->properties['name']->type)->toBe('string')
        ->and($treeNode)->toBeInstanceOf(Schema::class)
        ->and($treeNode?->properties['label']->type)->toBe('string');
});

test('it_restricts_all_reference_context_usage_to_guarded_context', function (): void {
    $openApi = new OpenApi(['openapi' => '3.0.3', 'info' => ['title' => 'T', 'version' => '1'], 'paths' => []]);
    $context = new InternalOnlyReferenceContext($openApi);

    expect(fn () => $context->resolveRelativeUri('http://169.254.169.254/latest/meta-data/'))
        ->toThrow(OpenApiResolutionException::class, 'http://169.254.169.254/latest/meta-data/')
        ->and(fn () => $context->fetchReferencedFile('file:///etc/passwd'))
        ->toThrow(OpenApiResolutionException::class, 'file:///etc/passwd')
        ->and(fn () => $context->fetchReferencedFile(['non-scalar']))
        ->toThrow(OpenApiResolutionException::class, '<unknown>');

    // C1: No production file in packages/protocol-http/src may instantiate an unguarded cebe ReferenceContext.
    $srcDir = dirname(__DIR__, 2).'/src';
    $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($srcDir));
    $unguardedUsages = [];

    foreach ($iterator as $file) {
        if (!$file instanceof \SplFileInfo || $file->getExtension() !== 'php') {
            continue;
        }
        $contents = file_get_contents($file->getPathname());
        if (is_string($contents) && preg_match('/new\s+(?:\\\\cebe\\\\openapi\\\\)?ReferenceContext\b/', $contents) === 1) {
            $unguardedUsages[] = $file->getPathname();
        }
    }

    expect($unguardedUsages)->toBe([]);
});
