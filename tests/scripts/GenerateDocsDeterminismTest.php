<?php

declare(strict_types=1);

use ArazzoDocs\ScannedFile;
use ArazzoDocs\Scanner;

require_once dirname(__DIR__, 2).'/scripts/generate-docs/Scanner.php';
require_once dirname(__DIR__, 2).'/scripts/generate-docs/NamespaceGraphDoc.php';
require_once dirname(__DIR__, 2).'/scripts/generate-docs/BoundariesAuditDoc.php';

it('returns files sorted deterministically by FQCN within every scanned module', function (): void {
    $repo = dirname(__DIR__, 2);
    $modules = Scanner::scan($repo.'/packages/expression/src', 'Alama\\Arazzo\\Expression', 'expression');

    expect($modules)->not->toBeEmpty();

    foreach ($modules as $files) {
        $fqcns = array_map(
            static fn (ScannedFile $file): string => $file->namespace.'\\'.$file->className,
            $files,
        );
        $sorted = $fqcns;
        sort($sorted, SORT_STRING);

        expect($fqcns)->toBe($sorted);
    }
});

it('renders namespace-graph and boundaries-audit byte-identically regardless of scan order', function (): void {
    $repo = dirname(__DIR__, 2);

    $contractsAlpha = new ScannedFile(
        path: 'Spec',
        relativeDir: 'Spec',
        namespace: 'Alama\\Arazzo\\Contracts\\Spec',
        className: 'Alpha',
        isInterface: false,
        uses: [],
        useStatements: [],
        content: '<?php final class Alpha {}',
        package: 'contracts',
    );
    $contractsBeta = new ScannedFile(
        path: 'Data',
        relativeDir: 'Data',
        namespace: 'Alama\\Arazzo\\Contracts\\Data',
        className: 'Beta',
        isInterface: false,
        uses: [],
        useStatements: [],
        content: '<?php final class Beta {}',
        package: 'contracts',
    );
    $exprA = new ScannedFile(
        path: 'JsonPath',
        relativeDir: 'JsonPath',
        namespace: 'Alama\\Arazzo\\Expression\\JsonPath',
        className: 'AaaStep',
        isInterface: false,
        uses: ['Alama\\Arazzo\\Contracts\\Data\\Beta', 'Alama\\Arazzo\\Contracts\\Spec\\Alpha'],
        useStatements: ['Alama\\Arazzo\\Contracts\\Data\\Beta', 'Alama\\Arazzo\\Contracts\\Spec\\Alpha'],
        content: '<?php final class AaaStep {}',
        package: 'expression',
    );
    $exprZ = new ScannedFile(
        path: 'JsonPath',
        relativeDir: 'JsonPath',
        namespace: 'Alama\\Arazzo\\Expression\\JsonPath',
        className: 'ZzzStep',
        isInterface: false,
        uses: ['Alama\\Arazzo\\Contracts\\Spec\\Alpha', 'Alama\\Arazzo\\Contracts\\Data\\Beta'],
        useStatements: ['Alama\\Arazzo\\Contracts\\Spec\\Alpha', 'Alama\\Arazzo\\Contracts\\Data\\Beta'],
        content: '<?php final class ZzzStep {}',
        package: 'expression',
    );

    $forwardScans = [
        'contracts' => [
            'Data' => [$contractsBeta],
            'Spec' => [$contractsAlpha],
        ],
        'expression' => [
            'JsonPath' => [$exprA, $exprZ],
        ],
    ];

    $reversedScans = [
        'expression' => [
            'JsonPath' => [$exprZ, $exprA],
        ],
        'contracts' => [
            'Spec' => [$contractsAlpha],
            'Data' => [$contractsBeta],
        ],
    ];

    expect(\ArazzoDocs\NamespaceGraphDoc\render($forwardScans))
        ->toBe(\ArazzoDocs\NamespaceGraphDoc\render($reversedScans));

    expect(\ArazzoDocs\BoundariesAuditDoc\render($forwardScans, $repo))
        ->toBe(\ArazzoDocs\BoundariesAuditDoc\render($reversedScans, $repo));
});

it('keeps pre-commit fast, phpmd-enforced, and non-mutating on conformance docs', function (): void {
    $repo = dirname(__DIR__, 2);
    $hook = (string) file_get_contents($repo.'/.githooks/pre-commit');

    expect($hook)
        ->toContain('ARAZZO_DOCS_INCLUDE_STAGED=1 php scripts/generate-docs.php')
        ->toContain('composer run phpmd')
        ->toContain('php scripts/generate-conformance-matrix.php --check');
});

it('checks conformance matrix in memory with --check without mutating docs/CONFORMANCE.md', function (): void {
    $repo = dirname(__DIR__, 2);
    $conformanceFile = $repo.'/docs/CONFORMANCE.md';
    $before = file_exists($conformanceFile) ? (string) file_get_contents($conformanceFile) : null;

    exec(
        sprintf('%s %s --check', escapeshellarg(PHP_BINARY), escapeshellarg($repo.'/scripts/generate-conformance-matrix.php')),
        $output,
        $exitCode,
    );

    expect($exitCode)->toBe(0)
        ->and(implode("\n", $output))->toContain('no files written');

    if ($before !== null) {
        expect((string) file_get_contents($conformanceFile))->toBe($before);
    }
});

it('exposes symmetric protocol script aliases and fast/e2e test shortcuts in composer.json', function (): void {
    $repo = dirname(__DIR__, 2);
    /** @var array{scripts: array<string, mixed>} $composer */
    $composer = json_decode((string) file_get_contents($repo.'/composer.json'), true, 512, JSON_THROW_ON_ERROR);
    $scripts = $composer['scripts'];

    expect($scripts)
        ->toHaveKeys([
            'test-protocol-asyncapi',
            'test-protocol-http',
            'test-protocol-mqtt',
            'test-protocol-soap',
            'test-protocol-rpc',
            'analyse-protocol-asyncapi',
            'analyse-protocol-http',
            'analyse-protocol-mqtt',
            'analyse-protocol-soap',
            'analyse-protocol-rpc',
            'test-fast',
            'test-e2e',
        ]);
});
