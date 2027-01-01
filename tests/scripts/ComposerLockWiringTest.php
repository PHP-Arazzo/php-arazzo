<?php

declare(strict_types=1);

use Symfony\Component\Process\Process;

/**
 * Fitness functions for the committed composer.lock (#236, epic #27).
 *
 * #234 switched five CI jobs to `composer install` from the tracked root lock,
 * which turns a lock that no longer matches a manifest into a CI failure. The
 * pre-commit hook has to see it first — otherwise a contributor edits a
 * manifest, watches five green checks run against the already-installed
 * `vendor/`, pushes, and reads about it in a runner log.
 *
 * The detection itself is composer's own validator. What is pinned here is
 * that it is reachable as a command, that the hook invokes it, that the hook
 * fails the commit rather than warning, and that the committed lock really is
 * in sync — the last one because the hook can be bypassed with --no-verify,
 * while the test suite cannot.
 */
$repo = dirname(__DIR__, 2);

it('exposes the lock check to composer so the hook and a human can both run it', function () use ($repo): void {
    $composer = json_decode((string) file_get_contents($repo.'/composer.json'), true);

    // Both shapes of drift: the root manifest's content-hash, and a package
    // manifest the lock's snapshot no longer describes (#238).
    expect($composer['scripts']['check-lock'] ?? null)
        ->toBe([
            'composer validate --no-check-publish --check-lock',
            '@check-lock-manifests',
        ])
        ->and($composer['scripts']['check-lock-manifests'] ?? null)
        ->toBe('@php scripts/check-lock-manifests.php');
});

it('runs the lock check from the hook that guards a commit', function () use ($repo): void {
    $this->assertStringContainsString(
        'composer run check-lock',
        (string) file_get_contents($repo.'/.githooks/pre-commit'),
        '.githooks/pre-commit no longer runs the lock check',
    );
});

it('checks the package manifests on the CI job that rewrites nothing', function () use ($repo): void {
    // The hook sees a working tree, which is the right thing to guard a commit
    // with. A merge is guarded by CI, and the test matrix rewrites a package
    // manifest to change Laravel version, so the check has to run on a job that
    // installs from the lock and edits nothing (#238).
    $workflow = (string) file_get_contents($repo.'/.github/workflows/ci.yml');

    $this->assertStringContainsString(
        'composer run check-lock-manifests',
        $workflow,
        'ci.yml no longer checks the lock against the package manifests',
    );

    expect(strpos($workflow, 'composer run check-lock-manifests'))
        ->toBeLessThan((int) strpos($workflow, "\n  test:"));
});

it('fails the commit on a stale lock, naming the fix', function () use ($repo): void {
    $hook = (string) file_get_contents($repo.'/.githooks/pre-commit');

    $start = strpos($hook, 'if ! composer run check-lock; then');
    expect($start)->toBeInt();

    $rest = substr($hook, (int) $start);
    $end = strpos($rest, "\nfi");
    expect($end)->toBeInt();

    $block = substr($rest, 0, (int) $end);

    // A gate, not a warning: it exits the hook, the way the Pint and PHPStan
    // checks do, rather than carrying on to the conformance step. And it names
    // the fix, because "the lock is stale" is not actionable on its own.
    expect($block)->toContain('exit 1')
        ->toContain('composer update');
});

test('it_keeps_generating_branch_name_out_of_lock_for_all_php_arazzo_packages', function () use ($repo): void {
    $lock = json_decode((string) file_get_contents($repo.'/composer.lock'), true);
    $branchDerived = [];
    $checkedCount = 0;

    foreach (array_merge($lock['packages'], $lock['packages-dev']) as $package) {
        $name = (string) $package['name'];
        $version = (string) $package['version'];

        if (!str_starts_with($name, 'php-arazzo/')) {
            continue;
        }

        $checkedCount++;

        // `dev-main` is a fixed literal, pinned in the root manifest's path
        // repositories. Anything else beginning with `dev-` is the branch the
        // lock happened to be generated on: no other branch can satisfy it, so
        // `composer update --lock` refuses there.
        if ($version !== 'dev-main' && str_starts_with($version, 'dev-')) {
            $branchDerived[] = $name.' => '.$version;
        }
    }

    // Non-empty guard: if the lock ever stops listing the php-arazzo packages,
    // this test must fail instead of silently passing on an empty scan.
    expect($checkedCount)->toBe(13);
    expect($branchDerived)->toBe([]);
});

