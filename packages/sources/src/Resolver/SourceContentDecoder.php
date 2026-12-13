<?php

declare(strict_types=1);

namespace Alama\Arazzo\Sources\Resolver;

use Alama\Arazzo\Contracts\Spec\Enum\Format;
use Alama\Arazzo\Document\Parser\DecodePolicy;
use Alama\Arazzo\Document\Parser\Decoders;
use Alama\Arazzo\Sources\Exceptions\SourceParseException;
use Throwable;

/**
 * Decodes JSON and YAML source payloads into associative arrays with domain exception wrapping.
 *
 * @internal stays out of the advertised contract; not part of the public API surface
 */
final readonly class SourceContentDecoder
{
    /**
     * @return array<string, mixed>
     */
    public static function decode(string $content, string $sourceName, ?DecodePolicy $decodePolicy = null): array
    {
        $format = str_starts_with(trim($content), '{') ? Format::Json : Format::Yaml;

        try {
            $decoded = Decoders::for($format, $decodePolicy)->decode($content);
        } catch (Throwable $e) {
            throw SourceParseException::parseFailed($sourceName, $e);
        }

        if (!is_array($decoded)) {
            throw SourceParseException::rootMustBeArray($sourceName);
        }

        /** @var array<string, mixed> $decoded */
        return $decoded;
    }
}
