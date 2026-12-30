<?php

declare(strict_types=1);

use Alama\Arazzo\Engine\Exceptions\StateStoreException;
use Alama\Arazzo\Runtime\State\FileStateStore;
use Alama\Arazzo\Runtime\State\InMemoryStateStore;

it('persists, loads, and deletes execution state as JSON files', function (): void {
    $store = new FileStateStore(tempStateDir());

    $store->save('exec/1:a', ['steps' => ['s1' => ['statusCode' => 200]], 'falsy' => false, 'zero' => 0]);

    $loaded = $store->load('exec/1:a');
    expect($loaded)->not->toBeNull()
        ->and($loaded['steps']['s1']['statusCode'])->toBe(200)
        ->and($loaded['falsy'])->toBeFalse()
        ->and($loaded['zero'])->toBe(0);

    $store->delete('exec/1:a');
    expect($store->load('exec/1:a'))->toBeNull();
});

it('returns null for unknown executions and ignores TTL by design', function (): void {
    $store = new FileStateStore(tempStateDir());

    expect($store->load('missing'))->toBeNull();

    $store->save('e1', ['ok' => true], ttlSeconds: 1); // CLI resume must outlive any TTL
    expect($store->load('e1')['ok'])->toBeTrue();
});

it('sanitizes hostile execution ids into safe filenames', function (): void {
    $dir = tempStateDir();
    $store = new FileStateStore($dir);

    $store->save('../../etc/passwd', ['x' => 1]);

    $path = $store->path('../../etc/passwd');
    expect(file_exists(dirname($dir, 2).'/passwd.json'))->toBeFalse()
        ->and(dirname($path))->toBe($dir)
        ->and(str_contains($path, '/../'))->toBeFalse()
        ->and($store->load('../../etc/passwd'))->not->toBeNull();
});

it('keeps in-memory state process-local and simple', function (): void {
    $store = new InMemoryStateStore();

    $store->save('exec_1', ['n' => 5]);
    expect($store->load('exec_1')['n'])->toBe(5);

    $store->delete('exec_1');
    expect($store->load('exec_1'))->toBeNull();
});

it('writes atomically, prevents id collisions, and throws on corrupt json', function (): void {
    $dir = tempStateDir();
    $store = new FileStateStore($dir);

    try {
        $store->save('tenant/1', ['tenant' => 'slash', 'version' => 1]);
        $store->save('tenant_1', ['tenant' => 'underscore', 'version' => 1]);

        expect($store->path('tenant/1'))->not->toBe($store->path('tenant_1'))
            ->and($store->load('tenant/1'))->toBe(['tenant' => 'slash', 'version' => 1])
            ->and($store->load('tenant_1'))->toBe(['tenant' => 'underscore', 'version' => 1]);

        // Atomic overwrite on an existing target leaves no orphaned temp files.
        $store->save('tenant/1', ['tenant' => 'slash', 'version' => 2]);
        expect($store->load('tenant/1'))->toBe(['tenant' => 'slash', 'version' => 2])
            ->and(glob($dir.'/*'))->toHaveCount(2);

        // Truncated / malformed JSON throws StateStoreException instead of silently returning null.
        file_put_contents($store->path('tenant/1'), '{"tenant": "slash"');
        expect(fn () => $store->load('tenant/1'))
            ->toThrow(StateStoreException::class);

        // Non-object JSON (list or scalar) throws StateStoreException instead of silently returning null.
        file_put_contents($store->path('tenant_1'), '[1, 2, 3]');
        expect(fn () => $store->load('tenant_1'))
            ->toThrow(StateStoreException::class);

        file_put_contents($store->path('tenant_1'), '42');
        expect(fn () => $store->load('tenant_1'))
            ->toThrow(StateStoreException::class);
    } finally {
        array_map('unlink', glob($dir.'/*') ?: []);
        @rmdir($dir);
    }
});

it('encodes Windows reserved names, case-distinct ids, and empty id without collisions', function (): void {
    $dir = tempStateDir();
    $store = new FileStateStore($dir);

    try {
        $ids = ['CON', 'NUL', 'PRN', 'AUX', 'COM1', 'LPT1', 'Tenant', 'tenant', ''];
        $paths = [];

        foreach ($ids as $index => $id) {
            $store->save($id, ['id' => $id, 'index' => $index]);
            $path = $store->path($id);
            $paths[] = $path;

            expect(dirname($path))->toBe($dir)
                ->and(basename($path))->not->toMatch('/^(CON|NUL|PRN|AUX|COM\d|LPT\d)\./i');
        }

        expect(array_unique($paths))->toHaveCount(count($ids));

        foreach ($ids as $index => $id) {
            expect($store->load($id))->toBe(['id' => $id, 'index' => $index]);
        }
    } finally {
        array_map('unlink', glob($dir.'/*') ?: []);
        @rmdir($dir);
    }
});

it('creates state directories and files with restricted permissions and leaves no orphaned files', function (): void {
    $dir = tempStateDir().'/nested-state';
    $store = new FileStateStore($dir);

    try {
        $store->save('perm-exec', ['ok' => true]);
        $filePath = $store->path('perm-exec');

        if (PHP_OS_FAMILY !== 'Windows') {
            clearstatcache(true, $dir);
            clearstatcache(true, $filePath);
            expect(fileperms($dir) & 0777)->toBe(0700)
                ->and(fileperms($filePath) & 0777)->toBe(0600);
        }

        expect(glob($dir.'/*'))->toBe([$filePath]);

        $store->delete('perm-exec');
        expect(glob($dir.'/*'))->toBe([]);
    } finally {
        array_map('unlink', glob($dir.'/*') ?: []);
        @rmdir($dir);
        @rmdir(dirname($dir));
    }
});

it('preserves permissions on a pre-existing state directory', function (): void {
    $dir = tempStateDir().'/existing-perms';
    mkdir($dir, 0755, true);

    if (PHP_OS_FAMILY !== 'Windows') {
        chmod($dir, 0755);
    }

    try {
        new FileStateStore($dir);

        if (PHP_OS_FAMILY !== 'Windows') {
            clearstatcache(true, $dir);
            expect(fileperms($dir) & 0777)->toBe(0755);
        }
    } finally {
        array_map('unlink', glob($dir.'/*') ?: []);
        @rmdir($dir);
    }
});

it('throws StateStoreException on persist failure when directory vanishes or payload is unencodable', function (): void {
    $dir = tempStateDir();
    $store = new FileStateStore($dir);

    try {
        expect(fn () => $store->save('bad-json', ['nan' => NAN]))
            ->toThrow(StateStoreException::class);

        @rmdir($dir);
        expect(fn () => $store->save('missing-dir', ['ok' => true]))
            ->toThrow(StateStoreException::class);
    } finally {
        if (is_dir($dir)) {
            array_map('unlink', glob($dir.'/*') ?: []);
            @rmdir($dir);
        }
    }
});
