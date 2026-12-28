<?php

declare(strict_types=1);

namespace Alama\Arazzo\Tests\Document\Validator\Schema;

use Alama\Arazzo\Contracts\Exceptions\RegexBudgetException;
use Alama\Arazzo\Contracts\Support\Regex\RegexBudget;
use Alama\Arazzo\Contracts\Support\Regex\RegexBudgetGuard;
use Alama\Arazzo\Document\Validator\Schema\SchemaDataNormalizer;

test('it_aborts_catastrophic_backtracking_in_schema_data_normalizer', function (): void {
    $origBacktrack = ini_get('pcre.backtrack_limit');
    $origRecursion = ini_get('pcre.recursion_limit');

    $schema = [
        'type' => 'object',
        'patternProperties' => [
            '(a+)+$' => ['type' => 'object'],
        ],
    ];

    $normalizer = new SchemaDataNormalizer($schema);

    $thrown = null;
    try {
        $normalizer->normalize(['aaaaaaaaaaaaaaaaaaaaaaaaaaaa!' => []]);
    } catch (RegexBudgetException $e) {
        $thrown = $e;
    }

    expect($thrown)->toBeInstanceOf(RegexBudgetException::class)
        ->and($thrown?->codeId)->toBe('regex.backtrack_limit')
        ->and(ini_get('pcre.backtrack_limit'))->toBe($origBacktrack)
        ->and(ini_get('pcre.recursion_limit'))->toBe($origRecursion);
});

it('enforces pattern and subject length budgets in SchemaDataNormalizer while preserving normal patternProperties', function (): void {
    $tightGuard = new RegexBudgetGuard(
        RegexBudget::defaults()->withMaxPatternLength(10)->withMaxSubjectLength(20),
    );

    $longPatternNormalizer = new SchemaDataNormalizer([
        'type' => 'object',
        'patternProperties' => [
            str_repeat('a', 11) => ['type' => 'object'],
        ],
    ], $tightGuard);

    expect(fn () => $longPatternNormalizer->normalize(['key' => []]))
        ->toThrow(RegexBudgetException::class);

    $normalizer = new SchemaDataNormalizer([
        'type' => 'object',
        'patternProperties' => [
            '^x-' => ['type' => 'object'],
        ],
    ], $tightGuard);

    expect(fn () => $normalizer->normalize([str_repeat('k', 21) => []]))
        ->toThrow(RegexBudgetException::class);

    // Valid patternProperties still normalizes empty [] to stdClass
    $normalized = $normalizer->normalize(['x-ext' => []]);
    expect($normalized)->toBeInstanceOf(\stdClass::class)
        ->and($normalized->{'x-ext'})->toBeInstanceOf(\stdClass::class);
});