it('pins a version for every path repository whose package does not declare one', function () use ($repo): void {
    $composer = json_decode((string) file_get_contents($repo.'/composer.json'), true);
    $unpinned = [];
    $pinnedTwice = [];

    foreach ($composer['repositories'] as $repository) {
        if (($repository['type'] ?? null) !== 'path') {
            continue;
        }

        $manifest = json_decode(
            (string) file_get_contents($repo.'/'.$repository['url'].'/composer.json'),
            true,
        );
        $name = (string) $manifest['name'];
        $pin = $repository['options']['versions'][$name] ?? null;
        $declaresVersion = isset($manifest['version']);

        // Both at once is worse than either: composer prefers the pin, so a
        // released package would still resolve here as `dev-main`. The release
        // flow is what adds a version, so it has to drop the pin with it.
        if ($declaresVersion && $pin !== null) {
            $pinnedTwice[] = $name;

            continue;
        }

        // A declared version stays the same on every branch; without one the
        // version comes from git, and the lock records whichever branch was
        // checked out when it was last written.
        if (!$declaresVersion && $pin === null) {
            $unpinned[] = $name;
        }
    }

    expect(['unpinned' => $unpinned, 'pinned twice' => $pinnedTwice])
        ->toBe(['unpinned' => [], 'pinned twice' => []]);
});

test('it_keeps_static_version_keys_out_of_publishable_manifests', function () use ($repo): void {
    // Publishable packages must not pin a static "version" in composer.json.
    // The release flow pins versions through the root manifest's
    // `options.versions` instead (#518), so `composer validate
    // --no-check-publish` must emit no version warnings for any package.
    $manifests = glob($repo.'/packages/*/composer.json') ?: [];
    sort($manifests);
    expect($manifests)->not->toBeEmpty();

    $withVersion = [];
    foreach ($manifests as $manifestFile) {
        $manifest = json_decode((string) file_get_contents($manifestFile), true, 512, JSON_THROW_ON_ERROR);
        if (isset($manifest['version'])) {
            $withVersion[] = $manifestFile;
        }
    }

    sort($withVersion);
    expect($withVersion)->toBe([]);
});

it('forbids path repositories in subpackage manifests', function () use ($repo): void {
    // Publishable packages must not declare their own path repositories: the
    // root manifest already hosts all 11 path repositories, and a subpackage
    // manifest copied out of the monorepo has to resolve against whatever the
    // consumer provides. A hard-coded `../contracts` repository breaks that and
    // drifts the lock from the manifest (#517).
    $manifests = glob($repo.'/packages/*/composer.json') ?: [];
    sort($manifests);
    expect($manifests)->not->toBeEmpty();
    expect(count($manifests))->toBe(13);

    $withRepositories = [];
    foreach ($manifests as $manifestFile) {
        $manifest = json_decode((string) file_get_contents($manifestFile), true, 512, JSON_THROW_ON_ERROR);
        if (isset($manifest['repositories'])) {
            $withRepositories[] = $manifestFile;
        }
    }
    sort($withRepositories);
    expect($withRepositories)->toBe([]);

    // Each protocol package must still validate standalone once the relative
    // path repositories are gone — exit 0 and no "missing path repository"
    // errors.
    foreach (['protocol-asyncapi', 'protocol-http', 'protocol-mqtt', 'protocol-rpc', 'protocol-soap'] as $protocol) {
        $manifestFile = $repo.'/packages/'.$protocol.'/composer.json';
        $sandbox = sys_get_temp_dir().'/arazzo-manifest-'.bin2hex(random_bytes(4));

        try {
            mkdir($sandbox);
            copy($manifestFile, $sandbox.'/composer.json');

            $process = new Process(
                ['composer', 'validate', '--no-check-publish', '--no-check-lock'],
                $sandbox,
            );
            $process->run();

            expect($process->getExitCode())->toBe(
                0,
                'composer validate failed for '.$protocol.': '.lockCheckOutput($process),
            );
            expect(lockCheckOutput($process))->not->toContain('missing path repository');
        } finally {
            if (is_file($sandbox.'/composer.json')) {
                unlink($sandbox.'/composer.json');
            }
            if (is_dir($sandbox)) {
                rmdir($sandbox);
            }
        }
    }
});

