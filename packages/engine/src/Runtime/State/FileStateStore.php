<?php

declare(strict_types=1);

namespace Alama\Arazzo\Runtime\State;

use Alama\Arazzo\Engine\Exceptions\StateStoreException;
use Alama\Arazzo\Runtime\State\Interfaces\StateStoreInterface;
use JsonException;

/**
 * Filesystem-backed state store for CLI and single-process runs.
 *
 * One JSON document per execution at {dir}/{sha256(executionId)}.json. TTL is
 * accepted for interface parity but intentionally ignored: a resumed CLI
 * run must find its state even days later.
 *
 * @internal stays out of the advertised contract; not part of the public API surface
 */
final class FileStateStore implements StateStoreInterface
{
    private readonly string $dir;

    public function __construct(?string $dir = null)
    {
        $this->dir = $dir ?? (getcwd() ?: '.').'/storage/executions';

        $this->ensureDirectoryExists();
    }

    private function ensureDirectoryExists(): void
    {
        if (is_dir($this->dir)) {
            @chmod($this->dir, 0700);

            return;
        }

        // Validate the path before touching the filesystem: an empty or
        // NUL-containing path would make mkdir() emit a PHP warning
        // instead of returning false, and we surface failures as a
        // StateStoreException without ever warning.
        if ($this->dir === '' || str_contains($this->dir, "\0")) {
            throw StateStoreException::directoryCreationFailed($this->dir);
        }

        if (!@mkdir($this->dir, 0700, true) && !is_dir($this->dir)) {
            throw StateStoreException::directoryCreationFailed($this->dir);
        }

        @chmod($this->dir, 0700);
    }

    /**
     * @param  array<string, mixed>  $state
     */
    public function save(string $executionId, array $state, ?int $ttlSeconds = null): void
    {
        try {
            $json = json_encode($state, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw StateStoreException::persistFailed($executionId, $e);
        }

        $tmpPath = $this->createTempFile($executionId);
        $renamed = false;

        try {
            if (@file_put_contents($tmpPath, $json) === false) {
                throw StateStoreException::persistFailed($executionId);
            }

            @chmod($tmpPath, 0600);
            $this->replaceFile($tmpPath, $this->path($executionId), $executionId);
            $renamed = true;
        } finally {
            if (!$renamed && is_file($tmpPath)) {
                @unlink($tmpPath);
            }
        }
    }

    /**
     * @return array<string, mixed>|null
     */
    public function load(string $executionId): ?array
    {
        $path = $this->path($executionId);

        if (!is_file($path)) {
            return null;
        }

        $raw = @file_get_contents($path);

        if ($raw === false) {
            throw StateStoreException::readFailed($executionId);
        }

        try {
            $decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw StateStoreException::corruptState($executionId, $e);
        }

        if (!is_array($decoded) || !$this->hasOnlyStringKeys($decoded)) {
            throw StateStoreException::corruptState($executionId);
        }

        /** @var array<string, mixed> $decoded */
        return $decoded;
    }

    public function delete(string $executionId): void
    {
        $path = $this->path($executionId);

        if (is_file($path) && !@unlink($path)) {
            throw StateStoreException::deleteFailed($executionId);
        }
    }

    public function path(string $executionId): string
    {
        return $this->dir.'/'.$this->encodeId($executionId).'.json';
    }

    private function encodeId(string $executionId): string
    {
        return hash('sha256', $executionId);
    }

    private function createTempFile(string $executionId): string
    {
        if (!is_dir($this->dir)) {
            throw StateStoreException::persistFailed($executionId);
        }

        $tmpPath = @tempnam($this->dir, 'arazzo_state_');

        if ($tmpPath === false) {
            throw StateStoreException::persistFailed($executionId);
        }

        $expectedDir = realpath($this->dir);
        $actualDir = realpath(dirname($tmpPath));

        if ($expectedDir === false || $actualDir !== $expectedDir) {
            @unlink($tmpPath);
            throw StateStoreException::persistFailed($executionId);
        }

        return $tmpPath;
    }

    private function replaceFile(string $tmpPath, string $targetPath, string $executionId): void
    {
        if (@rename($tmpPath, $targetPath)) {
            return;
        }

        if (PHP_OS_FAMILY === 'Windows' && is_file($targetPath)) {
            @unlink($targetPath);

            if (@rename($tmpPath, $targetPath)) {
                return;
            }
        }

        throw StateStoreException::persistFailed($executionId);
    }

    /**
     * @param  array<mixed, mixed>  $data
     */
    private function hasOnlyStringKeys(array $data): bool
    {
        foreach (array_keys($data) as $key) {
            if (!is_string($key)) {
                return false;
            }
        }

        return true;
    }
}
