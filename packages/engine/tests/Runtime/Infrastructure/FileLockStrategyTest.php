<?php

declare(strict_types=1);

use Alama\Arazzo\Engine\Exceptions\LockException;
use Alama\Arazzo\Runtime\Infrastructure\FileLockStrategy;

it('prevents reentrant deadlock and cleans up lock files', function (): void {
    $lockDir = tempStateDir();
    $lock = new FileLockStrategy($lockDir);
    $otherInstance = new FileLockStrategy($lockDir);

    try {
        $result = $lock->acquire('exec-1', 5, function () use ($lock, $otherInstance, $lockDir): string {
            expect(glob($lockDir.'/*.lock'))->toHaveCount(1);

            // Same-instance re-entrant acquire must fail fast instead of deadlocking.
            expect(fn () => $lock->acquire('exec-1', 5, static fn (): string => 'nested'))
                ->toThrow(LockException::class);

            // Same-instance non-blocking tryAcquire must return false while held.
            expect($lock->tryAcquire('exec-1', 5))->toBeFalse();

            // Same-process second instance targeting the same lock directory must not deadlock either.
            expect(fn () => $otherInstance->acquire('exec-1', 5, static fn (): string => 'other'))
                ->toThrow(LockException::class);
            expect($otherInstance->tryAcquire('exec-1', 5))->toBeFalse();

            return 'ok';
        });

        expect($result)->toBe('ok')
            ->and(glob($lockDir.'/*.lock'))->toBe([]);

        // Subsequent acquire after release succeeds and leaves no orphaned lock file.
        expect($lock->acquire('exec-1', 5, static fn (): string => 'again'))->toBe('again')
            ->and(glob($lockDir.'/*.lock'))->toBe([]);
    } finally {
        array_map('unlink', glob($lockDir.'/*') ?: []);
        @rmdir($lockDir);
    }
});

it('cleans up lock files on explicit release, exception, and destruct', function (): void {
    $lockDir = tempStateDir();

    try {
        $lock = new FileLockStrategy($lockDir);

        expect($lock->tryAcquire('exec-manual', 5))->toBeTrue()
            ->and(glob($lockDir.'/*.lock'))->toHaveCount(1);

        $lock->release('exec-manual');
        expect(glob($lockDir.'/*.lock'))->toBe([]);

        // Exception inside callback still releases and removes the lock file.
        expect(fn () => $lock->acquire('exec-throw', 5, static function (): never {
            throw new RuntimeException('boom');
        }))->toThrow(RuntimeException::class, 'boom');
        expect(glob($lockDir.'/*.lock'))->toBe([]);

        // Destruct releases and removes any remaining held locks.
        expect($lock->tryAcquire('exec-destruct', 5))->toBeTrue()
            ->and(glob($lockDir.'/*.lock'))->toHaveCount(1);

        unset($lock);
        expect(glob($lockDir.'/*.lock'))->toBe([]);
    } finally {
        array_map('unlink', glob($lockDir.'/*') ?: []);
        @rmdir($lockDir);
    }
});

it('isolates distinct lock keys including slash vs underscore and Windows reserved names', function (): void {
    $lockDir = tempStateDir();
    $lock = new FileLockStrategy($lockDir);

    try {
        $keys = ['tenant/1', 'tenant_1', 'CON', 'NUL', 'PRN', 'AUX', 'COM1', 'LPT1', 'Tenant', 'tenant', ''];

        foreach ($keys as $key) {
            expect($lock->tryAcquire($key, 5))->toBeTrue("Failed to acquire distinct lock key: {$key}");
        }

        expect(glob($lockDir.'/*.lock'))->toHaveCount(count($keys));

        foreach ($keys as $key) {
            $lock->release($key);
        }

        expect(glob($lockDir.'/*.lock'))->toBe([]);
    } finally {
        array_map('unlink', glob($lockDir.'/*') ?: []);
        @rmdir($lockDir);
    }
});

it('creates lock directory with restricted permissions and fails cleanly when directory cannot be created', function (): void {
    $lockDir = tempStateDir().'/nested-locks';
    $blocker = tempnam(sys_get_temp_dir(), 'arazzo_lock_blocker_');

    try {
        $lock = new FileLockStrategy($lockDir);

        if (PHP_OS_FAMILY !== 'Windows') {
            clearstatcache(true, $lockDir);
            expect(fileperms($lockDir) & 0777)->toBe(0700);
        }

        $lock->acquire('perm-key', 5, function () use ($lockDir): void {
            $files = glob($lockDir.'/*.lock') ?: [];
            expect($files)->toHaveCount(1);

            if (PHP_OS_FAMILY !== 'Windows') {
                clearstatcache(true, $files[0]);
                expect(fileperms($files[0]) & 0777)->toBe(0600);
            }
        });

        expect(glob($lockDir.'/*.lock'))->toBe([]);

        // Directory creation failure must throw LockException instead of silently succeeding.
        expect(fn () => new FileLockStrategy($blocker.'/cannot-create'))
            ->toThrow(LockException::class);
    } finally {
        array_map('unlink', glob($lockDir.'/*') ?: []);
        @rmdir($lockDir);
        @rmdir(dirname($lockDir));
        if (is_string($blocker) && is_file($blocker)) {
            @unlink($blocker);
        }
    }
});

it('throws LockException when lock file cannot be opened and returns false on tryAcquire', function (): void {
    $lockDir = tempStateDir();
    $lock = new FileLockStrategy($lockDir);

    // Remove the directory after construction so lock file open fails.
    @rmdir($lockDir);

    expect(fn () => $lock->acquire('k', 5, static fn (): bool => true))
        ->toThrow(LockException::class)
        ->and($lock->tryAcquire('k', 5))->toBeFalse();
});
