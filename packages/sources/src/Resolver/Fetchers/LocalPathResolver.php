<?php

declare(strict_types=1);

namespace Alama\Arazzo\Sources\Resolver\Fetchers;

use Alama\Arazzo\Sources\Exceptions\LocalFetchSafetyException;
use Alama\Arazzo\Sources\Exceptions\SourceFetchException;
use Alama\Arazzo\Sources\Policy\FetchPolicy;
use Alama\Arazzo\Sources\Resolver\UriReferenceResolver;

/**
 * Resolves and confines local filesystem paths for `LocalFetcher`.
 *
 * Handles `file://` URI parsing per RFC 8089, path resolution against a base
 * directory, and confinement to configured `allowedBaseDirs` via `realpath()`.
 *
 * @internal stays out of the advertised contract; not part of the public API surface
 */
final class LocalPathResolver
{
    /**
     * Resolve the local filesystem path for a source URL/path against `basePath`.
     *
     * Absolute paths and `file://` URIs are used directly. When `basePath`
     * itself carries a scheme (for example a `file://` self URI), the relative
     * reference is resolved against it by `UriReferenceResolver`. Otherwise the
     * relative path is resolved against `basePath` on the filesystem (a `.` or
     * empty base means the working directory). A non-empty `$basePath` that does
     * not exist is not silently substituted with the CWD.
     */
    public function resolvePath(string $urlOrPath, string $basePath, string $resolved): string
    {
        $trimmed = ltrim($urlOrPath);

        if ($this->isAbsolute($trimmed)) {
            return $trimmed;
        }

        if (stripos($trimmed, 'file://') === 0) {
            return $this->fileUriToPath($trimmed);
        }

        $baseScheme = parse_url($basePath, PHP_URL_SCHEME);
        if (is_string($baseScheme) && strlen($baseScheme) > 1) {
            return $this->fileUriToPath($resolved);
        }

        if ($basePath === '' || $basePath === '.') {
            $cwd = getcwd();
            $base = $cwd !== false ? $cwd : '.';
        } else {
            $base = realpath($basePath);
            if ($base === false) {
                $base = $basePath;
            }
        }

        $candidate = $base.'/'.$urlOrPath;
        $real = realpath($candidate);

        return $real !== false ? $real : $candidate;
    }

    /**
     * Confine the resolved local path to the configured `allowedBaseDirs`.
     *
     * When `allowedBaseDirs` is empty there is no confinement. When base dirs
     * are configured, `realpath()` resolves symlinks and `..` segments, so a
     * symlink or traversal sequence that escapes every root is rejected. If base
     * dirs are configured but none resolve, confinement fails closed.
     */
    public function confine(string $path, string $urlOrPath, FetchPolicy $policy): string
    {
        if ($policy->allowedBaseDirs === []) {
            return $path;
        }

        $roots = $this->allowedBaseDirRoots($policy);

        if ($roots === []) {
            throw LocalFetchSafetyException::pathOutsideAllowedBaseDirs($urlOrPath);
        }

        $canonical = realpath($path);

        if ($canonical === false) {
            if (is_link($path) || str_contains($path, '..')) {
                throw LocalFetchSafetyException::pathOutsideAllowedBaseDirs($urlOrPath);
            }

            throw SourceFetchException::fileReadFailed($urlOrPath);
        }

        if (!$this->isWithinAnyRoot($canonical, $roots)) {
            throw LocalFetchSafetyException::pathOutsideAllowedBaseDirs($urlOrPath);
        }

        return $canonical;
    }

    private function fileUriToPath(string $uri): string
    {
        $parsed = parse_url($uri);
        if ($parsed === false || isset($parsed['user']) || isset($parsed['pass']) || isset($parsed['port'])) {
            throw LocalFetchSafetyException::invalidFileUri($uri);
        }

        $host = $parsed['host'] ?? null;
        if ($host !== null && $host !== '' && strtolower($host) !== 'localhost') {
            throw LocalFetchSafetyException::invalidFileUri($uri);
        }

        $path = rawurldecode($parsed['path'] ?? '');

        if (str_contains($path, "\0")) {
            throw LocalFetchSafetyException::nullByteInPath();
        }

        return (string) preg_replace('#^/([a-zA-Z]:)#', '$1', $path);
    }

    /**
     * @return list<string>
     */
    private function allowedBaseDirRoots(FetchPolicy $policy): array
    {
        $roots = [];
        foreach ($policy->allowedBaseDirs as $dir) {
            if (trim($dir) === '' || str_contains($dir, "\0")) {
                continue;
            }

            $real = realpath($dir);
            if ($real !== false && is_dir($real)) {
                $roots[] = rtrim($real, '/\\');
            }
        }

        return $roots;
    }

    /**
     * @param  list<string>  $roots
     */
    private function isWithinAnyRoot(string $path, array $roots): bool
    {
        foreach ($roots as $root) {
            if ($this->isWithin($path, $root)) {
                return true;
            }
        }

        return false;
    }

    private function isWithin(string $path, string $root): bool
    {
        return $path === $root || str_starts_with($path, $root.DIRECTORY_SEPARATOR);
    }

    private function isAbsolute(string $path): bool
    {
        return str_starts_with($path, '/')
            || str_starts_with($path, '\\')
            || preg_match('/^[A-Za-z]:[\\\\\/]/', $path) === 1;
    }

    public function isAbsoluteOrFileUri(string $path): bool
    {
        $trimmed = ltrim($path);

        return $this->isAbsolute($trimmed) || preg_match('#^file:#i', $trimmed) === 1;
    }
}
