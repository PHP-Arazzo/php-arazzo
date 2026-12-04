<?php

declare(strict_types=1);

namespace Alama\Arazzo\Sources\Normalizer;

use Alama\Arazzo\Contracts\Interfaces\SourceNormalizerInterface;
use Alama\Arazzo\Contracts\Spec\Enum\SourceType;

/**
 * Seeds the built-in JSON/YAML source normalizers owned by `arazzo-sources`.
 *
 * @internal stays out of the advertised contract; not part of the public API surface
 */
final readonly class DefaultNormalizers
{
    /**
     * @return array<string, SourceNormalizerInterface>
     */
    public static function create(): array
    {
        return [
            SourceType::Openapi->value => new OpenApiSourceNormalizer(),
            SourceType::Asyncapi->value => new AsyncApiSourceNormalizer(),
        ];
    }
}
