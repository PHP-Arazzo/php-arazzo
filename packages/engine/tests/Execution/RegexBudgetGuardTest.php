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

it('does not double-escape pre-escaped \\/ delimiters in ScalarSchemaValidator patterns', function (): void {
    // A schema pattern already carrying escaped slashes (\/) must not be
    // re-escaped into \\/; otherwise a value containing real slashes would
    // fail to match a pattern that should accept it.
    $schema = new Schema(['type' => 'string', 'pattern' => '^https:\/\/example\.com$']);

    expect(ScalarSchemaValidator::validateString($schema, 'https://example.com', '/field'))->toBe([])
        ->and(ScalarSchemaValidator::validateString($schema, 'https://other.com', '/field'))
        ->toHaveCount(1);

    // A plain unescaped / delimiter still gets escaped so the pattern compiles.
    $unescaped = new Schema(['type' => 'string', 'pattern' => '^a/b/c$']);
    expect(ScalarSchemaValidator::validateString($unescaped, 'a/b/c', '/field'))->toBe([])
        ->and(ScalarSchemaValidator::validateString($unescaped, 'axb/c', '/field'))
        ->toHaveCount(1);

    // An escaped backslash followed by an unescaped / delimiter: only the
    // unescaped / is escaped, so the pattern matches a literal backslash+slash.
    $escapedBackslash = new Schema(['type' => 'string', 'pattern' => '^a\\\\/b$']);
    expect(ScalarSchemaValidator::validateString($escapedBackslash, 'a\/b', '/field'))->toBe([])
        ->and(ScalarSchemaValidator::validateString($escapedBackslash, 'a/b', '/field'))
        ->toHaveCount(1);
});
