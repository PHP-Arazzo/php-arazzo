<?php

declare(strict_types=1);

namespace Alama\Arazzo\Protocol\Soap\Execution;

/**
 * @internal stays out of the advertised contract; not part of the public API surface
 */
final class WsdlHttpUriCanonicalizer
{
    public static function canonicalize(string $raw, string $scheme): string
    {
        $parts = parse_url($raw);
        if ($parts === false || !isset($parts['host']) || $parts['host'] === '') {
            return $scheme.substr($raw, strlen($scheme));
        }

        $result = $scheme.'://'.self::authority($parts).self::normalizePath((string) ($parts['path'] ?? ''));
        if (isset($parts['query'])) {
            $result .= '?'.$parts['query'];
        }
        if (isset($parts['fragment'])) {
            $result .= '#'.$parts['fragment'];
        }

        return $result;
    }

    public static function resolve(string $raw, string $base): string
    {
        $parts = parse_url($base);
        if ($parts === false || !isset($parts['host']) || $parts['host'] === '') {
            return $raw;
        }

        $scheme = strtolower((string) ($parts['scheme'] ?? 'https'));
        $ref = parse_url($raw);
        if ($ref === false) {
            return $scheme.'://'.self::authority($parts).'/'.$raw;
        }

        $basePath = (string) ($parts['path'] ?? '');
        $refPath = (string) ($ref['path'] ?? '');
        if ($refPath === '') {
            $targetPath = $basePath;
        } elseif (str_starts_with($refPath, '/')) {
            $targetPath = $refPath;
        } else {
            $targetPath = self::baseDirectory($basePath).$refPath;
        }

        $result = $scheme.'://'.self::authority($parts).self::normalizePath($targetPath);
        if (isset($ref['query'])) {
            $result .= '?'.$ref['query'];
        }
        if (isset($ref['fragment'])) {
            $result .= '#'.$ref['fragment'];
        }

        return $result;
    }

    /**
     * @param  array<string, int|string>  $parts
     */
    private static function authority(array $parts): string
    {
        $host = strtolower((string) ($parts['host'] ?? ''));
        if (isset($parts['port'])) {
            $host .= ':'.$parts['port'];
        }
        if (isset($parts['user'])) {
            $user = (string) $parts['user'];
            if (isset($parts['pass'])) {
                $user .= ':'.$parts['pass'];
            }
            $host = $user.'@'.$host;
        }

        return $host;
    }

    private static function baseDirectory(string $path): string
    {
        if ($path === '' || $path === '/') {
            return '/';
        }
        if (str_ends_with($path, '/')) {
            return $path;
        }

        $pos = strrpos($path, '/');

        return $pos === false ? '/' : substr($path, 0, $pos + 1);
    }

    private static function normalizePath(string $path): string
    {
        if ($path === '') {
            return '';
        }

        $normalized = WsdlUriCanonicalizer::normalizePath($path);

        return $normalized === '.' ? '' : $normalized;
    }
}
