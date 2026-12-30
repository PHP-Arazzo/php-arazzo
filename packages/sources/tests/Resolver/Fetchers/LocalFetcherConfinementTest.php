<?php

declare(strict_types=1);

namespace Alama\Arazzo\Tests\Sources\Resolver\Fetchers;

use Alama\Arazzo\Sources\Exceptions\LocalFetchSafetyException;
use Alama\Arazzo\Sources\Exceptions\SourceFetchException;
use Alama\Arazzo\Sources\Policy\FetchPolicy;
use Alama\Arazzo\Sources\Resolver\Fetchers\LocalFetcher;

$tempDir = null;
$outsideDir = null;

beforeEach(function () use (&$tempDir, &$outsideDir): void {
    $tempDir = sys_get_temp_dir().'/arazzo-lf-confinement-'.uniqid('', true);
    $outsideDir = sys_get_temp_dir().'/arazzo-lf-outside-'.uniqid('', true);
    mkdir($tempDir);
    mkdir($outsideDir);
    $this->tempDir = $tempDir;
    $this->outsideDir = $outsideDir;
});

afterEach(function (): void {
    foreach ([$this->tempDir, $this->outsideDir] as $dir) {
        foreach (glob($dir.'/*') ?: [] as $entry) {
            @unlink($entry);
        }
        @rmdir($dir);
    }
});

it('fetches a relative file inside an allowed base dir', function (): void {
    file_put_contents($this->tempDir.'/allowed.json', '{"ok": true}');

    $policy = FetchPolicy::default()->withAllowedBaseDirs([$this->tempDir]);
    $fetcher = new LocalFetcher($policy);

    expect($fetcher->fetch('allowed.json', $this->tempDir))->toBe('{"ok": true}');
});

it('rejects parent-directory traversal outside the allowed base dir', function (): void {
    file_put_contents($this->outsideDir.'/secret.json', '{"s": 1}');

    $policy = FetchPolicy::default()->withAllowedBaseDirs([$this->tempDir]);
    $fetcher = new LocalFetcher($policy);

    $fetcher->fetch('../'.basename($this->outsideDir).'/secret.json', $this->tempDir);
})->throws(SourceFetchException::class);

it('rejects a symlink that points outside the allowed base dir', function (): void {
    $target = $this->outsideDir.'/target.txt';
    file_put_contents($target, 'outside');
    symlink($target, $this->tempDir.'/link.txt');

    $policy = FetchPolicy::default()->withAllowedBaseDirs([$this->tempDir]);
    $fetcher = new LocalFetcher($policy);

    $fetcher->fetch('link.txt', $this->tempDir);
})->throws(SourceFetchException::class);

it('rejects an absolute path when allowed base dirs are set and absolute paths are not allowed', function (): void {
    file_put_contents($this->tempDir.'/in.bin', 'inside');

    $policy = FetchPolicy::default()->withAllowedBaseDirs([$this->tempDir]);
    $fetcher = new LocalFetcher($policy);

    $fetcher->fetch($this->tempDir.'/in.bin', '');
})->throws(SourceFetchException::class);

it('allows an absolute path inside an allowed base dir when absolute local paths are opted in', function (): void {
    file_put_contents($this->tempDir.'/in.bin', 'inside');

    $policy = FetchPolicy::default()
        ->withAllowedBaseDirs([$this->tempDir])
        ->withAllowAbsoluteLocalPaths(true);
    $fetcher = new LocalFetcher($policy);

    expect($fetcher->fetch($this->tempDir.'/in.bin', ''))->toBe('inside');
});

it('rejects a file:// URI outside the allowed base dirs', function (): void {
    $policy = FetchPolicy::default()->withAllowedBaseDirs([$this->tempDir]);
    $fetcher = new LocalFetcher($policy);

    $fetcher->fetch('file:///etc/passwd', '');
})->throws(SourceFetchException::class);

it('fetches a relative file within basePath by default', function (): void {
    file_put_contents($this->tempDir.'/ok.json', '{"ok": true}');

    $fetcher = new LocalFetcher();

    expect($fetcher->fetch('ok.json', $this->tempDir))->toBe('{"ok": true}');
});

it('rejects /etc/passwd and file:///etc/passwd by default', function (): void {
    $fetcher = new LocalFetcher();

    expect(fn () => $fetcher->fetch('/etc/passwd', ''))
        ->toThrow(LocalFetchSafetyException::class, 'Absolute local path is not permitted');
    expect(fn () => $fetcher->fetch('file:///etc/passwd', ''))
        ->toThrow(LocalFetchSafetyException::class, 'Absolute local path is not permitted');
});

