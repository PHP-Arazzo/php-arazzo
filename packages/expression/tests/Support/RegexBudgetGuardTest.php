<?php

declare(strict_types=1);

namespace Alama\Arazzo\Tests\Expression\Support;

use Alama\Arazzo\Contracts\Data\CriterionOutcome;
use Alama\Arazzo\Contracts\Data\CriterionReason;
use Alama\Arazzo\Contracts\Data\EvaluationContext;
use Alama\Arazzo\Contracts\Exceptions\RegexBudgetException;
use Alama\Arazzo\Contracts\Spec\Enum\CriterionType;
use Alama\Arazzo\Contracts\Spec\StepFactory;
use Alama\Arazzo\Contracts\Spec\StepFlow;
use Alama\Arazzo\Contracts\Spec\StepIo;
use Alama\Arazzo\Contracts\Spec\SuccessCriterion;
use Alama\Arazzo\Contracts\State\WorkflowContext;
use Alama\Arazzo\Contracts\Support\Regex\RegexBudget;
use Alama\Arazzo\Contracts\Support\Regex\RegexBudgetGuard;
use Alama\Arazzo\Expression\Criteria\BuiltInCriterionEvaluator;
use Alama\Arazzo\Expression\Criteria\Condition\ConditionEvaluator;
use Alama\Arazzo\Expression\Criteria\CriteriaEvaluator;
use Alama\Arazzo\Expression\Criteria\Exceptions\CriterionEvaluationException;
use Alama\Arazzo\Expression\Expression;
use Alama\Arazzo\Expression\JsonPath\IRegexpTranslator;
use Alama\Arazzo\Expression\JsonPath\Rfc9535Engine;

test('it_aborts_catastrophic_backtracking_across_all_regex_sites', function (): void {
    $origBacktrack = ini_get('pcre.backtrack_limit');
    $origRecursion = ini_get('pcre.recursion_limit');

    $evilPattern = '(a+)+$';
    $evilSubject = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaa!';

    // 1. Direct RegexBudgetGuard rejects catastrophic backtracking and restores ini limits
    $guard = new RegexBudgetGuard();
    $thrown = null;
    try {
        $guard->matchPattern($evilPattern, $evilSubject);
    } catch (RegexBudgetException $e) {
        $thrown = $e;
    }

    expect($thrown)->toBeInstanceOf(RegexBudgetException::class)
        ->and($thrown?->codeId)->toBe('regex.backtrack_limit')
        ->and(ini_get('pcre.backtrack_limit'))->toBe($origBacktrack)
        ->and(ini_get('pcre.recursion_limit'))->toBe($origRecursion);

    // 2. BuiltInCriterionEvaluator rejects catastrophic backtracking and restores ini limits
    $expr = Expression::make();
    $builtIn = new BuiltInCriterionEvaluator($expr, new ConditionEvaluator($expr));
    $ctx = new EvaluationContext(new WorkflowContext('def-redos'), 's1');
    $criterion = new SuccessCriterion('$response.body', $evilPattern, CriterionType::Regex);

    expect(fn () => $builtIn->evaluate($criterion, CriterionType::Regex, $evilSubject, $ctx))
        ->toThrow(RegexBudgetException::class);

    expect(ini_get('pcre.backtrack_limit'))->toBe($origBacktrack)
        ->and(ini_get('pcre.recursion_limit'))->toBe($origRecursion);

    // 3. CriteriaEvaluator surfaces regex budget failure deterministically as an Error result
    $criteriaEval = new CriteriaEvaluator($expr);
    $wfCtx = (new WorkflowContext('def-redos'))->withStepResponse('s1', [
        'statusCode' => 200,
        'body' => $evilSubject,
    ]);
    $step = StepFactory::http('s1', null, new StepFlow(), new StepIo(successCriteria: [$criterion]), operationId: 'op1');
    $results = $criteriaEval->evaluateCriteria([$criterion], $step, $wfCtx);

    expect($results->criteriaMet())->toBeFalse()
        ->and($results->count())->toBe(1)
        ->and($results->last()?->outcome)->toBe(CriterionOutcome::Error)
        ->and($results->last()?->reason)->toBe(CriterionReason::SelectorError)
        ->and($results->last()?->message)->toContain('backtrack');

    // 4. IRegexpTranslator::match() and search() reject catastrophic backtracking and restore ini limits
    $translator = new IRegexpTranslator();

    expect(fn () => $translator->match($evilSubject, $evilPattern))
        ->toThrow(RegexBudgetException::class)
        ->and(fn () => $translator->search($evilSubject, $evilPattern))
        ->toThrow(RegexBudgetException::class);

    expect(ini_get('pcre.backtrack_limit'))->toBe($origBacktrack)
        ->and(ini_get('pcre.recursion_limit'))->toBe($origRecursion);

    // 5. Rfc9535Engine match() / search() propagates RegexBudgetException
    $engine = new Rfc9535Engine();
    expect(fn () => $engine->find('$[?search(@.s, "(a+)+$")]', [['s' => $evilSubject]]))
        ->toThrow(RegexBudgetException::class);

    expect(ini_get('pcre.backtrack_limit'))->toBe($origBacktrack)
        ->and(ini_get('pcre.recursion_limit'))->toBe($origRecursion);
});

