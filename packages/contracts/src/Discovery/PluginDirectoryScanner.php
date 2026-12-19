<?php

declare(strict_types=1);

namespace Alama\Arazzo\Contracts\Discovery;

/**
 * Resolves `extra.arazzo.plugins` manifest entries (directories, single PHP
 * files, or explicit FQCNs) while safely handling Windows separators, leading
 * backslashes, unreadable directories, and broken/circular symlinks.
 *
 * @internal stays out of the advertised contract; not part of the public API surface
 */
final class PluginDirectoryScanner
{
    /**
     * @return list<class-string>
     */
    public static function resolveEntry(string $packageDir, string $entry): array
    {
        $normalized = str_replace('\\', '/', $entry);
        $candidate = $packageDir.'/'.ltrim($normalized, '/');

        if (is_dir($candidate)) {
            $visited = [];

            return self::collectFromDirectory($candidate, $visited);
        }

        if (is_file($candidate) && str_ends_with($candidate, '.php')) {
            return PluginFileTokenizer::extractFromFile($candidate);
        }

        return self::resolveExplicitClass($entry, $normalized);
    }

    /**
     * @return list<class-string>
     */
    private static function resolveExplicitClass(string $entry, string $normalized): array
    {
        if (!str_contains($entry, '\\') || str_ends_with($normalized, '.php')) {
            return [];
        }

        $fqcn = ltrim($entry, '\\');
        if ($fqcn === '') {
            return [];
        }

        /** @var class-string $fqcn */
        return [$fqcn];
    }

    /**
     * @param  array<string, true>  $visited
     * @return list<class-string>
     */
    private static function collectFromDirectory(string $directory, array &$visited): array
    {
        if (!is_readable($directory)) {
            return [];
        }

        $realDir = realpath($directory);
        if ($realDir === false || isset($visited[$realDir])) {
            return [];
        }

        $visited[$realDir] = true;
        $entries = @scandir($directory);
        if (!is_array($entries)) {
            return [];
        }

        $classes = [];
        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }

            foreach (self::scanPath($directory.'/'.$entry, $entry, $visited) as $class) {
                $classes[] = $class;
            }
        }

        return $classes;
    }

    /**
     * @param  array<string, true>  $visited
     * @return list<class-string>
     */
    private static function scanPath(string $path, string $name, array &$visited): array
    {
        if (is_link($path) && realpath($path) === false) {
            return [];
        }

        if (is_dir($path)) {
            return self::collectFromDirectory($path, $visited);
        }

        if (is_file($path) && is_readable($path) && str_ends_with($name, '.php')) {
            return PluginFileTokenizer::extractFromFile($path);
        }

        return [];
    }
}
