<?php

declare(strict_types=1);

namespace Alama\Arazzo\Tests\Expression;

use Alama\Arazzo\Expression\Data\JsonPathBudget;
use Alama\Arazzo\Expression\Exceptions\JsonPathFilterSyntaxException;
use Alama\Arazzo\Expression\Exceptions\JsonPathLexicalException;
use Alama\Arazzo\Expression\Exceptions\JsonPathSyntaxException;
use Alama\Arazzo\Expression\Exceptions\SelectorEvaluationException;
use Alama\Arazzo\Expression\Expression;
use Alama\Arazzo\Expression\JsonPath\FilterContext;
use Alama\Arazzo\Expression\JsonPath\JsonComparator;
use Alama\Arazzo\Expression\JsonPath\JsonPathFunctions;
use Alama\Arazzo\Expression\JsonPath\Nothing;
use Alama\Arazzo\Expression\JsonPath\PredicateEvaluator;
use Alama\Arazzo\Expression\JsonPath\Rfc9535Engine;
use Alama\Arazzo\Expression\JsonPathEvaluator;

test('it_passes_negative_index_decimal_existence_match_and_nested_filters', function (): void {
    $engine = Expression::create();

    $items = [
        ['id' => 1, 'p' => 5.50, 'isbn' => '978-0-1', 'c' => 'USD', 'user' => ['role' => 'admin'], 'tags' => ['urgent', 'vip']],
        ['id' => 2, 'p' => 9.99, 'c' => 'eu', 'user' => ['role' => 'guest'], 'tags' => ['normal']],
        ['id' => 3, 'p' => 14.25, 'isbn' => '', 'c' => 'ABCD', 'user' => ['role' => 'admin'], 'tags' => ['low']],
    ];

    // Negative index
    expect($engine->jsonPath('$[-1]', $items))->toBe($items[2]);

    // Existence filter (includes falsy values like empty string)
    expect($engine->jsonPath('$[?@.isbn].id', $items))->toBe([1, 3])
        ->and($engine->jsonPath('$[?!@.isbn].id', $items))->toBe(2);

    // Decimal literal comparison
    expect($engine->jsonPath('$[?@.p < 9.99].id', $items))->toBe(1)
        ->and($engine->jsonPath('$[?@.p <= 9.99].id', $items))->toBe([1, 2]);

    // Raw I-Regexp match() — full-string anchored (rejects 'ABCD' and 'eu')
    expect($engine->jsonPath('$[?match(@.c, "[A-Z]{3}")].id', $items))->toBe(1);

    // Nested filter paths (@.user.role, @.tags[0])
    expect($engine->jsonPath('$[?@.user.role == "admin"].id', $items))->toBe([1, 3])
        ->and($engine->jsonPath('$[?@.tags[0] == "urgent"].id', $items))->toBe(1);
});

it('evaluates decimal, scientific notation, and negative-zero filter literals', function (): void {
    $engine = Expression::create();
    $data = [
        ['n' => -0.5],
        ['n' => 0],
        ['n' => 0.015],
        ['n' => 100],
        ['n' => 2500],
    ];

    expect($engine->jsonPath('$[?@.n == -0.5].n', $data))->toBe(-0.5)
        ->and($engine->jsonPath('$[?@.n == -0].n', $data))->toBe(0)
        ->and($engine->jsonPath('$[?@.n == 1.5e-2].n', $data))->toBe(0.015)
        ->and($engine->jsonPath('$[?@.n == 1E+2].n', $data))->toBe(100)
        ->and($engine->jsonPath('$[?@.n > 1e3].n', $data))->toBe(2500);
});

it('rejects malformed numbers and non-int bracket indices per RFC 9535', function (string $expression): void {
    $engine = Expression::create();

    expect(fn () => $engine->jsonPath($expression, [1, 2, 3]))
        ->toThrow(JsonPathSyntaxException::class);
})->with([
    '$[1.5]',
    '$[1.0]',
    '$[1e2]',
    '$[-0]',
    '$[01]',
    '$[-01]',
    '$[0:1.5]',
    '$[?@.p < 1.]',
    '$[?@.p < 1e]',
    '$[?@.p < 1e+]',
    '$[?@.p < 01]',
    '$[?@.p < -01]',
]);

