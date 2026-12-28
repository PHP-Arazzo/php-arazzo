<?php

declare(strict_types=1);

namespace Alama\Arazzo\Tests\Engine\Execution;

use Alama\Arazzo\Contracts\Exceptions\RegexBudgetException;
use Alama\Arazzo\Contracts\Support\Regex\RegexBudget;
use Alama\Arazzo\Contracts\Support\Regex\RegexBudgetGuard;
use Alama\Arazzo\Engine\Execution\ScalarSchemaValidator;
use cebe\openapi\spec\Schema;

test('it_aborts_catastrophic_backtracking_in_scalar_schema_validator', function (): void {
    $origBacktrack = ini_get('pcre.backtrack_limit');
    $origRecursion = ini_get('pcre.recursion_limit');

    $schema = new Schema([
        'type' => 'string',
        'pattern' => '(a+)+$',
    ]);

    $thrown = null;
    try {
        ScalarSchemaValidator::validateString($schema, 'aaaaaaaaaaaaaaaaaaaaaaaaaaaa!', '/field');
    } catch (RegexBudgetException $e) {
        $thrown = $e;
    }

    expect($thrown)->toBeInstanceOf(RegexBudgetException::class)
        ->and($thrown?->codeId)->toBe('regex.backtrack_limit')
        ->and(ini_get('pcre.backtrack_limit'))->toBe($origBacktrack)
        ->and(ini_get('pcre.recursion_limit'))->toBe($origRecursion);
});

it('enforces pattern and subject length budgets in ScalarSchemaValidator while preserving normal pattern checks', function (): void {
    $tightGuard = new RegexBudgetGuard(
        RegexBudget::defaults()->withMaxPatternLength(10)->withMaxSubjectLength(20),
    );

    $longPattern = new Schema(['type' => 'string', 'pattern' => str_repeat('a', 11)]);
    expect(fn () => ScalarSchemaValidator::validateString($longPattern, 'aaa', '/a', $tightGuard))
        ->toThrow(RegexBudgetException::class);

    $validSchema = new Schema(['type' => 'string', 'pattern' => '^[a-z]+$']);
    expect(fn () => ScalarSchemaValidator::validateString($validSchema, str_repeat('a', 21), '/a', $tightGuard))
        ->toThrow(RegexBudgetException::class);

    // Valid pattern matching and non-matching still work identically
    expect(ScalarSchemaValidator::validateString($validSchema, 'hello', '/a', $tightGuard))->toBe([])
        ->and(ScalarSchemaValidator::validateString($validSchema, '123', '/a', $tightGuard))
        ->toHaveCount(1);
});
