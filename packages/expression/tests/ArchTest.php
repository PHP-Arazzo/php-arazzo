<?php

declare(strict_types=1);

arch('expression does not depend on illuminate framework')
    ->expect('Alama\Arazzo\Expression')
    ->not->toUse('Illuminate');

arch('expression does not leak document/runner internals')
    ->expect('Alama\Arazzo\Expression')
    ->not->toUse('Alama\Arazzo\Document\Parser')
    ->not->toUse('Alama\Arazzo\Runner\Execution')
    ->not->toUse('Alama\Arazzo\Cli\Console')
    ->not->toUse('Alama\Arazzo\Document\Validator');

arch('expression core does not use criteria classes')
    ->expect('Alama\Arazzo\Expression')
    ->not->toUse('Alama\Arazzo\Expression\Criteria')
    ->ignoring([
        'Alama\Arazzo\Expression\Criteria',
        'Alama\Arazzo\Expression\Expression',
        'Alama\Arazzo\Contracts\Interfaces\ExpressionInterface',
    ]);

arch('expression facade seams are entry-point only')
    ->expect('Alama\Arazzo\Expression')
    ->not->toUse('Alama\Arazzo\Sources\Document')
    ->not->toUse('Alama\Arazzo\Runner\Runner')
    ->not->toUse('Alama\Arazzo\Runner\AsyncRunner');

arch('ExpressionDependencyProvider and internal SelectorPluginRegistry stay inside packages/expression')
    ->expect('Alama\Arazzo\Document')
    ->not->toUse('Alama\Arazzo\Expression\ExpressionDependencyProvider')
    ->not->toUse('Alama\Arazzo\Expression\Registries\SelectorPluginRegistry')
    ->and('Alama\Arazzo\Expression\Criteria')
    ->not->toUse('Alama\Arazzo\Expression\ExpressionDependencyProvider')
    ->not->toUse('Alama\Arazzo\Expression\Registries\SelectorPluginRegistry')
    ->and('Alama\Arazzo\Runner')
    ->not->toUse('Alama\Arazzo\Expression\ExpressionDependencyProvider')
    ->not->toUse('Alama\Arazzo\Expression\Registries\SelectorPluginRegistry')
    ->and('Alama\Arazzo\Sources')
    ->not->toUse('Alama\Arazzo\Expression\ExpressionDependencyProvider')
    ->not->toUse('Alama\Arazzo\Expression\Registries\SelectorPluginRegistry')
    ->and('Alama\Arazzo\Cli')
    ->not->toUse('Alama\Arazzo\Expression\ExpressionDependencyProvider')
    ->not->toUse('Alama\Arazzo\Expression\Registries\SelectorPluginRegistry');

arch('expression public API contracts')
    ->expect('Alama\Arazzo\Expression\Expression')
    ->toBeFinal()
    ->toBeReadonly()
    ->and('Alama\Arazzo\Contracts\Policy\InterpolationPolicy')
    ->toBeFinal()
    ->toBeReadonly()
    ->and('Alama\Arazzo\Expression\Registries\SelectorPluginRegistry')
    ->toBeFinal();

arch('expression core stays Tier-1 pure CPU with zero observability dependencies (ADR-010)')
    ->expect('Alama\Arazzo\Expression')
    ->not->toUse([
        'Psr\Log',
        'Psr\EventDispatcher',
        'OpenTelemetry',
    ])
    ->ignoring([
        'Alama\Arazzo\Expression\Criteria',
        'Alama\Arazzo\Expression\Expression',
    ]);

arch('expression has no logger or telemetry dependencies (ADR-019)')
    ->expect('Alama\Arazzo\Expression')
    ->not->toUse([
        'Psr\Log',
        'OpenTelemetry',
    ]);

arch('expression has zero dependencies on document/runner/sources')
    ->expect('Alama\Arazzo\Expression')
    ->not->toUse('Alama\Arazzo\Document')
    ->not->toUse('Alama\Arazzo\Runner')
    ->not->toUse('Alama\Arazzo\Sources');

arch('in-house expression validation rules use internal collaborators rather than Expression facade')
    ->expect('Alama\Arazzo\Expression\Plugins\ValidationRule')
    ->not->toUse([
        'Alama\Arazzo\Expression\Expression',
        'Alama\Arazzo\Contracts\Interfaces\ExpressionInterface',
    ]);