it('handles existence tests with falsy JSON values and root references in filters', function (): void {
    $engine = Expression::create();
    $data = [
        'max' => 10,
        'items' => [
            ['id' => 1, 'v' => false, 'price' => 5],
            ['id' => 2, 'v' => 0, 'price' => 10],
            ['id' => 3, 'v' => '', 'price' => 15],
            ['id' => 4, 'v' => null, 'price' => 8],
            ['id' => 5, 'v' => [], 'price' => 2],
            ['id' => 6, 'price' => 1],
        ],
    ];

    // Existence checks non-empty nodelist regardless of falsy JSON values
    expect($engine->jsonPath('$.items[?@.v].id', $data))->toBe([1, 2, 3, 4, 5])
        ->and($engine->jsonPath('$.items[?!@.v].id', $data))->toBe(6);

    // Absolute root reference $.max inside filter
    expect($engine->jsonPath('$.items[?@.price <= $.max].id', $data))->toBe([1, 2, 4, 5, 6]);
});

it('implements RFC 9535 Nothing vs null, ordering, and key-order-independent object equality', function (): void {
    $engine = Expression::create();
    $data = [
        ['id' => 1, 'a' => null, 'b' => null, 'flag' => false, 'meta' => ['x' => 1, 'y' => 2], 'list' => [1, 2]],
        ['id' => 2, 'flag' => true, 'meta' => ['y' => 2, 'x' => 1], 'list' => [1, 2]],
        ['id' => 3, 'a' => 'alpha', 'meta' => ['x' => 1], 'list' => [1, 3]],
        ['id' => 4, 'a' => 'beta', 'meta' => ['x' => 1, 'z' => 2], 'list' => [1]],
    ];

    // Nothing == null is false; Nothing != null is true; Nothing == Nothing is true
    expect($engine->jsonPath('$[?@.a == null].id', $data))->toBe(1)
        ->and($engine->jsonPath('$[?@.a != null].id', $data))->toBe([2, 3, 4])
        ->and($engine->jsonPath('$[?@.a == @.b].id', $data))->toBe([1, 2])
        ->and($engine->jsonPath('$[?@.missing <= @.alsoMissing].id', $data))->toBe([1, 2, 3, 4])
        ->and($engine->jsonPath('$[?@.missing < 1].id', $data))->toBe([]);

    // Booleans are never ordered with < or >
    expect($engine->jsonPath('$[?@.flag < true].id', $data))->toBe([])
        ->and($engine->jsonPath('$[?false < true].id', $data))->toBe([])
        ->and($engine->jsonPath('$[?@.flag <= false].id', $data))->toBe(1);

    // String ordering
    expect($engine->jsonPath('$[?@.a < "beta"].id', $data))->toBe(3);

    // Key-order-independent object equality and deep list equality
    expect($engine->jsonPath('$[?@.meta == $[0].meta].id', $data))->toBe([1, 2])
        ->and($engine->jsonPath('$[?@.list == $[0].list].id', $data))->toBe([1, 2]);
});

it('iterates object member values for both associative arrays and stdClass objects', function (): void {
    $engine = Expression::create();
    $assoc = [
        'first' => ['price' => 5],
        'second' => ['price' => 15],
        'third' => ['price' => 25],
    ];
    $obj = (object) [
        'first' => (object) ['price' => 5],
        'second' => (object) ['price' => 15],
    ];

    expect($engine->jsonPath('$[?@.price > 10]', $assoc))->toBe([['price' => 15], ['price' => 25]])
        ->and($engine->jsonPath('$[?@.price > 10].price', $obj))->toBe(15);

    // Also works with recursive descent filter and union filter
    expect($engine->jsonPath('$..[?@.price == 15].price', ['wrap' => $assoc]))->toBe(15)
        ->and($engine->jsonPath('$[0, ?@.price > 20].price', [['price' => 5], ['price' => 25]]))->toBe([5, 25]);
});

