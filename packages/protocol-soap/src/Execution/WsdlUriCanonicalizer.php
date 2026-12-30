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
            $lower = strtolower($scheme);

            return $lower === 'file'
                ? self::localUri(self::filePath($raw))
                : $lower.substr($raw, strlen($scheme));
        }

        if (self::isAbsolutePath($raw)) {
            return self::localUri($raw);
        }

        return self::resolveRelative($raw, trim($basePath));
    }

    private static function filePath(string $uri): string
    {
        $path = parse_url($uri, PHP_URL_PATH);

        return rawurldecode(is_string($path) ? $path : $uri);
    }

    private static function resolveRelative(string $raw, string $base): string
    {
        $baseScheme = parse_url($base, PHP_URL_SCHEME);
        if (is_string($baseScheme) && strlen($baseScheme) > 1) {
            $lower = strtolower($baseScheme);
            if ($lower === 'file') {
                $base = dirname(self::filePath($base));
            } else {
                $dir = (string) preg_replace('#/[^/]*$#', '/', $base);

                return $lower.substr($dir, strlen($baseScheme)).$raw;
            }
        }

        if ($base === '') {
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

    private static function normalizePath(string $path): string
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
