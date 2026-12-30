<?php

declare(strict_types=1);

namespace Alama\Arazzo\Sources\Resolver\Fetchers;

use Alama\Arazzo\Sources\Exceptions\LocalFetchSafetyException;
use Alama\Arazzo\Sources\Exceptions\SourceFetchException;
use Alama\Arazzo\Sources\Policy\FetchPolicy;
use Alama\Arazzo\Sources\Resolver\Interfaces\SourceFetcher;
use Alama\Arazzo\Sources\Resolver\UriReferenceResolver;

/**
 * @internal stays out of the advertised contract; not part of the public API surface
 */
final class LocalFetcher implements SourceFetcher
{
    private readonly FetchPolicy $policy;

    private readonly LocalPathResolver $pathResolver;

    public function __construct(?FetchPolicy $policy = null)
    {
        $this->policy = $policy ?? FetchPolicy::default();
        $this->pathResolver = new LocalPathResolver();
    }

    public function fetch(string $urlOrPath, string $basePath): string
    {
        // Reject null bytes before any filesystem or URI operation.
        if (str_contains($urlOrPath, "\0") || str_contains($basePath, "\0")) {
            throw LocalFetchSafetyException::nullByteInPath();
        }

        $resolved = UriReferenceResolver::resolve($urlOrPath, $basePath);

        $scheme = $this->schemeFromResolved($resolved);
        // Only the 'file' scheme is valid for LocalFetcher. Any other scheme
        // (including 'http'/'https' derived from an HTTP basePath) is rejected
        // so LocalFetcher can never be used as an SSRF bypass around HttpFetcher.
        if ($scheme !== 'file' || !$this->policy->allowsScheme('file')) {
            throw SourceFetchException::schemeDisallowed($scheme);
        }

        // Absolute paths and file:// URIs are rejected unless opted in, regardless
        // of whether allowedBaseDirs is configured. Relative paths (e.g. a
        // relative source URL resolved against a file:// $self basePath) are
        // permitted.
        if (!$this->policy->allowAbsolute && $this->pathResolver->isAbsoluteOrFileUri($urlOrPath)) {
            throw LocalFetchSafetyException::absolutePathDisallowed($urlOrPath);
        }

        // The filesystem path is resolved against `basePath` by LocalPathResolver.
        $path = $this->pathResolver->resolvePath($urlOrPath, $basePath, $resolved);

        if (str_contains($path, "\0")) {
            throw LocalFetchSafetyException::nullByteInPath();
        }

        $canonical = $this->pathResolver->confine($path, $urlOrPath, $this->policy);

        return $this->readBounded($canonical, $urlOrPath, $this->policy->maxBytes);
    }

    private function schemeFromResolved(string $resolved): string
    {
        if (stripos($resolved, 'file://') === 0) {
            return 'file';
        }

        $parsed = parse_url($resolved, PHP_URL_SCHEME);

        return (is_string($parsed) && strlen($parsed) > 1) ? strtolower($parsed) : 'file';
    }

    /**
     * Read at most `maxBytes + 1` bytes so an over-limit file is detected
     * without reading its full contents into RAM. Only regular files are
     * accepted; directories, FIFOs, sockets, and devices are rejected.
     */
    private function readBounded(string $path, string $displayPath, int $maxBytes): string
    {
        if (!is_file($path)) {
            throw SourceFetchException::fileReadFailed($displayPath);
        }

        $size = @filesize($path);
        if ($size !== false && $size > $maxBytes) {
            throw LocalFetchSafetyException::fileTooLarge($maxBytes);
        }

        $handle = @fopen($path, 'rb');
        if ($handle === false) {
            throw SourceFetchException::fileReadFailed($displayPath);
        }

        try {
            $stat = fstat($handle);
            if ($stat === false) {
                throw SourceFetchException::fileReadFailed($displayPath);
            }
            if ((($stat['mode'] & 0170000) !== 0100000)) {
                throw SourceFetchException::fileReadFailed($displayPath);
            }

            return $this->readBoundedChunks($handle, $displayPath, $maxBytes);
        } finally {
            fclose($handle);
        }
    }

    /**
     * @param  resource  $handle
     */
    private function readBoundedChunks($handle, string $displayPath, int $maxBytes): string
    {
        $content = '';
        while (!feof($handle)) {
            $remaining = $maxBytes + 1 - strlen($content);
            if ($remaining < 1) {
                break;
            }

            $chunk = @fread($handle, min(8192, $remaining));
            if ($chunk === false) {
                throw SourceFetchException::fileReadFailed($displayPath);
            }

            if ($chunk === '') {
                break;
            }

            $content .= $chunk;
            if (strlen($content) > $maxBytes) {
                throw LocalFetchSafetyException::fileTooLarge($maxBytes);
            }
        }

        return $content;
    }
}
