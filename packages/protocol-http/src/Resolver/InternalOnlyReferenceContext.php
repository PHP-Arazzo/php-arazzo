<?php

declare(strict_types=1);

namespace Alama\Arazzo\Protocol\Http\Resolver;

use Alama\Arazzo\Protocol\Http\Exceptions\OpenApiResolutionException;
use cebe\openapi\ReferenceContext;
use cebe\openapi\SpecObjectInterface;

/**
 * Restricted cebe ReferenceContext that resolves only in-document `#/...`
 * JSON Pointers and unconditionally blocks external `$ref` URIs so cebe
 * never invokes raw `file_get_contents()` (SSRF / local file read guard).
 *
 * @internal stays out of the advertised contract; not part of the public API surface
 */
final class InternalOnlyReferenceContext extends ReferenceContext
{
    public function __construct(SpecObjectInterface $baseSpec)
    {
        parent::__construct($baseSpec, 'memory://source');
    }

    public function resolveRelativeUri(string $uri): never
    {
        throw OpenApiResolutionException::externalReferenceBlocked($uri);
    }

    public function fetchReferencedFile(mixed $uri): never
    {
        $target = is_scalar($uri) ? (string) $uri : '<unknown>';

        throw OpenApiResolutionException::externalReferenceBlocked($target);
    }
}
