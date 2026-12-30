<?php

declare(strict_types=1);

namespace Alama\Arazzo\Protocol\Soap\Execution;

/**
 * @internal stays out of the advertised contract; not part of the public API surface
 */
final class WsdlUriCanonicalizer
{
    public static function canonicalize(string $url, string $basePath): string
    {
        $raw = trim($url);
        $scheme = parse_url($raw, PHP_URL_SCHEME);
        if (is_string($scheme) && strlen($scheme) > 1) {
            return self::canonicalizeUri($raw, strtolower($scheme));
        }

        $base = trim($basePath);
        $baseScheme = parse_url($base, PHP_URL_SCHEME);
        $baseLower = is_string($baseScheme) && strlen($baseScheme) > 1
            ? strtolower($baseScheme)
            : null;
        if ($baseLower === 'http' || $baseLower === 'https') {
            return WsdlHttpUriCanonicalizer::resolve($raw, $base);
        }

        if (self::isAbsolutePath($raw)) {
            return self::localUri($raw);
        }

        return self::resolveRelative($raw, $base, $baseLower);
    }

    private static function canonicalizeUri(string $raw, string $scheme): string
    {
        if ($scheme === 'file') {
            return self::isSafeFileUri($raw) ? self::localUri(self::filePath($raw)) : $raw;
        }

        if ($scheme === 'http' || $scheme === 'https') {
            return WsdlHttpUriCanonicalizer::canonicalize($raw, $scheme);
        }

        return $scheme.substr($raw, strlen($scheme));
    }

    private static function isSafeFileUri(string $uri): bool
    {
        if (str_contains($uri, "\0")) {
            return false;
        }

        $parts = parse_url($uri);
        if ($parts === false || isset($parts['user']) || isset($parts['pass']) || isset($parts['port'])) {
            return false;
        }

        $host = $parts['host'] ?? null;

        return $host === null || $host === '' || strtolower($host) === 'localhost';
    }

    private static function filePath(string $uri): string
    {
        $path = parse_url($uri, PHP_URL_PATH);

        return rawurldecode(is_string($path) ? $path : $uri);
    }

    private static function resolveRelative(string $raw, string $base, ?string $baseScheme): string
    {
        if ($baseScheme === 'file') {
            $fileBase = self::filePath($base);
            $base = str_ends_with($fileBase, '/') ? $fileBase : dirname($fileBase);
        } elseif ($base === '') {
            $base = getcwd() ?: '.';
        }

        return self::localUri(rtrim($base, '/\\').'/'.$raw);
    }

    private static function isAbsolutePath(string $path): bool
    {
        return str_starts_with($path, '/')
            || preg_match('/^[A-Za-z]:[\\\\\/]/', $path) === 1;
    }

    private static function localUri(string $path): string
    {
        $path = str_replace('\\', '/', $path);
        $real = realpath($path);
        $path = $real !== false ? str_replace('\\', '/', $real) : self::normalizePath($path);

        if (preg_match('/^[A-Za-z]:\//', $path) === 1) {
            return 'file:///'.$path;
        }

        return 'file://'.$path;
    }

    public static function normalizePath(string $path): string
    {
        $prefix = str_starts_with($path, '/') ? '/' : '';
        $out = [];
        foreach (explode('/', $path) as $segment) {
            if (in_array($segment, ['', '.'], true)) {
                continue;
            }
            if ($segment === '..') {
                if ($out !== [] && end($out) !== '..') {
                    array_pop($out);
                } elseif ($prefix === '') {
                    $out[] = '..';
                }

                continue;
            }
            $out[] = $segment;
        }

        $joined = $prefix.implode('/', $out);

        return $joined === '' ? ($prefix === '' ? '.' : '/') : $joined;
    }
}
