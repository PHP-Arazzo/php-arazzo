<?php

declare(strict_types=1);

namespace Alama\Arazzo\Sources\Resolver;

use Alama\Arazzo\Contracts\Spec\SourceDocument;

/**
 * @internal stays out of the advertised contract; not part of the public API surface
 */
final class SourceSeedMap
{
    /**
     * A seed wins only when its document was located at the same Resolved target URI.
     *
     * @param  array<string, SourceDocument>  $documents
     */
    public static function find(array $documents, string $name, string $resolvedTargetUri): ?SourceDocument
    {
        $document = $documents[$name] ?? null;

        return $document instanceof SourceDocument && $document->matchesTarget($resolvedTargetUri) ? $document : null;
    }
}
