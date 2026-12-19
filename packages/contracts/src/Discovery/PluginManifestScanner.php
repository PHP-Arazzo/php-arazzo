<?php

declare(strict_types=1);

namespace Alama\Arazzo\Contracts\Discovery;

use Composer\InstalledVersions;

/**
 * Scans installed Composer packages' `extra.arazzo.plugins` directories/entries
 * to collect candidate attribute-annotated plugin class names in deterministic
 * 3-tier override order: core (`php-arazzo/*`), third-party vendor, then root.
 *
 * @internal stays out of the advertised contract; not part of the public API surface
 */
final class PluginManifestScanner
{
    private const CORE_PREFIX = 'php-arazzo/';

    /**
     * @return list<class-string>
     */
    public static function scan(): array
    {
        if (!class_exists(InstalledVersions::class)) {
            return [];
        }

        $packagePaths = [];
        foreach (InstalledVersions::getInstalledPackages() as $package) {
            $packagePaths[$package] = InstalledVersions::getInstallPath($package);
        }

        $root = InstalledVersions::getRootPackage();

        return self::scanPackages($packagePaths, $root['name'], $root['install_path']);
    }

    /**
     * @param  array<string, ?string>  $packagePaths  package name => install path
     * @return list<class-string>
     */
    public static function scanPackages(
        array $packagePaths,
        string $rootPackage = '',
        ?string $rootPath = null,
    ): array {
        $ordered = [];
        foreach (self::orderedManifestPaths($packagePaths, $rootPackage, $rootPath) as $manifestPath) {
            $pkgClasses = self::readPluginsFromManifest($manifestPath);
            sort($pkgClasses);
            foreach ($pkgClasses as $class) {
                unset($ordered[$class]);
                $ordered[$class] = true;
            }
        }

        /** @var list<class-string> $result */
        $result = array_keys($ordered);

        return $result;
    }

    /**
     * @param  array<string, ?string>  $packagePaths
     * @return list<string>
     */
    private static function orderedManifestPaths(
        array $packagePaths,
        string $rootPackage,
        ?string $rootPath,
    ): array {
        $rootManifest = self::resolveManifest($rootPath);
        $core = [];
        $thirdParty = [];

        foreach ($packagePaths as $package => $installPath) {
            if ($package === $rootPackage) {
                continue;
            }

            $manifest = self::resolveManifest($installPath);
            if ($manifest === null || $manifest === $rootManifest) {
                continue;
            }

            if (str_starts_with($package, self::CORE_PREFIX)) {
                $core[$package] = $manifest;

                continue;
            }

            $thirdParty[$package] = $manifest;
        }

        ksort($core);
        ksort($thirdParty);

        return self::deduplicateManifests([...array_values($core), ...array_values($thirdParty)], $rootManifest);
    }

    /**
     * @param  list<string>  $vendorManifests
     * @return list<string>
     */
    private static function deduplicateManifests(array $vendorManifests, ?string $rootManifest): array
    {
        $paths = [];
        foreach ($vendorManifests as $manifest) {
            $paths[$manifest] = true;
        }

        if ($rootManifest !== null) {
            $paths[$rootManifest] = true;
        }

        return array_keys($paths);
    }

    private static function resolveManifest(?string $installPath): ?string
    {
        if ($installPath === null || $installPath === '') {
            return null;
        }

        $normalized = rtrim(str_replace('\\', '/', $installPath), '/');
        $manifest = $normalized.'/composer.json';
        if (!is_file($manifest) || !is_readable($manifest)) {
            return null;
        }

        return realpath($manifest) ?: $manifest;
    }

    /**
     * @return list<class-string>
     */
    private static function readPluginsFromManifest(string $manifestPath): array
    {
        $entries = self::extractPluginEntries($manifestPath);
        if ($entries === []) {
            return [];
        }

        $packageDir = dirname($manifestPath);
        $classes = [];

        foreach ($entries as $entry) {
            foreach (PluginDirectoryScanner::resolveEntry($packageDir, $entry) as $class) {
                $classes[] = $class;
            }
        }

        return array_values(array_unique($classes));
    }

    /**
     * @return list<string>
     */
    private static function extractPluginEntries(string $manifestPath): array
    {
        $raw = @file_get_contents($manifestPath);
        if (!is_string($raw) || !str_contains($raw, '"arazzo"')) {
            return [];
        }

        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            return [];
        }

        $extra = $decoded['extra'] ?? null;
        $arazzo = is_array($extra) ? ($extra['arazzo'] ?? null) : null;
        $plugins = is_array($arazzo) ? ($arazzo['plugins'] ?? null) : null;
        if (!is_array($plugins)) {
            return [];
        }

        return array_values(array_filter(
            $plugins,
            static fn (mixed $entry): bool => is_string($entry) && $entry !== '',
        ));
    }
}
