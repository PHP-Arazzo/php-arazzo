<?php

declare(strict_types=1);

namespace Alama\Arazzo\Tests\Expression;

use Alama\Arazzo\Expression\Data\JsonPathBudget;
use Alama\Arazzo\Expression\Exceptions\JsonPathSyntaxException;
use Alama\Arazzo\Expression\Exceptions\SelectorEvaluationException;
use Alama\Arazzo\Expression\Expression;
use Alama\Arazzo\Expression\JsonPath\Rfc9535Engine;
use Alama\Arazzo\Expression\JsonPath\SelectorSteps;
use Alama\Arazzo\Expression\JsonPathEvaluator;

it('returns empty list for zero step slice (S1)', function (): void {
    $expression = Expression::create();

    expect($expression->jsonPath('$[::0]', ['a' => 1]))->toBe([])
        ->and($expression->jsonPath('$[::0]', [1, 2, 3]))->toBe([])
        ->and($expression->jsonPath('$[0:3:0]', [1, 2, 3]))->toBe([])
        ->and($expression->jsonPath('$[2:0:0]', [1, 2, 3]))->toBe([])
        ->and($expression->jsonPath('$[::0]', []))->toBe([]);
});

it('evaluates negative step slices per RFC 9535 (S2)', function (): void {
    $expression = Expression::create();
    $engine = new Rfc9535Engine();

    // Full reversal with omitted start and end
    expect($expression->jsonPath('$[::-1]', ['a', 'b', 'c']))->toBe(['c', 'b', 'a'])
        ->and($expression->jsonPath('$[::-1]', []))->toBe([]);

    // Explicit bounds with negative step
    expect($expression->jsonPath('$[2:0:-1]', ['a', 'b', 'c']))->toBe(['c', 'b'])
        ->and($expression->jsonPath('$[:0:-1]', ['a', 'b', 'c']))->toBe(['c', 'b'])
        ->and($expression->jsonPath('$[0::-1]', ['a', 'b', 'c']))->toBe('a')
        ->and($engine->find('$[0::-1]', ['a', 'b', 'c']))->toBe(['a']);

    // Out-of-range positive start, negative bounds, and step < -1
    expect($expression->jsonPath('$[5:1:-2]', ['a', 'b', 'c', 'd', 'e']))->toBe(['e', 'c'])
        ->and($expression->jsonPath('$[-1:-4:-1]', ['a', 'b', 'c', 'd']))->toBe(['d', 'c', 'b'])
        ->and($expression->jsonPath('$[1:3:-1]', ['a', 'b', 'c', 'd']))->toBe([]);
});

it('enforces budget during slicing (S3)', function (): void {
    $data = range(0, 9);
    $evaluator = JsonPathEvaluator::withLimits(['maxNodesVisited' => 2]);

    try {
        $evaluator->evaluate('$[0:10:1]', $data);
        expect(true)->toBeFalse();
    } catch (SelectorEvaluationException $e) {
        expect($e->codeId)->toBe('expression.jsonpath_budget')
            ->and($e->getMessage())->toContain('nodesVisited');
    }

    try {
        $evaluator->evaluate('$[::-1]', $data);
        expect(true)->toBeFalse();
    } catch (SelectorEvaluationException $e) {
        expect($e->codeId)->toBe('expression.jsonpath_budget')
            ->and($e->getMessage())->toContain('nodesVisited');
    }

    // Zero step short-circuits before any slice loop iteration
    expect($evaluator->evaluate('$[::0]', $data))->toBe([]);
});

it('returns empty list when slicing or indexing non-list PHP arrays', function (): void {
    $expression = Expression::create();

    $associative = ['a' => 1, 'b' => 2];
    $mixed = ['a' => 1, 0 => 'x'];
    $sparse = [0 => 'a', 2 => 'c'];

    expect($expression->jsonPath('$[:]', $associative))->toBe([])
        ->and($expression->jsonPath('$[0:2:1]', $associative))->toBe([])
        ->and($expression->jsonPath('$[::-1]', $associative))->toBe([])
        ->and($expression->jsonPath('$[0]', $associative))->toBe([])
        ->and($expression->jsonPath('$[:]', $mixed))->toBe([])
        ->and($expression->jsonPath('$[0]', $mixed))->toBe([])
        ->and($expression->jsonPath('$[:]', $sparse))->toBe([])
        ->and($expression->jsonPath('$[0]', $sparse))->toBe([]);
});

it('evaluates positive and negative single-index selectors per RFC 9535', function (): void {
    $expression = Expression::create();
    $list = ['a', 'b', 'c'];

    expect($expression->jsonPath('$[0]', $list))->toBe('a')
        ->and($expression->jsonPath('$[-1]', $list))->toBe('c')
        ->and($expression->jsonPath('$[-3]', $list))->toBe('a')
        ->and($expression->jsonPath('$[-4]', $list))->toBe([])
        ->and($expression->jsonPath('$[3]', $list))->toBe([]);

    // O(1) index selector matches child() budget symmetry (single root node visit)
    $tiny = JsonPathEvaluator::withLimits(['maxNodesVisited' => 1]);
    expect($tiny->evaluate('$[-1]', $list))->toBe('c');
});

it('enforces RFC 9535 I-JSON integer bounds and rejects bare minus tokens', function (): void {
    $expression = Expression::create();
    $list = ['a', 'b', 'c'];

    // Exact RFC 9535 safe integer boundaries [-(2^53)+1, (2^53)-1]
    expect($expression->jsonPath('$[0:10:9007199254740991]', $list))->toBe('a')
        ->and($expression->jsonPath('$[2:0:-9007199254740991]', $list))->toBe('c')
        ->and($expression->jsonPath('$[9007199254740991]', $list))->toBe([])
        ->and($expression->jsonPath('$[-9007199254740991]', $list))->toBe([]);

    // Out-of-range integers and bare minus are syntax errors
    foreach ([
        '$[0:10:9007199254740992]',
        '$[0:10:-9007199254740992]',
        '$[0:10:99999999999999999999]',
        '$[9007199254740992]',
        '$[-9007199254740992]',
        '$[-]',
        '$[1:-]',
        '$[1:2:-]',
    ] as $invalid) {
        expect(fn () => $expression->jsonPath($invalid, $list))
            ->toThrow(JsonPathSyntaxException::class);
    }
});

it('handles extreme PHP_INT_MAX and PHP_INT_MIN slice steps without overflow', function (): void {
    $budget = new JsonPathBudget();
    $steps = new SelectorSteps(new Rfc9535Engine($budget), $budget);
    $list = ['a', 'b', 'c'];

    $visited = 0;
    expect($steps->slice($list, ['start' => 0, 'end' => 3, 'step' => PHP_INT_MAX], $visited))->toBe(['a'])
        ->and($visited)->toBe(1);

    $visited = 0;
    expect($steps->slice($list, ['start' => 2, 'end' => -4, 'step' => PHP_INT_MIN], $visited))->toBe(['c'])
        ->and($visited)->toBe(1);

    $visited = 0;
    expect($steps->slice($list, ['start' => PHP_INT_MIN, 'end' => PHP_INT_MAX, 'step' => 1], $visited))->toBe(['a', 'b', 'c'])
        ->and($visited)->toBe(3);
});

it('guards recursive descent when encountering scalar nodes', function (): void {
    $expression = Expression::create();

    expect($expression->jsonPath('$.name..x', ['name' => 'alice']))->toBe([]);
});
