<?php

declare(strict_types=1);

namespace Alama\Arazzo\Document\Validator;

use JsonSchema\UriRetrieverInterface;

/**
 * Zero-I/O URI retriever that denies every external `$ref` fetch during
 * workflow input schema validation, preventing local file reads and SSRF.
 *
 * @internal stays out of the advertised contract; not part of the public API surface
 */
final readonly class DenyingUriRetriever implements UriRetrieverInterface
{
    /**
     * @param  string|null  $uri
     * @param  string|null  $baseUri
     */
    public function retrieve($uri, $baseUri = null): never
    {
        $target = is_string($uri) && $uri !== '' ? $uri : ($baseUri ?? '');

        throw ExternalSchemaRefException::blocked($target);
    }
}