it('implements RFC 9535 match() and search() with pragmatic I-Regexp and zero warnings', function (): void {
    $engine = Expression::create();
    $data = [
        ['id' => 1, 's' => 'abc'],
        ['id' => 2, 's' => "ab\nc"],
        ['id' => 3, 's' => "ab\rc"],
        ['id' => 4, 's' => 'a/b'],
        ['id' => 5, 's' => 'a.b'],
        ['id' => 6, 's' => 'a]b'],
        ['id' => 7, 's' => 'café'],
        ['id' => 8, 's' => 123],
    ];

    // Full-string match vs substring search
    expect($engine->jsonPath('$[?match(@.s, "a.c")].id', $data))->toBe(1)
        ->and($engine->jsonPath('$[?match(@.s, "ab")].id', $data))->toBe([])
        ->and($engine->jsonPath('$[?search(@.s, "ab")].id', $data))->toBe([1, 2, 3]);

    // I-Regexp '.' excludes both \n and \r, while [.] matches literal '.'
    expect($engine->jsonPath('$[?match(@.s, "ab.c")].id', $data))->toBe([])
        ->and($engine->jsonPath('$[?match(@.s, "a[.]b")].id', $data))->toBe(5);

    // Escaped slash delimiter, character class starting with ']' / '[^]', and Unicode /u
    expect($engine->jsonPath('$[?match(@.s, "a/b")].id', $data))->toBe(4)
        ->and($engine->jsonPath('$[?match(@.s, "a[]x]b")].id', $data))->toBe(6)
        ->and($engine->jsonPath('$[?match(@.s, "a[^/x]b")].id', $data))->toBe([5, 6])
        ->and($engine->jsonPath('$[?match(@.s, "caf.")].id', $data))->toBe(7);

    // Invalid regex and trailing backslash return false with zero PHP warnings
    expect($engine->jsonPath('$[?match(@.s, "[unclosed")].id', $data))->toBe([])
        ->and($engine->jsonPath('$[?search(@.s, "[unclosed")].id', $data))->toBe([])
        ->and($engine->jsonPath('$[?match(@.s, "abc\\\\")].id', $data))->toBe([])
        ->and($engine->jsonPath('$[?search(@.s, "abc\\\\")].id', $data))->toBe([]);
});

it('implements RFC 9535 Unicode length(), nodelist count(), and single-node value()', function (): void {
    $engine = Expression::create();
    $data = [
        ['id' => 1, 'text' => 'café', 'emoji' => '😀👍', 'tags' => ['a', 'b'], 'num' => 42],
        ['id' => 2, 'text' => 'hi', 'emoji' => 'x', 'tags' => ['only'], 'num' => null],
        ['id' => 3, 'text' => '', 'emoji' => '', 'tags' => []],
    ];

    // Unicode scalar value length (mb_strlen, not byte strlen)
    expect($engine->jsonPath('$[?length(@.text) == 4].id', $data))->toBe(1)
        ->and($engine->jsonPath('$[?length(@.emoji) == 2].id', $data))->toBe(1);

    // length() of number/null/Nothing returns Nothing (so length(@.num) == length(@.missing) is true)
    expect($engine->jsonPath('$[?length(@.num) == length(@.missing)].id', $data))->toBe([1, 2, 3]);

    // count() counts nodes in nodelist
    expect($engine->jsonPath('$[?count(@.tags[*]) == 2].id', $data))->toBe(1)
        ->and($engine->jsonPath('$[?count(@.tags[*]) == 0].id', $data))->toBe(3)
        ->and($engine->jsonPath('$[?count(@.tags) == 1].id', $data))->toBe([1, 2, 3]);

    // value() returns single node value or Nothing for 0 or 2+ nodes
    expect($engine->jsonPath('$[?value(@.tags[*]) == "only"].id', $data))->toBe(2)
        ->and($engine->jsonPath('$[?value(@.tags[*]) == @.missing].id', $data))->toBe([1, 3])
        ->and($engine->jsonPath('$[?length(value(@.tags[*])) == 4].id', $data))->toBe(2);
});

it('decodes RFC 9535 string escapes, UTF-16 surrogate pairs, and Unicode shorthand names', function (): void {
    $engine = Expression::create();
    $data = [
        'a"b' => 1,
        "a'b" => 2,
        "line\nbreak\t\r\x08\x0C/\\" => 3,
        'emoji' => '😀',
        'café' => ['名前' => 'ok'],
    ];

    expect($engine->jsonPath('$["a\\"b"]', $data))->toBe(1)
        ->and($engine->jsonPath("\$['a\\'b']", $data))->toBe(2)
        ->and($engine->jsonPath('$["line\\nbreak\\t\\r\\b\\f\\/\\\\"]', $data))->toBe(3)
        ->and($engine->jsonPath('$[?@ == "\\uD83D\\uDE00"]', $data))->toBe('😀')
        ->and($engine->jsonPath('$[?@ == "\\u006f\\u006b"]', ['k' => 'ok']))->toBe('ok')
        ->and($engine->jsonPath('$.café.名前', $data))->toBe('ok');
});

