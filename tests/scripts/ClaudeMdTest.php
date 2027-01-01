<?php

declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| AGENTS.md & CLAUDE.md steering file contract (#455)
|--------------------------------------------------------------------------
| Pins AGENTS.md as the single canonical steering document against the live
| monorepo (all current packages mapped, worktree/verification/Windows
| instructions present, concise budget <= 80 lines) and ensures CLAUDE.md
| delegates cleanly to AGENTS.md without duplicating instructions.
*/

it('delegates CLAUDE.md cleanly to AGENTS.md as single instruction source', function () {
    $repo = dirname(__DIR__, 2);
    $claudePath = $repo.'/CLAUDE.md';

    expect(file_exists($claudePath))->toBeTrue('CLAUDE.md must exist at repository root');

    $claude = (string) file_get_contents($claudePath);
    $lineCount = substr_count($claude, "\n");

    expect($claude)
        ->toContain('AGENTS.md')
        ->not->toContain('packages/laravel')
        ->not->toContain('test-laravel');
    expect($lineCount)->toBeLessThan(15);
});

it('lists current monorepo packages in AGENTS.md', function () {
    $repo = dirname(__DIR__, 2);
    $contents = (string) file_get_contents($repo.'/AGENTS.md');

    $packages = array_map(
        static fn (string $dir): string => basename($dir),
        glob($repo.'/packages/*', GLOB_ONLYDIR) ?: [],
    );

    expect($packages)->not->toBeEmpty();

    foreach ($packages as $package) {
        expect($contents)->toContain("packages/{$package}/");
    }

    expect($contents)
        ->not->toContain('packages/laravel')
        ->not->toContain('test-laravel');
});

it('documents verification, phpmd-<pkg>, and worktree workflows in AGENTS.md', function () {
    $repo = dirname(__DIR__, 2);
    $contents = (string) file_get_contents($repo.'/AGENTS.md');

    expect($contents)
        ->toContain('git worktree')
        ->toContain('composer dump-autoload')
        ->toContain('make verify')
        ->toContain('composer run analyse')
        ->toContain('composer run phpmd')
        ->toContain('phpmd-<pkg>')
        ->toContain('composer run check-baselines')
        ->not->toContain('use the apptree setup')
        ->not->toContain('scripts/apptree create');
});

it('points from AGENTS.md to adrs, baselines, standards, and doc generator', function () {
    $repo = dirname(__DIR__, 2);
    $contents = (string) file_get_contents($repo.'/AGENTS.md');

    $pointers = [
        'docs/adr/' => $repo.'/docs/adr',
        'docs/CODING-STANDARDS.md' => $repo.'/docs/CODING-STANDARDS.md',
        'docs/BASELINE-POLICY.md' => $repo.'/docs/BASELINE-POLICY.md',
        'phpmd.baseline.xml' => $repo.'/phpmd.baseline.xml',
        'scripts/generate-docs.php' => $repo.'/scripts/generate-docs.php',
        'docs/WINDOWS.md' => $repo.'/docs/WINDOWS.md',
    ];

    foreach ($pointers as $needle => $targetPath) {
        expect($contents)->toContain($needle);
        expect(file_exists($targetPath))->toBeTrue("Referenced target missing: {$needle}");
    }

    expect($contents)->toContain('packages/*/phpstan-baseline.neon');
});

it('keeps AGENTS.md under 80 lines to protect always-loaded context budget', function () {
    $repo = dirname(__DIR__, 2);
    $contents = (string) file_get_contents($repo.'/AGENTS.md');
    $lineCount = substr_count($contents, "\n");

    expect($lineCount)->toBeLessThan(80);
});

it('documents Windows PHP runtime guidance in AGENTS.md', function () {
    $repo = dirname(__DIR__, 2);
    $contents = (string) file_get_contents($repo.'/AGENTS.md');

    expect($contents)
        ->toContain('C:\ProgramData\envkit\services\php\8.4.27')
        ->toContain('$env:PATH');
});
