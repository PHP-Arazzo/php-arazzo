<?php

declare(strict_types=1);

namespace Alama\Arazzo\Runtime\Infrastructure;

use Alama\Arazzo\Contracts\Interfaces\LockStrategyInterface;
use Alama\Arazzo\Engine\Exceptions\LockException;

/**
 * flock() drops the descriptor when the process exits, so there is no stale
 * lock for a TTL to expire: the parameter exists because the interface offers
 * one and is deliberately ignored here.
 *
 * @internal stays out of the advertised contract; not part of the public API surface
 */
final class FileLockStrategy implements LockStrategyInterface
{
    private const int MAX_LOCK_RETRIES = 5;

    private string $lockDir;

    /** @var array<string, resource> */
    private array $heldLocks = [];

    /** @var array<string, string> */
    private array $heldPaths = [];

    /** @var array<string, true> */
    private static array $activePaths = [];

    public function __construct(?string $lockDir = null)
    {
        $dir = $lockDir ?? sys_get_temp_dir().'/arazzo-locks';

        if (!is_dir($dir)) {
            if (!@mkdir($dir, 0700, true) && !is_dir($dir)) {
                throw LockException::directoryCreationFailed($dir);
            }

            @chmod($dir, 0700);
        }

        $this->lockDir = rtrim(realpath($dir) ?: $dir, '/\\');
    }

    public function acquire(string $key, int $ttlSeconds, callable $callback): mixed
    {
        $lockFile = $this->lockFilePath($key);

        if ($this->isHeld($key, $lockFile)) {
            throw LockException::reentrantLock($key);
        }

        $fp = $this->openAndLock($key, $lockFile);
        $this->recordLock($key, $lockFile, $fp);

        try {
            return $callback();
        } finally {
            $this->release($key);
        }
    }

    public function tryAcquire(string $key, int $ttlSeconds): bool
    {
        $lockFile = $this->lockFilePath($key);

        if ($this->isHeld($key, $lockFile)) {
            return false;
        }

        $fp = $this->tryOpenAndLock($lockFile);

        if ($fp === null) {
            return false;
        }

        $this->recordLock($key, $lockFile, $fp);

        return true;
    }

    public function release(string $key): void
    {
        $fp = $this->heldLocks[$key] ?? null;
        $lockFile = $this->heldPaths[$key] ?? null;

        unset($this->heldLocks[$key], $this->heldPaths[$key]);

        if ($lockFile !== null) {
            unset(self::$activePaths[$lockFile]);
        }

        if (!is_resource($fp)) {
            return;
        }

        if (PHP_OS_FAMILY !== 'Windows' && $lockFile !== null) {
            @unlink($lockFile);
        }

        flock($fp, LOCK_UN);
        fclose($fp);

        if (PHP_OS_FAMILY === 'Windows' && $lockFile !== null) {
            @unlink($lockFile);
        }
    }

    private function lockFilePath(string $key): string
    {
        return $this->lockDir.DIRECTORY_SEPARATOR.hash('sha256', $key).'.lock';
    }

    private function isHeld(string $key, string $lockFile): bool
    {
        return isset($this->heldLocks[$key]) || isset(self::$activePaths[$lockFile]);
    }

    /**
     * @return resource
     */
    private function openAndLock(string $key, string $lockFile): mixed
    {
        if (!is_dir($this->lockDir)) {
            throw LockException::lockFileCreationFailed($lockFile);
        }

        for ($attempt = 0; $attempt < self::MAX_LOCK_RETRIES; $attempt++) {
            $fp = @fopen($lockFile, 'c+');

            if ($fp === false) {
                throw LockException::lockFileCreationFailed($lockFile);
            }

            if (!flock($fp, LOCK_EX)) {
                fclose($fp);
                throw LockException::lockAcquisitionFailed($key);
            }

            if ($this->isSameInode($fp, $lockFile)) {
                @chmod($lockFile, 0600);

                return $fp;
            }

            flock($fp, LOCK_UN);
            fclose($fp);
        }

        throw LockException::lockAcquisitionFailed($key);
    }

    /**
     * @return resource|null
     */
    private function tryOpenAndLock(string $lockFile): mixed
    {
        if (!is_dir($this->lockDir)) {
            return null;
        }

        for ($attempt = 0; $attempt < self::MAX_LOCK_RETRIES; $attempt++) {
            $fp = @fopen($lockFile, 'c+');

            if ($fp === false) {
                return null;
            }

            if (!flock($fp, LOCK_EX | LOCK_NB)) {
                fclose($fp);

                return null;
            }

            if ($this->isSameInode($fp, $lockFile)) {
                @chmod($lockFile, 0600);

                return $fp;
            }

            flock($fp, LOCK_UN);
            fclose($fp);
        }

        return null;
    }

    /**
     * @param  resource  $fp
     */
    private function isSameInode(mixed $fp, string $lockFile): bool
    {
        $fdStat = fstat($fp);
        clearstatcache(true, $lockFile);
        $pathStat = @stat($lockFile);

        if ($fdStat === false || $pathStat === false) {
            return false;
        }

        return $fdStat['ino'] === $pathStat['ino'] && $fdStat['dev'] === $pathStat['dev'];
    }

    /**
     * @param  resource  $fp
     */
    private function recordLock(string $key, string $lockFile, mixed $fp): void
    {
        $this->heldLocks[$key] = $fp;
        $this->heldPaths[$key] = $lockFile;
        self::$activePaths[$lockFile] = true;
    }

    public function __destruct()
    {
        foreach (array_keys($this->heldLocks) as $key) {
            $this->release($key);
        }
    }
}
