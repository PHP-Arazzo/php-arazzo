<?php

declare(strict_types=1);

namespace Alama\Arazzo\Tests\Protocol\Http\Resolver;

use Alama\Arazzo\Contracts\Interfaces\SourceResolverInterface;
use Alama\Arazzo\Contracts\Spec\Enum\SourceType;
use Alama\Arazzo\Contracts\Spec\SourceDescription;
use Alama\Arazzo\Contracts\Spec\SourceDocument;
use Alama\Arazzo\Protocol\Http\Resolver\OpenApiDocumentLoader;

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
