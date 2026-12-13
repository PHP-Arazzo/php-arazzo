<?php

declare(strict_types=1);

namespace Alama\Arazzo\Document\Validator;

use JsonSchema\Exception\ResourceNotFoundException;

/**
 * Raised when an input JSON Schema attempts to fetch an external `$ref` URI.
 *
 * @internal stays out of the advertised contract; not part of the public API surface
 */
final class ExternalSchemaRefException extends ResourceNotFoundException
{
    public static function blocked(string $uri): self
    {
        return new self(sprintf('External schema URI retrieval is disabled: "%s".', $uri));
    }
}
