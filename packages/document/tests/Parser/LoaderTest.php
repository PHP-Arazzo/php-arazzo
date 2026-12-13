<?php

declare(strict_types=1);

namespace Alama\Arazzo\Tests\Document\Parser;

use Alama\Arazzo\Document\Parser\DecodePolicy;
use Alama\Arazzo\Document\Parser\Exceptions\LoaderException;
use Alama\Arazzo\Document\Parser\Exceptions\MaxBytesExceededException;
use Alama\Arazzo\Document\Parser\Loader;

/**
 * Stream wrapper that tracks opens and total bytes read for bounded-read assertions.
 */
final class BoundedProbeStream
{
    public mixed $context = null;

    public static int $reportedSize = 0;

    public static int $totalAvailable = 0;

    public static int $openCount = 0;

    public static int $bytesRead = 0;

    private int $position = 0;

    public static function reset(int $reportedSize, int $totalAvailable): void
    {
        self::$reportedSize = $reportedSize;
        self::$totalAvailable = $totalAvailable;
        self::$openCount = 0;
        self::$bytesRead = 0;
    }

    public function stream_open(string $path, string $mode, int $options, ?string &$openedPath): bool
    {
        self::$openCount++;
        $this->position = 0;

        return true;
    }

    public function stream_read(int $count): string
    {
        $remaining = self::$totalAvailable - $this->position;
        if ($remaining <= 0) {
            return '';
        }

        $len = min($count, $remaining);
        $this->position += $len;
        self::$bytesRead += $len;

        return str_repeat('a', $len);
    }

    public function stream_eof(): bool
    {
        return $this->position >= self::$totalAvailable;
    }

    /** @return array<string, int> */
    public function url_stat(string $path, int $flags): array
    {
        return [
            'mode' => 0100644,
            'size' => self::$reportedSize,
        ];
    }
}

beforeEach(function (): void {
    if (!in_array('boundedprobe', stream_get_wrappers(), true)) {
        stream_wrapper_register('boundedprobe', BoundedProbeStream::class);
    }
});

it('enforces max bytes before reading entire file', function (): void {
    $loader = Loader::defineDecodePolicy(DecodePolicy::default()->withMaxBytes(64));

    // 1. Pre-read filesize() check rejects oversized files without opening or reading any bytes.
    BoundedProbeStream::reset(reportedSize: 1_000_000, totalAvailable: 1_000_000);
    try {
        $loader->load('boundedprobe://oversized.yaml');
        test()->fail('Expected LoaderException for oversized file');
    } catch (LoaderException $e) {
        expect($e->getMessage())->toContain('maxBytes')
            ->and($e->getPrevious())->toBeInstanceOf(MaxBytesExceededException::class)
            ->and(BoundedProbeStream::$openCount)->toBe(0)
            ->and(BoundedProbeStream::$bytesRead)->toBe(0);
    }

    // 2. Bounded read caps I/O when filesize() reports 0 (e.g. non-regular / growing stream).
    BoundedProbeStream::reset(reportedSize: 0, totalAvailable: 100_000);
    try {
        $loader->load('boundedprobe://streaming.yaml');
        test()->fail('Expected LoaderException for oversized stream');
    } catch (LoaderException $e) {
        expect($e->getMessage())->toContain('maxBytes')
            ->and($e->getPrevious())->toBeInstanceOf(MaxBytesExceededException::class)
            ->and(BoundedProbeStream::$openCount)->toBe(1)
            ->and(BoundedProbeStream::$bytesRead)->toBeLessThan(BoundedProbeStream::$totalAvailable);
    }

    // 3. Real temporary file on disk exceeding maxBytes is rejected cleanly.
    $tmp = tempnam(sys_get_temp_dir(), 'arz607_').'.yaml';
    file_put_contents($tmp, "arazzo: '1.1.0'\ninfo:\n  title: ".str_repeat('x', 200)."\n  version: '1.0'\nworkflows: []\n");
    try {
        expect(fn () => $loader->load($tmp))
            ->toThrow(LoaderException::class, 'maxBytes');
    } finally {
        @unlink($tmp);
    }
});

it('loads a file whose exact byte length equals maxBytes', function (): void {
    $yaml = "arazzo: '1.1.0'\ninfo:\n  title: ok\n  version: '1'\nworkflows: []\n";
    $tmp = tempnam(sys_get_temp_dir(), 'arz607_exact_').'.yaml';
    file_put_contents($tmp, $yaml);

    try {
        $loader = Loader::defineDecodePolicy(DecodePolicy::default()->withMaxBytes(strlen($yaml)));
        $raw = $loader->load($tmp);

        expect($raw->data['arazzo'])->toBe('1.1.0')
            ->and($raw->data['info']['title'])->toBe('ok');
    } finally {
        @unlink($tmp);
    }
});

it('rejects negative maxBytes without throwing a PHP ValueError', function (): void {
    $tmp = tempnam(sys_get_temp_dir(), 'arz607_neg_').'.yaml';
    file_put_contents($tmp, "arazzo: '1.1.0'\n");

    try {
        $loader = Loader::defineDecodePolicy(DecodePolicy::default()->withMaxBytes(-1));
        expect(fn () => $loader->load($tmp))
            ->toThrow(LoaderException::class, 'maxBytes');
    } finally {
        @unlink($tmp);
    }
});
