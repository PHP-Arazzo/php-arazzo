<?php

declare(strict_types=1);

test('it_keeps_all_12_packages_free_of_illuminate_imports', function (): void {
    $root = dirname(__DIR__, 4);
    $packageSrcDirs = glob($root.'/packages/*/src', GLOB_ONLYDIR) ?: [];
    sort($packageSrcDirs);

    expect($packageSrcDirs)->toHaveCount(12, 'expected all 12 publishable packages to expose a src/ directory');

    $fileCount = 0;
    $violations = [];

    foreach ($packageSrcDirs as $srcDir) {
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($srcDir, FilesystemIterator::SKIP_DOTS),
        );

        foreach ($iterator as $file) {
            if (!$file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }

            $fileCount++;

            $contents = (string) file_get_contents($file->getPathname());

            if (preg_match('/^\s*use\s+(?:(?:function|const)\s+)?\\\\?(Illuminate\\\\|Drupal\\\\)/m', $contents) === 1
                || preg_match('/^namespace\s+.*Laravel;/m', $contents) === 1) {
                $violations[] = str_replace($root.'/', '', (string) $file->getPathname());
            }
        }
    }

    // Non-empty guard: if the glob or src/ layout changed, the scan must not
    // silently pass on zero files.
    expect($fileCount)->toBeGreaterThan(400, "expected >400 PHP files across 12 packages, scanned {$fileCount}");
    expect($violations)->toBe([], 'framework imports found: '.implode(', ', $violations));
});
