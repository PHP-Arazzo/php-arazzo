<?php

declare(strict_types=1);

namespace Alama\Arazzo\Tests\Resolution\Fetchers;

use Alama\Arazzo\Sources\Exceptions\SourceFetchException;
use Alama\Arazzo\Sources\Policy\FetchPolicy;
use Alama\Arazzo\Sources\Resolver\Fetchers\LocalFetcher;

$tempDir = null;

beforeEach(function () use (&$tempDir): void {
    $tempDir = sys_get_temp_dir().'/arazzo-local-fetcher-test-'.uniqid('', true);
    mkdir($tempDir);
    $this->tempDir = $tempDir;
});

afterEach(function (): void {
    foreach (glob($this->tempDir.'/*') ?: [] as $file) {
        unlink($file);
    }
    rmdir($this->tempDir);
});

it('fetches a local file by relative path', function (): void {
    file_put_contents($this->tempDir.'/test.json', '{"test": true}');

    $fetcher = new LocalFetcher();
    $content = $fetcher->fetch('test.json', $this->tempDir);

    expect($content)->toBe('{"test": true}');
});

it('fetches a local file by absolute path', function (): void {
    $absPath = $this->tempDir.'/abs.json';
    file_put_contents($absPath, '{"abs": 1}');

    $fetcher = new LocalFetcher(FetchPolicy::default()->withAllowAbsoluteLocalPaths(true));
    $content = $fetcher->fetch($absPath, '');

    expect($content)->toBe('{"abs": 1}');
});

it('throws SourceFetchException on missing local file', function (): void {
    $fetcher = new LocalFetcher();
    $fetcher->fetch('missing.json', $this->tempDir);
})->throws(SourceFetchException::class);

it('rejects an absolute path by default unless absolute local paths are opted in', function (): void {
    $fetcher = new LocalFetcher();
    $fetcher->fetch('/etc/passwd', '');
})->throws(SourceFetchException::class);

it('rejects a file:// URI by default unless absolute local paths are opted in', function (): void {
    $fetcher = new LocalFetcher();
    $fetcher->fetch('file:///etc/passwd', '');
})->throws(SourceFetchException::class);
