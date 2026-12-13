<?php

declare(strict_types=1);

namespace Alama\Arazzo\Protocol\Http\Resolver;

use Alama\Arazzo\Contracts\Interfaces\SourceResolverInterface;
use Alama\Arazzo\Contracts\Spec\SourceDescription;
use Alama\Arazzo\Protocol\Http\Exceptions\OpenApiResolutionException;
use cebe\openapi\Reader;
use cebe\openapi\spec\OpenApi;
use Throwable;

/**
 * @internal stays out of the advertised contract; not part of the public API surface
 */
final class OpenApiDocumentLoader
{
    /** @var array<string, OpenApi> */
    private array $cache = [];

    public function __construct(private readonly SourceResolverInterface $sourceResolver) {}

    public function load(SourceDescription $sourceDesc, string $basePath): ?OpenApi
    {
        $resolvedSource = $this->sourceResolver->resolve($sourceDesc, $basePath);
        $uri = $resolvedSource->canonicalUri;

        $json = json_encode($resolvedSource->content);
        if ($json === false) {
            return null;
        }

        // Empty Retrieval URI is a placeholder, so distinct content falls back to a content hash.
        $key = $uri !== '' ? $uri : 'sha256:'.hash('sha256', $json);

        if (isset($this->cache[$key])) {
            return $this->cache[$key];
        }

        try {
            // cebe emits PHP-8.4 nullable-param deprecations while its spec
            // classes compile AND when walking references; both are vendor
            // noise, so silence E_DEPRECATED for the whole load.
            set_error_handler(static fn (): bool => true, E_DEPRECATED);

            try {
                $openapi = Reader::readFromJson($json);
                // Plain readFromJson() leaves References WITHOUT a resolution
                // context; walk the tree once so lazy ->resolve() calls work.
                // InternalOnlyReferenceContext restricts resolution to internal
                // #/... JSON Pointers and blocks external $ref URIs before cebe
                // can invoke raw file_get_contents().
                $context = new InternalOnlyReferenceContext($openapi);
                $openapi->setReferenceContext($context);
                $openapi->resolveReferences($context);
            } finally {
                restore_error_handler();
            }

            $this->cache[$key] = $openapi;

            return $openapi;
        } catch (OpenApiResolutionException $exception) {
            throw $exception;
        } catch (Throwable) {
            return null;
        }
    }
}