test('it_forbids_dev_constraints_in_publishable_manifests', function () use ($repo): void {
    $manifests = glob($repo.'/packages/*/composer.json') ?: [];
    sort($manifests);
    expect(count($manifests))->toBe(13);

    $devConstraints = [];
    $devMinimumStability = [];

    foreach ($manifests as $manifestFile) {
        /** @var array{name?: string, require?: array<string, string>, 'require-dev'?: array<string, string>, 'minimum-stability'?: string} $manifest */
        $manifest = json_decode((string) file_get_contents($manifestFile), true, 512, JSON_THROW_ON_ERROR);

        foreach (['require', 'require-dev'] as $section) {
            foreach ($manifest[$section] ?? [] as $package => $constraint) {
                if (str_starts_with(strtolower($package), 'php-arazzo/') && str_contains($constraint, '@dev')) {
                    $devConstraints[] = sprintf(
                        '%s (%s): %s => %s',
                        $manifest['name'] ?? $manifestFile,
                        $section,
                        $package,
                        $constraint,
                    );
                }
            }
        }

        if (($manifest['minimum-stability'] ?? null) === 'dev') {
            $devMinimumStability[] = $manifestFile;
        }

        $process = new Process(
            ['composer', 'validate', '--no-check-publish', '--no-check-lock', '--strict', $manifestFile],
            $repo,
        );
        $process->run();

        expect($process->getExitCode())->toBe(
            0,
            'composer validate --strict failed for '.$manifestFile.': '.lockCheckOutput($process),
        );
    }

    expect($devConstraints)->toBe([])
        ->and($devMinimumStability)->toBe([]);
});

