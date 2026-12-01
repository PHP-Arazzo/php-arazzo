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