it('enforces pattern length, subject length, and recursion limits while preserving invalid syntax semantics', function (): void {
    $origBacktrack = ini_get('pcre.backtrack_limit');
    $origRecursion = ini_get('pcre.recursion_limit');

    $tightBudget = RegexBudget::defaults()
        ->withMaxPatternLength(16)
        ->withMaxSubjectLength(32)
        ->withBacktrackLimit(500)
        ->withRecursionLimit(10);

    $guard = new RegexBudgetGuard($tightBudget);

    // Pattern length cap
    try {
        $guard->matchPattern(str_repeat('a', 17), 'abc');
        expect(true)->toBeFalse();
    } catch (RegexBudgetException $e) {
        expect($e->codeId)->toBe('regex.pattern_too_long');
    }

    // Subject length cap
    try {
        $guard->matchPattern('a+', str_repeat('a', 33));
        expect(true)->toBeFalse();
    } catch (RegexBudgetException $e) {
        expect($e->codeId)->toBe('regex.subject_too_long');
    }

    // Recursion limit cap
    $recursionGuard = new RegexBudgetGuard(
        RegexBudget::defaults()->withRecursionLimit(5)->withMaxSubjectLength(1024),
    );
    try {
        $recursionGuard->match('/(a(?1)?b)/', str_repeat('a', 50).str_repeat('b', 50));
        expect(true)->toBeFalse();
    } catch (RegexBudgetException $e) {
        expect($e->codeId)->toBe('regex.recursion_limit');
    }

    // Ini settings restored even after recursion error
    expect(ini_get('pcre.backtrack_limit'))->toBe($origBacktrack)
        ->and(ini_get('pcre.recursion_limit'))->toBe($origRecursion);

    // BuiltInCriterionEvaluator enforces pattern & subject caps and still throws CriterionEvaluationException on syntax error
    $expr = Expression::make();
    $builtIn = new BuiltInCriterionEvaluator($expr, new ConditionEvaluator($expr), regexGuard: $guard);
    $ctx = new EvaluationContext(new WorkflowContext('def-1'), 's1');

    expect(fn () => $builtIn->evaluate(new SuccessCriterion('$response.body', str_repeat('x', 17), CriterionType::Regex), CriterionType::Regex, 'ok', $ctx))
        ->toThrow(RegexBudgetException::class)
        ->and(fn () => $builtIn->evaluate(new SuccessCriterion('$response.body', '^ok$', CriterionType::Regex), CriterionType::Regex, str_repeat('x', 33), $ctx))
        ->toThrow(RegexBudgetException::class)
        ->and(fn () => $builtIn->evaluate(new SuccessCriterion('$response.body', '[unclosed', CriterionType::Regex), CriterionType::Regex, 'ok', $ctx))
        ->toThrow(CriterionEvaluationException::class, 'Invalid regular expression');

    // IRegexpTranslator enforces pattern & subject caps and still returns false on invalid syntax (RFC 9535)
    $translator = new IRegexpTranslator($guard);
    expect(fn () => $translator->match('ok', str_repeat('x', 17)))
        ->toThrow(RegexBudgetException::class)
        ->and(fn () => $translator->search(str_repeat('x', 33), 'x'))
        ->toThrow(RegexBudgetException::class)
        ->and($translator->match('ok', '[unclosed'))->toBeFalse()
        ->and($translator->search('ok', '[unclosed'))->toBeFalse()
        ->and($translator->match('ok', 'ok'))->toBeTrue();

    // Pre-escaped delimiter does not double-escape, and JIT stack factory produces expected codeId
    expect($guard->matchPattern('a\/b', 'a/b'))->toBe(1)
        ->and($guard->matchPattern('a/b', 'a/b'))->toBe(1)
        ->and(RegexBudgetException::jitStackLimitExceeded()->codeId)->toBe('regex.jit_stack_limit');
});

it('enforces pcre.recursion_limit deterministically even when pcre.jit=1 is enabled', function (): void {
    $origJit = ini_get('pcre.jit');
    $origBacktrack = ini_get('pcre.backtrack_limit');
    $origRecursion = ini_get('pcre.recursion_limit');

    $prevJit = ini_set('pcre.jit', '1');
    try {
        $subject = str_repeat('a', 50).str_repeat('b', 50);

        // Warm the PCRE JIT cache with the raw regex first to ensure cache entries cannot bypass the guard.
        @preg_match('/(a(?1)?b)/', $subject);

        $recursionGuard = new RegexBudgetGuard(
            RegexBudget::defaults()->withRecursionLimit(5)->withMaxSubjectLength(1024),
        );

        $thrown = null;
        try {
            $recursionGuard->match('/(a(?1)?b)/', $subject);
        } catch (RegexBudgetException $e) {
            $thrown = $e;
        }

        expect($thrown)->toBeInstanceOf(RegexBudgetException::class)
            ->and($thrown?->codeId)->toBe('regex.recursion_limit')
            ->and(ini_get('pcre.jit'))->toBe('1')
            ->and(ini_get('pcre.backtrack_limit'))->toBe($origBacktrack)
            ->and(ini_get('pcre.recursion_limit'))->toBe($origRecursion);

        // Already-tagged (*NO_JIT) patterns, leading whitespace, and degenerate invalid patterns remain safe.
        expect(fn () => $recursionGuard->match('/(*NO_JIT)(a(?1)?b)/', $subject))
            ->toThrow(RegexBudgetException::class)
            ->and($recursionGuard->match('', 'abc'))->toBeFalse()
            ->and($recursionGuard->match('/', 'abc'))->toBeFalse();
    } finally {
        if ($prevJit !== false) {
            ini_set('pcre.jit', $prevJit);
        }
    }

    expect(ini_get('pcre.jit'))->toBe($origJit);
});