test('it_resolves_packages_under_stable_minimum_stability', function () use ($repo): void {
    $manifests = glob($repo.'/packages/*/composer.json') ?: [];
    sort($manifests);
    expect(count($manifests))->toBe(13);

    $sandbox = sys_get_temp_dir().'/arazzo-stable-min-'.bin2hex(random_bytes(4));
    mkdir($sandbox);

    try {
        $repositories = [];
        foreach ($manifests as $manifestFile) {
            /** @var array{name: string} $manifest */
            $manifest = json_decode((string) file_get_contents($manifestFile), true, 512, JSON_THROW_ON_ERROR);
            $repositories[] = [
                'type' => 'path',
                'url' => dirname($manifestFile),
                'options' => [
                    'versions' => [$manifest['name'] => '1.0.0'],
                    'symlink' => false,
                ],
            ];
        }

        file_put_contents(
            $sandbox.'/composer.json',
            json_encode([
                'name' => 'test/stable-consumer',
                'require' => ['php-arazzo/arazzo-core' => '^1.0'],
                'repositories' => $repositories,
                'minimum-stability' => 'stable',
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
        );

        $process = new Process(
            ['composer', 'update', '--dry-run', '--no-interaction', '--no-progress'],
            $sandbox,
            null,
            null,
            300,
        );
        $process->run();

        expect($process->getExitCode())->toBe(
            0,
            'composer could not resolve php-arazzo/arazzo-core under minimum-stability stable: '.lockCheckOutput($process),
        );
    } finally {
        $files = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($sandbox, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );

        foreach ($files as $file) {
            if ($file instanceof SplFileInfo) {
                $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
            }
        }

        if (is_dir($sandbox)) {
            rmdir($sandbox);
        }
    }
});

it('accepts the committed lock and rejects one the manifest no longer matches', function () use ($repo): void {
    $command = ['composer', 'validate', '--no-check-publish', '--check-lock'];

    $sandbox = sys_get_temp_dir().'/arazzo-lock-check-'.bin2hex(random_bytes(4));

    try {
        mkdir($sandbox);
        copy($repo.'/composer.json', $sandbox.'/composer.json');
        copy($repo.'/composer.lock', $sandbox.'/composer.lock');

        $inSync = lockCheckRun($sandbox, $command);
        $this->assertSame(
            0,
            $inSync->getExitCode(),
            "the committed lock does not match composer.json — run `composer update`:\n".lockCheckOutput($inSync),
        );

        // Change the root manifest without touching the lock. The constraint
        // itself is beside the point — `symfony/yaml` is already in require-dev
        // and in the lock, so nothing here is unresolvable. What fails is
        // composer's content-hash check, which it reports as a lock file error:
        // the same shape a forgotten `composer update` leaves behind.
        $manifest = json_decode((string) file_get_contents($sandbox.'/composer.json'), true);
        $manifest['require']['symfony/yaml'] = '*';
        file_put_contents(
            $sandbox.'/composer.json',
            json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES),
        );

        $stale = lockCheckRun($sandbox, $command);

        expect($stale->getExitCode())->not->toBe(0)
            ->and(lockCheckOutput($stale))->toContain('Lock file errors')
            ->and(lockCheckOutput($stale))->toContain('composer update');
    } finally {
        foreach (['composer.json', 'composer.lock'] as $file) {
            if (is_file($sandbox.'/'.$file)) {
                unlink($sandbox.'/'.$file);
            }
        }

        if (is_dir($sandbox)) {
            rmdir($sandbox);
        }
    }
});

it('keeps psr and guzzle constraints aligned across all packages', function () use ($repo): void {
    // Generic rule (#522): any dependency declared in `require` by two or
    // more publishable packages must carry the identical constraint string
    // everywhere. Divergent packages resolve to the intersection in the
    // monorepo but silently narrow what standalone consumers can install.
    // Intentional divergence belongs in $allowedDivergence, keyed by
    // package name, with a reason — an entry that no longer diverges (or
    // no longer exists) fails this test so the allowlist cannot rot.
    $allowedDivergence = [
        // 'cli' => ['some/dep'], // reason
    ];

    $manifests = glob($repo.'/packages/*/composer.json') ?: [];
    sort($manifests);
    expect($manifests)->not->toBeEmpty();

    /** @var array<string, array<string, string>> $constraints dep => package => constraint */
    $constraints = [];
    foreach ($manifests as $manifestFile) {
        /** @var array{name: string, require?: array<string, string>} $manifest */
        $manifest = json_decode((string) file_get_contents($manifestFile), true, 512, JSON_THROW_ON_ERROR);
        foreach ($manifest['require'] ?? [] as $dep => $constraint) {
            $dep = strtolower($dep);
            if ($dep === 'php') {
                continue;
            }
            $constraints[$dep][$manifest['name']] = $constraint;
        }
    }

    $violations = [];
    foreach ($constraints as $dep => $byPackage) {
        if (count($byPackage) < 2 || count(array_unique($byPackage)) === 1) {
            continue;
        }
        $divergent = array_diff_key($byPackage, array_flip($allowedDivergence[$dep] ?? []));
        if ($divergent === []) {
            continue;
        }
        $detail = [];
        foreach ($byPackage as $package => $constraint) {
            $detail[] = $package.' ('.$constraint.')';
        }
        $violations[] = $dep.': '.implode(', ', $detail);
    }

    foreach ($allowedDivergence as $dep => $packages) {
        foreach ($packages as $package) {
            $constraint = $constraints[strtolower($dep)][$package] ?? null;
            if ($constraint === null) {
                $violations[] = $dep.' allowlist entry for '.$package.' no longer declared — remove it';
            } elseif (count(array_unique($constraints[strtolower($dep)])) === 1) {
                $violations[] = $dep.' allowlist entry for '.$package.' no longer diverges — remove it';
            }
        }
    }

    sort($violations);
    expect($violations)->toBe([]);
});

test('it_excludes_phpstan_rules_from_core_production_autoload', function () use ($repo): void {
    /** @var array{autoload?: array<string, mixed>, autoload-dev?: array<string, mixed>} $coreManifest */
    $coreManifest = json_decode((string) file_get_contents($repo.'/packages/core/composer.json'), true, 512, JSON_THROW_ON_ERROR);
    /** @var array{autoload?: array<string, mixed>, autoload-dev?: array<string, mixed>} $rootManifest */
    $rootManifest = json_decode((string) file_get_contents($repo.'/composer.json'), true, 512, JSON_THROW_ON_ERROR);
    /** @var array{packages?: list<array{name?: string, autoload?: array<string, mixed>, autoload-dev?: array<string, mixed>}>} $lock */
    $lock = json_decode((string) file_get_contents($repo.'/composer.lock'), true, 512, JSON_THROW_ON_ERROR);

    $coreProdPsr4 = is_array($coreManifest['autoload']['psr-4'] ?? null) ? $coreManifest['autoload']['psr-4'] : [];
    $coreDevPsr4 = is_array($coreManifest['autoload-dev']['psr-4'] ?? null) ? $coreManifest['autoload-dev']['psr-4'] : [];
    $rootProdPsr4 = is_array($rootManifest['autoload']['psr-4'] ?? null) ? $rootManifest['autoload']['psr-4'] : [];
    $rootDevPsr4 = is_array($rootManifest['autoload-dev']['psr-4'] ?? null) ? $rootManifest['autoload-dev']['psr-4'] : [];

    expect($coreProdPsr4)->not->toHaveKey('Arazzo\\PHPStan\\Rules\\')
        ->and($coreDevPsr4['Arazzo\\PHPStan\\Rules\\'] ?? null)->toBe('phpstan/rules/')
        ->and($rootProdPsr4)->not->toHaveKey('Arazzo\\PHPStan\\Rules\\')
        ->and($rootDevPsr4['Arazzo\\PHPStan\\Rules\\'] ?? null)->toBe('packages/core/phpstan/rules/');

    $lockedCore = null;
    foreach ($lock['packages'] ?? [] as $package) {
        if (($package['name'] ?? null) === 'php-arazzo/arazzo-core') {
            $lockedCore = $package;
            break;
        }
    }

    expect($lockedCore)->toBeArray();
    $lockedCoreProdPsr4 = is_array($lockedCore['autoload']['psr-4'] ?? null) ? $lockedCore['autoload']['psr-4'] : [];
    $lockedCoreDevPsr4 = is_array($lockedCore['autoload-dev']['psr-4'] ?? null) ? $lockedCore['autoload-dev']['psr-4'] : [];

    expect($lockedCoreProdPsr4)->not->toHaveKey('Arazzo\\PHPStan\\Rules\\')
        ->and($lockedCoreDevPsr4['Arazzo\\PHPStan\\Rules\\'] ?? null)->toBe('phpstan/rules/');
});

test('it_excludes_phpstan_rules_from_all_publishable_packages_production_autoload', function () use ($repo): void {
    $manifests = glob($repo.'/packages/*/composer.json') ?: [];
    sort($manifests);
    expect($manifests)->not->toBeEmpty();

    $violations = [];

    foreach ($manifests as $manifestFile) {
        /** @var array{name: string, autoload?: array<string, mixed>} $manifest */
        $manifest = json_decode((string) file_get_contents($manifestFile), true, 512, JSON_THROW_ON_ERROR);
        $violations = [...$violations, ...phpstanProductionAutoloadViolations($manifest['name'], $manifest['autoload'] ?? [])];
    }

    /** @var array{packages?: list<array{name?: string, autoload?: array<string, mixed>}>} $lock */
    $lock = json_decode((string) file_get_contents($repo.'/composer.lock'), true, 512, JSON_THROW_ON_ERROR);

    foreach ($lock['packages'] ?? [] as $package) {
        $name = (string) ($package['name'] ?? '');
        if (!str_starts_with($name, 'php-arazzo/')) {
            continue;
        }

        $violations = [...$violations, ...phpstanProductionAutoloadViolations($name.' (composer.lock)', $package['autoload'] ?? [])];
    }

    sort($violations);
    expect($violations)->toBe([]);
});

/**
 * Inspect a Composer `autoload` block for any dev-only PHPStan rule namespace or path.
 *
 * @param  array<string, mixed>  $autoload
 * @return list<string>
 */
function phpstanProductionAutoloadViolations(string $owner, array $autoload): array
{
    $violations = [];

    foreach (['psr-4', 'psr-0'] as $section) {
        $entries = $autoload[$section] ?? [];
        if (!is_array($entries)) {
            continue;
        }

        foreach ($entries as $namespace => $paths) {
            $pathList = is_array($paths) ? $paths : [$paths];
            if (stripos((string) $namespace, 'phpstan') !== false) {
                $violations[] = sprintf('%s: %s registers dev-only namespace %s', $owner, $section, (string) $namespace);
            }

            foreach ($pathList as $path) {
                if (stripos((string) $path, 'phpstan') !== false) {
                    $violations[] = sprintf('%s: %s maps %s to dev-only path %s', $owner, $section, (string) $namespace, (string) $path);
                }
            }
        }
    }

    foreach (['classmap', 'files'] as $section) {
        $entries = $autoload[$section] ?? [];
        if (!is_array($entries)) {
            continue;
        }

        foreach ($entries as $path) {
            if (stripos((string) $path, 'phpstan') !== false) {
                $violations[] = sprintf('%s: %s references dev-only path %s', $owner, $section, (string) $path);
            }
        }
    }

    return $violations;
}

/**
 * Run the check in a directory of its own, so the sandbox's manifest is what
 * composer reads and the working tree is never touched.
 *
 * @param  list<string>  $command
 */
function lockCheckRun(string $directory, array $command): Process
{
    $process = new Process($command, $directory);
    $process->run();

    return $process;
}

/**
 * Composer writes its diagnosis to whichever of the two streams it prefers.
 */
function lockCheckOutput(Process $process): string
{
    return $process->getOutput().$process->getErrorOutput();
}
