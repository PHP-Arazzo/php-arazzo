<?php

declare(strict_types=1);

/**
 * Release-hygiene checks for root and per-package MIT license metadata and
 * split-repository README license links (#514).
 */
test('it_ships_valid_mit_license_in_root_and_all_packages', function (): void {
    $repoRoot = dirname(__DIR__, 4);
    $rootLicensePath = $repoRoot.'/LICENSE.md';

    expect(is_file($rootLicensePath))->toBeTrue('Root LICENSE.md is missing.');

    $rootLicense = str_replace("\r\n", "\n", (string) file_get_contents($rootLicensePath));

    expect(trim($rootLicense))->not->toBe('')
        ->and($rootLicense)->toContain('The MIT License (MIT)')
        ->and($rootLicense)->toContain('Permission is hereby granted, free of charge')
        ->and($rootLicense)->not->toContain(':vendor_name')
        ->and($rootLicense)->not->toContain('author@domain.com')
        ->and(preg_match('/^Copyright \(c\) \d{4} .+$/m', $rootLicense))->toBe(1);

    $packageDirs = glob($repoRoot.'/packages/*', GLOB_ONLYDIR) ?: [];
    sort($packageDirs);

    expect($packageDirs)->not->toBeEmpty();

    $violations = [];

    foreach ($packageDirs as $packageDir) {
        $slug = basename($packageDir);
        $licensePath = $packageDir.'/LICENSE.md';

        if (!is_file($licensePath)) {
            $violations[] = sprintf('packages/%s/LICENSE.md is missing', $slug);

            continue;
        }

        $packageLicense = str_replace("\r\n", "\n", (string) file_get_contents($licensePath));

        if (trim($packageLicense) === '') {
            $violations[] = sprintf('packages/%s/LICENSE.md is empty', $slug);

            continue;
        }

        if (str_contains($packageLicense, ':vendor_name') || str_contains($packageLicense, 'author@domain.com')) {
            $violations[] = sprintf('packages/%s/LICENSE.md contains template placeholder text', $slug);
        }

        if (!str_contains($packageLicense, 'The MIT License (MIT)')) {
            $violations[] = sprintf('packages/%s/LICENSE.md does not contain MIT license header', $slug);
        }

        if ($packageLicense !== $rootLicense) {
            $violations[] = sprintf('packages/%s/LICENSE.md diverges from root LICENSE.md', $slug);
        }
    }

    expect($violations)->toBe([]);
});

test('it_links_local_license_in_every_package_readme', function (): void {
    $repoRoot = dirname(__DIR__, 4);
    $readmes = glob($repoRoot.'/packages/*/README.md') ?: [];
    sort($readmes);

    expect($readmes)->not->toBeEmpty();

    $violations = [];
    $checkedLinks = 0;

    foreach ($readmes as $readmePath) {
        $packageDir = dirname($readmePath);
        $slug = basename($packageDir);
        $contents = (string) file_get_contents($readmePath);

        if (str_contains($contents, '../../LICENSE.md')) {
            $violations[] = sprintf('packages/%s/README.md still references ../../LICENSE.md', $slug);
        }

        preg_match_all('/\]\(([^)]+)\)/', $contents, $matches);

        foreach ($matches[1] as $target) {
            $normalizedTarget = trim($target);

            if (preg_match('/(?:^|\/)LICENSE(?:\.md)?(?:#.*)?$/i', $normalizedTarget) !== 1) {
                continue;
            }

            $checkedLinks++;

            if ($normalizedTarget !== './LICENSE.md' && $normalizedTarget !== 'LICENSE.md') {
                $violations[] = sprintf(
                    'packages/%s/README.md links license to "%s" instead of local LICENSE.md',
                    $slug,
                    $normalizedTarget,
                );

                continue;
            }

            if (!is_file($packageDir.'/LICENSE.md')) {
                $violations[] = sprintf(
                    'packages/%s/README.md links to %s but packages/%s/LICENSE.md does not exist',
                    $slug,
                    $normalizedTarget,
                    $slug,
                );
            }
        }
    }

    expect($checkedLinks)->toBeGreaterThanOrEqual(count($readmes))
        ->and($violations)->toBe([]);
});

test('it_declares_core_umbrella_library_scope_and_excludes_phpstan_from_production_autoload', function (): void {
    $repoRoot = dirname(__DIR__, 4);
    $coreDir = $repoRoot.'/packages/core';
    /** @var array{type?: string, require?: array<string, string>, suggest?: array<string, string>, autoload?: array{psr-4?: array<string, string>, files?: list<string>}, autoload-dev?: array{psr-4?: array<string, string>}} $manifest */
    $manifest = json_decode((string) file_get_contents($coreDir.'/composer.json'), true, 512, JSON_THROW_ON_ERROR);

    $srcPhpFiles = glob($coreDir.'/src/*.php') ?: [];
    sort($srcPhpFiles);
    $srcFileNames = array_map('basename', $srcPhpFiles);

    // packages/core/src ships real PHP entry-point classes, so type MUST stay "library" (#513).
    expect($srcFileNames)->toContain('Arazzo.php')
        ->and($srcFileNames)->toContain('ArazzoFactory.php')
        ->and($srcFileNames)->toContain('functions.php')
        ->and($manifest['type'] ?? null)->toBe('library');

    $requiredPackages = array_keys($manifest['require'] ?? []);
    $suggestedPackages = array_keys($manifest['suggest'] ?? []);

    expect($requiredPackages)->toContain(
        'php-arazzo/arazzo-contracts',
        'php-arazzo/arazzo-document',
        'php-arazzo/arazzo-engine',
        'php-arazzo/arazzo-expression',
        'php-arazzo/arazzo-protocol-asyncapi',
        'php-arazzo/arazzo-protocol-http',
        'php-arazzo/arazzo-runner',
        'php-arazzo/arazzo-sources',
        'guzzlehttp/guzzle',
        'guzzlehttp/psr7',
    )->and($suggestedPackages)->toContain(
        'php-arazzo/arazzo-protocol-mqtt',
        'php-arazzo/arazzo-protocol-rpc',
        'php-arazzo/arazzo-protocol-soap',
    );

    $prodPsr4 = $manifest['autoload']['psr-4'] ?? [];
    $devPsr4 = $manifest['autoload-dev']['psr-4'] ?? [];

    expect($prodPsr4)->toHaveKey('Alama\\Arazzo\\', 'src/')
        ->and($prodPsr4)->not->toHaveKey('Arazzo\\PHPStan\\Rules\\')
        ->and($devPsr4)->toHaveKey('Arazzo\\PHPStan\\Rules\\', 'phpstan/rules/');
});