it('reads an absolute file when basePath is empty and absolute local paths are opted in', function (): void {
    $abs = $this->tempDir.'/abs.json';
    file_put_contents($abs, '{"abs": true}');

    $fetcher = new LocalFetcher(FetchPolicy::default()->withAllowAbsoluteLocalPaths(true));

    expect($fetcher->fetch($abs, ''))->toBe('{"abs": true}');
});

it('rejects a local path when the file scheme is disallowed', function (): void {
    file_put_contents($this->tempDir.'/ok.json', '{"ok": true}');

    $policy = FetchPolicy::remoteOnly();
    $fetcher = new LocalFetcher($policy);

    $fetcher->fetch('ok.json', $this->tempDir);
})->throws(SourceFetchException::class);

it('rejects a file:// URI when the file scheme is disallowed', function (): void {
    $policy = FetchPolicy::remoteOnly();
    $fetcher = new LocalFetcher($policy);

    $fetcher->fetch('file:///etc/passwd', '');
})->throws(SourceFetchException::class);

it('rejects a file larger than maxBytes without leaking its contents', function (): void {
    file_put_contents($this->tempDir.'/big.txt', str_repeat('x', 100));

    $policy = FetchPolicy::default()->withMaxBytes(10);
    $fetcher = new LocalFetcher($policy);

    $fetcher->fetch('big.txt', $this->tempDir);
})->throws(SourceFetchException::class, 'bytes');

it('reads a file exactly at maxBytes', function (): void {
    file_put_contents($this->tempDir.'/exact.txt', '0123456789');

    $policy = FetchPolicy::default()->withMaxBytes(10);
    $fetcher = new LocalFetcher($policy);

    expect($fetcher->fetch('exact.txt', $this->tempDir))->toBe('0123456789');
});

it('reads a file under maxBytes', function (): void {
    file_put_contents($this->tempDir.'/small.txt', 'hi');

    $policy = FetchPolicy::default()->withMaxBytes(100);
    $fetcher = new LocalFetcher($policy);

    expect($fetcher->fetch('small.txt', $this->tempDir))->toBe('hi');
});

it('asserts no secret payload leaks from an oversized file error message', function (): void {
    $secret = 'SECRET_PAYLOAD_DO_NOT_LEAK';
    file_put_contents($this->tempDir.'/big.txt', str_repeat($secret, 10));

    $policy = FetchPolicy::default()->withMaxBytes(20);
    $fetcher = new LocalFetcher($policy);

    try {
        $fetcher->fetch('big.txt', $this->tempDir);
    } catch (SourceFetchException $e) {
        expect($e->getMessage())->not->toContain($secret);

        return;
    }

    expect(true)->toBeFalse();
});

it('rejects sibling prefix collision outside allowed base dir', function (): void {
    $collisionDir = $this->tempDir.'-evil';
    mkdir($collisionDir);
    file_put_contents($collisionDir.'/secret.json', '{"s": 1}');

    try {
        $policy = FetchPolicy::default()->withAllowedBaseDirs([$this->tempDir]);
        $fetcher = new LocalFetcher($policy);

        // $this->tempDir and $collisionDir share a prefix; traversal must be rejected.
        expect(fn () => $fetcher->fetch('../'.basename($collisionDir).'/secret.json', $this->tempDir))
            ->toThrow(LocalFetchSafetyException::class, 'outside allowed base directories');
    } finally {
        @unlink($collisionDir.'/secret.json');
        @rmdir($collisionDir);
    }
});

it('rejects a dangling symlink inside allowed base dirs', function (): void {
    symlink($this->outsideDir.'/nonexistent.txt', $this->tempDir.'/dangling.txt');

    $policy = FetchPolicy::default()->withAllowedBaseDirs([$this->tempDir]);
    $fetcher = new LocalFetcher($policy);

    $fetcher->fetch('dangling.txt', $this->tempDir);
})->throws(LocalFetchSafetyException::class, 'outside allowed base directories');

it('rejects null byte in path or basePath instead of throwing ValueError', function (): void {
    $policy = FetchPolicy::default()->withAllowedBaseDirs([$this->tempDir]);
    $fetcher = new LocalFetcher($policy);

    expect(fn () => $fetcher->fetch("allowed.json\0", $this->tempDir))
        ->toThrow(LocalFetchSafetyException::class, 'Null byte');
    expect(fn () => $fetcher->fetch('allowed.json', $this->tempDir."\0"))
        ->toThrow(LocalFetchSafetyException::class, 'Null byte');
});