it('rejects unterminated strings, invalid escapes, surrogates, and unescaped control chars', function (string $expression): void {
    $engine = Expression::create();

    expect(fn () => $engine->jsonPath($expression, []))
        ->toThrow(JsonPathLexicalException::class);
})->with([
    'unterminated double quote' => '$["abc',
    'unterminated single quote' => "\$['abc",
    'trailing backslash' => '$["abc\\',
    'invalid escape sequence' => '$["\\x"]',
    'double quote escaped in single quotes' => "\$['\\\"']",
    'single quote escaped in double quotes' => '$["\\\'"]',
    'unescaped control character' => "\$[\"a\x01b\"]",
    'truncated unicode escape' => '$["\\u00"]',
    'non-hex unicode escape' => '$["\\uZZZZ"]',
    'lone low surrogate' => '$["\\uDC00"]',
    'lone high surrogate at end' => '$["\\uD83D"]',
    'high surrogate not followed by \\u' => '$["\\uD83Dabc"]',
    'high surrogate followed by non-low surrogate' => '$["\\uD83D\\u0041"]',
]);

it('enforces RFC 9535 §2.4 function arity, typing, and singular-query comparison rules', function (string $expression): void {
    $engine = Expression::create();

    expect(fn () => $engine->jsonPath($expression, []))
        ->toThrow(JsonPathFilterSyntaxException::class);
})->with([
    'non-singular query on left of comparison' => '$[?@.tags[*] == "a"]',
    'non-singular query on right of comparison' => '$[?"a" == @.tags[*]]',
    'wrong arity for length()' => '$[?length() == 0]',
    'wrong arity for match()' => '$[?match(@.a)]',
    'literal passed to NodesType count()' => '$[?count("abc") == 1]',
    'ValueType function passed to NodesType value()' => '$[?value(length(@.a)) == 1]',
    'non-singular query passed to ValueType length()' => '$[?length(@.tags[*]) == 1]',
    'LogicalType function passed to ValueType length()' => '$[?length(match(@.a, "x")) == 1]',
    'LogicalType function in comparison' => '$[?match(@.a, "x") == true]',
    'ValueType function used as bare test-expr' => '$[?length(@.a)]',
    'ValueType function negated as bare test-expr' => '$[?!count(@.a)]',
    'literal boolean used as bare test-expr' => '$[?true]',
    'literal number negated as bare test-expr' => '$[?!1]',
]);

it('shares JsonPathBudget across filter sub-queries', function (): void {
    $evaluator = JsonPathEvaluator::withLimits([
        'maxNodesVisited' => 5,
    ]);

    $data = [
        ['nested' => ['a' => 1, 'b' => 2, 'c' => 3, 'd' => 4, 'e' => 5]],
        ['nested' => ['a' => 1, 'b' => 2, 'c' => 3, 'd' => 4, 'e' => 5]],
    ];

    expect(fn () => $evaluator->evaluate('$[?@..*]', $data))
        ->toThrow(SelectorEvaluationException::class, 'nodesVisited');
});

it('covers defensive comparator and evaluator fallback branches', function (): void {
    $comparator = new JsonComparator();

    expect($comparator->compare(1, 1, 'invalid'))->toBeFalse()
        ->and($comparator->equals((object) ['a' => 1], (object) ['a' => 1]))->toBeTrue()
        ->and($comparator->equals((object) ['a' => 1], ['a' => 1]))->toBeTrue()
        ->and($comparator->equals((object) ['a' => 1], (object) ['a' => 2]))->toBeFalse()
        ->and($comparator->equals([1, 2], [1, 3]))->toBeFalse()
        ->and($comparator->equals(Nothing::value(), Nothing::value()))->toBeTrue()
        ->and($comparator->equals(Nothing::value(), null))->toBeFalse()
        ->and($comparator->lessThan(1, '1'))->toBeFalse();

    $engine = new Rfc9535Engine();
    $functions = new JsonPathFunctions($engine);
    $ctx = new FilterContext([], 0, 0);

    expect($functions->resolveValue(['kind' => 'unknown'], [], $ctx))->toBe(Nothing::value())
        ->and($functions->evaluateFunction('unknown', [], [], $ctx))->toBe(Nothing::value());

    $evaluator = new PredicateEvaluator(new JsonPathBudget(), $functions);
    expect($evaluator->evaluatePredicate(['kind' => 'unknown'], [], $ctx))->toBeFalse()
        ->and($evaluator->evaluatePredicate(['kind' => 'logical', 'operator' => '&&'], [], $ctx))->toBeFalse();
});
