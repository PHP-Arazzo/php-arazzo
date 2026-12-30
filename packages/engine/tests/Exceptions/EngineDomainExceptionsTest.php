<?php

declare(strict_types=1);

use Alama\Arazzo\Contracts\Support\Exceptions\ArazzoException;
use Alama\Arazzo\Engine\Exceptions\ExecutionException;
use Alama\Arazzo\Engine\Exceptions\InvalidRetryPolicyException;
use Alama\Arazzo\Engine\Exceptions\LockException;
use Alama\Arazzo\Engine\Exceptions\ParameterResolutionException;
use Alama\Arazzo\Engine\Exceptions\StateStoreException;
use Alama\Arazzo\Engine\Exceptions\TelemetrySetupException;
use Alama\Arazzo\Engine\Exceptions\TypeCastException;
use Alama\Arazzo\Runtime\Infrastructure\FileLockStrategy;
use Alama\Arazzo\Runtime\State\FileStateStore;

test('engine domain exception factories construct typed exceptions', function (): void {
    expect(ExecutionException::subWorkflowNotFound('child')->getMessage())->toContain('child')
        ->and(ExecutionException::messageFactoryMissing('s1')->getMessage())->toContain('s1')
        ->and(ExecutionException::unresolvableChannelTarget('s1', '/chan')->getMessage())->toContain('/chan')
        ->and(ExecutionException::noExecutorRegistry()->getMessage())->toContain('executor registry')
        ->and(ExecutionException::noSupportingExecutor('s1')->getMessage())->toContain('s1')
        ->and(ExecutionException::suspendedInSyncMode('s1')->getMessage())->toContain('s1')
        ->and(InvalidRetryPolicyException::nonPositiveMaxAttempts())->toBeInstanceOf(InvalidArgumentException::class)
        ->and(InvalidRetryPolicyException::invalidBackoffMultiplier()->getMessage())->toContain('backoffMultiplier')
        ->and(TypeCastException::toInteger())->toBeInstanceOf(InvalidArgumentException::class)
        ->and(TypeCastException::toFloat()->getMessage())->toContain('float')
        ->and(TypeCastException::toBoolean()->getMessage())->toContain('boolean')
        ->and(TypeCastException::toString()->getMessage())->toContain('string')
        ->and(StateStoreException::directoryCreationFailed('/tmp/nope'))->toBeInstanceOf(ArazzoException::class)
        ->and(StateStoreException::persistFailed('exec-1')->getMessage())->toContain('exec-1')
        ->and(StateStoreException::readFailed('exec-1')->getMessage())->toContain('exec-1')
        ->and(StateStoreException::corruptState('exec-1')->getMessage())->toContain('exec-1')
        ->and(StateStoreException::deleteFailed('exec-1')->getMessage())->toContain('exec-1')
        ->and(LockException::directoryCreationFailed('/tmp/nope'))->toBeInstanceOf(ArazzoException::class)
        ->and(LockException::lockFileCreationFailed('/tmp/a.lock'))->toBeInstanceOf(ArazzoException::class)
        ->and(LockException::lockAcquisitionFailed('key-1')->getMessage())->toContain('key-1')
        ->and(LockException::reentrantLock('key-1')->getMessage())->toContain('key-1')
        ->and(TelemetrySetupException::traceFileOpenFailed('/tmp/trace.jsonl'))->toBeInstanceOf(ArazzoException::class)
        ->and(TelemetrySetupException::stdoutOpenFailed())->toBeInstanceOf(ArazzoException::class)
        ->and(ParameterResolutionException::unresolvableReference('$components.parameters.missing'))->toBeInstanceOf(ArazzoException::class);
});

test('FileStateStore and FileLockStrategy throw typed domain exceptions when filesystem paths are unwritable', function (): void {
    $unwritable = PHP_OS_FAMILY === 'Windows' ? 'CON/arazzo-cannot-create-dir' : '/dev/null/arazzo-cannot-create-dir';
    expect(fn () => new FileStateStore($unwritable))
        ->toThrow(StateStoreException::class);

    $unwritableLock = PHP_OS_FAMILY === 'Windows' ? 'CON/arazzo-cannot-create-lock' : '/dev/null/arazzo-cannot-create-lock';
    expect(fn () => new FileLockStrategy($unwritableLock))
        ->toThrow(LockException::class);

    $ephemeralLockDir = sys_get_temp_dir().'/arazzo-lock-ephemeral-'.bin2hex(random_bytes(4));
    $lock = new FileLockStrategy($ephemeralLockDir);
    @rmdir($ephemeralLockDir);
    expect(fn () => $lock->acquire('k', 5, static fn (): bool => true))
        ->toThrow(LockException::class)
        ->and($lock->tryAcquire('k', 5))->toBeFalse();
});

test('it_throws_state_store_exception_without_php_warning', function (): void {
    // Empty path triggers mkdir() warning; NUL byte triggers ValueError.
    // Both must surface as StateStoreException with zero PHP warnings.
    $invalidDirs = ['', '/tmp/arazzo'.chr(0).'bad'];
    $warnings = [];
    set_error_handler(static function ($errno, $errstr) use (&$warnings): bool {
        $warnings[] = compact('errno', 'errstr');

        return true;
    });

    try {
        foreach ($invalidDirs as $invalidDir) {
            expect(fn () => new FileStateStore($invalidDir))->toThrow(StateStoreException::class);
        }
        expect($warnings)->toBeEmpty();
    } finally {
        restore_error_handler();
    }
});
