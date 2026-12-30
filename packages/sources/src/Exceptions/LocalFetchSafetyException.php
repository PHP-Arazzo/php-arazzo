<?php

declare(strict_types=1);

namespace Alama\Arazzo\Sources\Exceptions;

use Alama\Arazzo\Sources\Policy\FetchPolicy;

/**
 * Thrown when a local filesystem source fetch violates the confinement and
 * safety rules defined by {@see FetchPolicy}: allowed base directories,
 * absolute/local path opt-in, file URI validity, and bounded read limits.
 */
final class LocalFetchSafetyException extends SourceFetchException
{
    public static function absolutePathDisallowed(string $path): self
    {
        return new self("Absolute local path is not permitted: {$path}");
    }

    public static function pathOutsideAllowedBaseDirs(string $path): self
    {
        return new self("Path is outside allowed base directories: {$path}");
    }

    public static function fileTooLarge(int $maxBytes): self
    {
        return new self("Local file exceeds maximum size of {$maxBytes} bytes.");
    }

    public static function nullByteInPath(): self
    {
        return new self('Null byte detected in local file path.');
    }

    public static function invalidFileUri(string $uri): self
    {
        return new self("Invalid or non-local file URI: {$uri}");
    }
}
