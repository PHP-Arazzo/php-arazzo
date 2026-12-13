<?php

declare(strict_types=1);

namespace Alama\Arazzo\Sources\Resolver;

use Alama\Arazzo\Contracts\Spec\Enum\SourceType;
use Alama\Arazzo\Contracts\Spec\SourceDocument;

/**
 * Detects raw non-JSON/YAML source formats (WSDL, Protobuf, GraphQL) from URL extensions or raw payloads.
 *
 * @internal stays out of the advertised contract; not part of the public API surface
 */
final readonly class RawSourceFormat
{
    public const string RAW_CONTENT_KEY = 'raw';

    public static function detectFromUrl(string $urlOrPath): ?SourceType
    {
        $path = parse_url(trim($urlOrPath), PHP_URL_PATH);
        if (!is_string($path) || $path === '') {
            return null;
        }

        $extension = strtolower(pathinfo($path, PATHINFO_EXTENSION));

        return match ($extension) {
            'wsdl' => SourceType::Wsdl,
            'proto' => SourceType::Protobuf,
            'graphql', 'gql' => SourceType::Graphql,
            default => null,
        };
    }

    public static function detectFromContent(string $content): ?SourceType
    {
        $trimmed = ltrim($content, "\xEF\xBB\xBF \t\n\r\0\x0B");
        if ($trimmed === '') {
            return null;
        }

        if (self::looksLikeWsdl($trimmed)) {
            return SourceType::Wsdl;
        }

        if (self::looksLikeProtobuf($trimmed)) {
            return SourceType::Protobuf;
        }

        return null;
    }

    public static function detect(?SourceType $declaredType, string $urlOrPath, ?string $content = null): ?SourceType
    {
        if ($declaredType !== null) {
            return $declaredType->isJsonOrYaml() ? null : $declaredType;
        }

        $fromUrl = self::detectFromUrl($urlOrPath);
        if ($fromUrl !== null) {
            return $fromUrl;
        }

        return $content !== null ? self::detectFromContent($content) : null;
    }

    public static function extractRawContent(SourceDocument $document): ?string
    {
        if ($document->type === null || $document->type->isJsonOrYaml()) {
            return null;
        }

        $raw = $document->content[self::RAW_CONTENT_KEY] ?? null;

        return is_string($raw) ? $raw : null;
    }

    private static function looksLikeWsdl(string $trimmed): bool
    {
        if (!str_starts_with($trimmed, '<')) {
            return false;
        }

        if (
            str_contains($trimmed, 'http://schemas.xmlsoap.org/wsdl/')
            || str_contains($trimmed, 'http://www.w3.org/ns/wsdl')
        ) {
            return true;
        }

        return preg_match('/<(?:[a-zA-Z_][\w.-]*:)?definitions\b/i', $trimmed) === 1;
    }

    private static function looksLikeProtobuf(string $trimmed): bool
    {
        if (preg_match('/^\s*(?:syntax\s*=\s*["\']proto[23]["\']\s*;|edition\s*=\s*["\'][^"\']+["\']\s*;)/m', $trimmed) === 1) {
            return true;
        }

        return preg_match('/^\s*service\s+[A-Za-z_]\w*\s*\{/m', $trimmed) === 1
            && preg_match('/\brpc\s+[A-Za-z_]\w*\s*\(/', $trimmed) === 1;
    }
}