it('rejects percent-encoded null byte in file:// URI instead of throwing ValueError', function (): void {
    $policy = FetchPolicy::default()
        ->withAllowedBaseDirs([$this->tempDir])
        ->withAllowAbsoluteLocalPaths(true);
    $fetcher = new LocalFetcher($policy);

    $fetcher->fetch('file:///tmp/a%00.json', '');
})->throws(LocalFetchSafetyException::class, 'Null byte');

it('fails closed when allowedBaseDirs contains a non-existent directory', function (): void {
    $policy = FetchPolicy::default()->withAllowedBaseDirs(['/nonexistent-dir-'.uniqid()]);
    $fetcher = new LocalFetcher($policy);

    $fetcher->fetch('etc/passwd', '/');
})->throws(LocalFetchSafetyException::class, 'outside allowed base directories');

it('fails closed when allowedBaseDirs is empty or whitespace strings and cannot read CWD', function (): void {
    $cwd = getcwd();
    expect($cwd)->toBeString();

    $emptyFetcher = new LocalFetcher(FetchPolicy::default()->withAllowedBaseDirs(['']));
    expect(fn () => $emptyFetcher->fetch('composer.json', (string) $cwd))
        ->toThrow(LocalFetchSafetyException::class, 'outside allowed base directories');

    $whitespaceFetcher = new LocalFetcher(FetchPolicy::default()->withAllowedBaseDirs(['   ']));
    expect(fn () => $whitespaceFetcher->fetch('composer.json', (string) $cwd))
        ->toThrow(LocalFetchSafetyException::class, 'outside allowed base directories');
});

it('rejects file:// and uppercase FILE:// URIs when allowAbsolute is false', function (): void {
    $policy = FetchPolicy::default()->withAllowedBaseDirs([$this->tempDir]);
    $fetcher = new LocalFetcher($policy);

    expect(fn () => $fetcher->fetch('file://'.$this->tempDir.'/allowed.json', ''))
        ->toThrow(LocalFetchSafetyException::class, 'Absolute local path is not permitted');
    expect(fn () => $fetcher->fetch('FILE:///etc/passwd', ''))
        ->toThrow(LocalFetchSafetyException::class, 'Absolute local path is not permitted');
});

it('enforces RFC 8089 authority and percent-decoding rules on file:// URIs when opted in', function (): void {
    file_put_contents($this->tempDir.'/hello world.json', '{"space": true}');

    $policy = FetchPolicy::default()
        ->withAllowedBaseDirs([$this->tempDir])
        ->withAllowAbsoluteLocalPaths(true);
    $fetcher = new LocalFetcher($policy);

    // Non-localhost authority is rejected as invalid file URI
    expect(fn () => $fetcher->fetch('file://evil.example/etc/passwd', ''))
        ->toThrow(LocalFetchSafetyException::class, 'Invalid or non-local file URI');

    // file://localhost pointing outside allowedBaseDirs is rejected by confinement
    expect(fn () => $fetcher->fetch('file://localhost/etc/passwd', ''))
        ->toThrow(LocalFetchSafetyException::class, 'outside allowed base directories');

    // Percent-encoded traversal is decoded and rejected by confinement
    expect(fn () => $fetcher->fetch('file://'.$this->tempDir.'/%2e%2e/'.basename($this->outsideDir).'/secret.json', ''))
        ->toThrow(LocalFetchSafetyException::class, 'outside allowed base directories');

    // Legitimate file://localhost and %20 encoded path within allowedBaseDirs succeed
    expect($fetcher->fetch('file://localhost'.$this->tempDir.'/hello%20world.json', ''))
        ->toBe('{"space": true}');
});

it('rejects directory fetches both via relative dot and absolute path', function (): void {
    $confinedFetcher = new LocalFetcher(FetchPolicy::default()->withAllowedBaseDirs([$this->tempDir]));
    expect(fn () => $confinedFetcher->fetch('.', $this->tempDir))
        ->toThrow(SourceFetchException::class);

    $absoluteFetcher = new LocalFetcher(FetchPolicy::default()->withAllowAbsoluteLocalPaths(true));
    expect(fn () => $absoluteFetcher->fetch($this->tempDir, ''))
        ->toThrow(SourceFetchException::class);
});

it('rejects http:// basePath SSRF bypass via LocalFetcher', function (): void {
    $policy = FetchPolicy::default();
    $fetcher = new LocalFetcher($policy);

    $fetcher->fetch('iam', 'http://169.254.169.254/latest/meta-data/');
})->throws(SourceFetchException::class);
