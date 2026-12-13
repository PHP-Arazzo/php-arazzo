<?php

declare(strict_types=1);

use Alama\Arazzo\Contracts\Exceptions\SelectorEvaluationException;
use Alama\Arazzo\Contracts\Spec\PayloadReplacement;
use Alama\Arazzo\Contracts\Spec\RequestBody;
use Alama\Arazzo\Contracts\Spec\Step;
use Alama\Arazzo\Contracts\Spec\StepFlow;
use Alama\Arazzo\Contracts\Spec\StepIo;
use Alama\Arazzo\Contracts\Spec\StepTarget;
use Alama\Arazzo\Contracts\State\WorkflowContext;
use Alama\Arazzo\Expression\Criteria\JsonPathMutator;
use Alama\Arazzo\Expression\Criteria\PayloadReplacer;
use Alama\Arazzo\Expression\Data\JsonPathBudget;
use Alama\Arazzo\Expression\Expression;
use Alama\Arazzo\Tests\Expression\Support\TestExpression;

function replacerStep(array $replacements, ?string $contentType = 'application/json'): Step
{
    return new Step(
        stepId: 'replace_step',
        description: null,
        target: new StepTarget(),
        flow: new StepFlow(),
        io: new StepIo(
            requestBody: new RequestBody(
                contentType: $contentType,
                payload: null,
                replacements: $replacements,
            ),
        ),
    );
}

// S1 (R1): JSONPath payload replacement mutates scalar, object, array, null, and nested leaves
it('replaces jsonpath selector targets', function (): void {
    $expression = Expression::make();

    // Scalar leaf without requiring an unused WorkflowContext.
    $scalarStep = replacerStep([
        new PayloadReplacement(target: '$.user.name', value: 'new', targetSelectorType: 'jsonpath'),
    ]);
    expect(PayloadReplacer::apply($expression, $scalarStep, ['user' => ['name' => 'old']]))
        ->toBe(['user' => ['name' => 'new']]);

    // Object and array leaves, plus falsy/null leaves and Expression Type Object form.
    $complexStep = replacerStep([
        new PayloadReplacement(target: '$.user.profile', value: ['bio' => 'updated'], targetSelectorType: 'jsonpath'),
        new PayloadReplacement(target: '$.user.tags', value: ['php', 'arazzo'], targetSelectorType: ['type' => 'jsonpath', 'version' => 'rfc9535']),
        new PayloadReplacement(target: '$.user.nullable', value: 'filled', targetSelectorType: 'jsonpath'),
        new PayloadReplacement(target: '$.user.count', value: 42, targetSelectorType: 'jsonpath'),
        new PayloadReplacement(target: '$.user.active', value: true, targetSelectorType: 'jsonpath'),
        new PayloadReplacement(target: '$.items[0].sku', value: 'SKU-1', targetSelectorType: 'jsonpath'),
        new PayloadReplacement(target: '$.items[-1].sku', value: 'SKU-LAST', targetSelectorType: 'jsonpath'),
        new PayloadReplacement(target: "$['meta']['x.y']", value: 'dotted', targetSelectorType: 'jsonpath'),
    ]);

    $result = PayloadReplacer::apply($expression, $complexStep, [
        'user' => [
            'profile' => ['bio' => 'old', 'extra' => 1],
            'tags' => ['legacy'],
            'nullable' => null,
            'count' => 0,
            'active' => false,
        ],
        'items' => [
            ['sku' => 'A'],
            ['sku' => 'B'],
        ],
        'meta' => [
            'x.y' => 'before',
        ],
    ]);

    expect($result)->toBe([
        'user' => [
            'profile' => ['bio' => 'updated'],
            'tags' => ['php', 'arazzo'],
            'nullable' => 'filled',
            'count' => 42,
            'active' => true,
        ],
        'items' => [
            ['sku' => 'SKU-1'],
            ['sku' => 'SKU-LAST'],
        ],
        'meta' => [
            'x.y' => 'dotted',
        ],
    ]);
});

// S1 / C1: JSONPath wildcards, filters, slices, unions, recursive descent, root, and unmatched paths
it('replaces jsonpath multi-match selectors and leaves unmatched paths intact', function (): void {
    $expression = Expression::make();

    $step = replacerStep([
        new PayloadReplacement(target: '$.items[*].status', value: 'shipped', targetSelectorType: 'jsonpath'),
        new PayloadReplacement(target: "$.items[?@.sku == 'B2'].price", value: 99, targetSelectorType: 'jsonpath'),
        new PayloadReplacement(target: '$.scores[0:2]', value: 100, targetSelectorType: 'jsonpath'),
        new PayloadReplacement(target: '$..secret', value: '[REDACTED]', targetSelectorType: 'jsonpath'),
        new PayloadReplacement(target: '$.does.not.exist', value: 'ignored', targetSelectorType: 'jsonpath'),
    ]);

    $body = [
        'items' => [
            ['sku' => 'A1', 'price' => 10, 'status' => 'new'],
            ['sku' => 'B2', 'price' => 20, 'status' => 'new'],
        ],
        'scores' => [1, 2, 3],
        'auth' => ['secret' => 's1', 'nested' => ['secret' => 's2']],
    ];

    expect(PayloadReplacer::apply($expression, $step, $body))->toBe([
        'items' => [
            ['sku' => 'A1', 'price' => 10, 'status' => 'shipped'],
            ['sku' => 'B2', 'price' => 99, 'status' => 'shipped'],
        ],
        'scores' => [100, 100, 3],
        'auth' => ['secret' => '[REDACTED]', 'nested' => ['secret' => '[REDACTED]']],
    ]);

    // Root replacement with `$`.
    $rootStep = replacerStep([
        new PayloadReplacement(target: '$', value: ['replaced' => true], targetSelectorType: 'jsonpath'),
    ]);
    expect(PayloadReplacer::apply($expression, $rootStep, ['old' => 1]))
        ->toBe(['replaced' => true]);
});

// S2 (R2): XPath targets starting with `/` route to XPath resolver instead of JSON Pointer
it('routes leading slash xpath targets correctly', function (): void {
    $xpathCalls = [];
    $spy = new class($xpathCalls) extends TestExpression
    {
        /** @var list<array{expr: string, data: mixed, version: ?string, namespaces: ?array<string, string>}> */
        public array $calls;

        /**
         * @param  list<array{expr: string, data: mixed, version: ?string, namespaces: ?array<string, string>}>  $calls
         */
        public function __construct(array &$calls)
        {
            $this->calls = &$calls;
        }

        public function xpath(string $expression, mixed $data, ?string $version = null, ?array $namespaces = null): mixed
        {
            $this->calls[] = [
                'expr' => $expression,
                'data' => $data,
                'version' => $version,
                'namespaces' => $namespaces,
            ];

            return '1';
        }
    };

    $step = replacerStep([
        new PayloadReplacement(target: '/order/id', value: '99', targetSelectorType: 'xpath'),
    ]);

    $replaced = PayloadReplacer::apply($spy, $step, ['order' => ['id' => '1']]);

    expect($xpathCalls)->toHaveCount(1)
        ->and($xpathCalls[0]['expr'])->toBe('/order/id')
        ->and($xpathCalls[0]['data'])->toBeInstanceOf(DOMDocument::class)
        ->and($replaced)->toBe(['order' => ['id' => '99']]);

    // Real Expression facade with leading-`/` XPath must NOT crash DomXpathEvaluator on array bodies
    // and must NOT create missing paths like JSON Pointer would.
    $realExpression = Expression::make();

    $matchedStep = replacerStep([
        new PayloadReplacement(target: '/order/id', value: '99', targetSelectorType: 'xpath'),
    ]);
    expect(PayloadReplacer::apply($realExpression, $matchedStep, ['order' => ['id' => '1', 'total' => 50]]))
        ->toBe(['order' => ['id' => '99', 'total' => 50]]);

    // Unmatched XPath target must leave array untouched (JSON Pointer would have created ['order' => ['id' => '99']]).
    expect(PayloadReplacer::apply($realExpression, $matchedStep, ['other' => ['id' => '1']]))
        ->toBe(['other' => ['id' => '1']]);

    // Empty body must not crash DomXpathEvaluator.
    expect(PayloadReplacer::apply($realExpression, $matchedStep, []))
        ->toBe([]);

    // XPath 1-based positional predicate on list items proves XPath evaluation rather than JSON Pointer.
    $indexedStep = replacerStep([
        new PayloadReplacement(target: '/order/items[2]/sku', value: 'UPDATED', targetSelectorType: ['type' => 'xpath', 'version' => 'xpath-31']),
    ]);
    expect(PayloadReplacer::apply($realExpression, $indexedStep, [
        'order' => [
            'items' => [
                ['sku' => 'FIRST'],
                ['sku' => 'SECOND'],
            ],
        ],
    ]))->toBe([
        'order' => [
            'items' => [
                ['sku' => 'FIRST'],
                ['sku' => 'UPDATED'],
            ],
        ],
    ]);

    // Multi-root array body works safely with leading-`/` and `//` XPath.
    $multiRootStep = replacerStep([
        new PayloadReplacement(target: '/order/id', value: '99', targetSelectorType: 'xpath'),
        new PayloadReplacement(target: '//tag', value: 'vip', targetSelectorType: 'xpath'),
    ]);
    expect(PayloadReplacer::apply($realExpression, $multiRootStep, [
        'order' => ['id' => '1'],
        'meta' => ['tag' => 'std', 'version' => 2],
    ]))->toBe([
        'order' => ['id' => '99'],
        'meta' => ['tag' => 'vip', 'version' => 2],
    ]);

    // XML string wrapped inside an array body mutates the XML document cleanly with namespaces.
    $xmlStep = replacerStep([
        new PayloadReplacement(
            target: '/ns:order/ns:id',
            value: '99',
            targetSelectorType: [
                'type' => 'xpath',
                'version' => 'xpath-10',
                'namespaces' => ['ns' => 'urn:orders'],
            ],
        ),
    ], 'application/xml');

    $xmlResult = PayloadReplacer::apply($realExpression, $xmlStep, [
        'xml' => '<ns:order xmlns:ns="urn:orders"><ns:id>1</ns:id></ns:order>',
    ]);

    expect($xmlResult['xml'])->toContain('<ns:id>99</ns:id>');
});

// S3 (R3): JSON Pointer setAtPointer supports //a, root "", and /- append per RFC 6901
it('handles rfc6901 pointer edge cases', function (): void {
    $expression = Expression::make();

    // 1. Leading empty-string key `//a` (must write $body['']['a'], not $body['a']).
    $emptyKeyStep = replacerStep([
        new PayloadReplacement(target: '//a', value: 'empty-parent'),
        new PayloadReplacement(target: '/', value: 'root-empty-key'),
    ]);
    expect(PayloadReplacer::apply($expression, $emptyKeyStep, ['' => ['a' => 'old']]))
        ->toBe(['' => 'root-empty-key']);

    $nestedEmptyKeyStep = replacerStep([
        new PayloadReplacement(target: '//a', value: 'nested-val'),
    ]);
    expect(PayloadReplacer::apply($expression, $nestedEmptyKeyStep, []))
        ->toBe(['' => ['a' => 'nested-val']]);

    // 2. Root `""` replacement replaces the entire body array.
    $rootStep = replacerStep([
        new PayloadReplacement(target: '', value: ['replaced' => true]),
    ]);
    expect(PayloadReplacer::apply($expression, $rootStep, ['old' => 'data']))
        ->toBe(['replaced' => true]);

    // 3. RFC 6901 `/-` array append appends to list arrays and sets `-` key on associative objects.
    $appendStep = replacerStep([
        new PayloadReplacement(target: '/items/-', value: 'c'),
        new PayloadReplacement(target: '/emptyList/-', value: 'first'),
        new PayloadReplacement(target: '/obj/-', value: 'literal-dash'),
        new PayloadReplacement(target: '/a~1b/c~0d', value: 'escaped'),
    ]);
    expect(PayloadReplacer::apply($expression, $appendStep, [
        'items' => ['a', 'b'],
        'emptyList' => [],
        'obj' => ['existing' => 1],
    ]))->toBe([
        'items' => ['a', 'b', 'c'],
        'emptyList' => ['first'],
        'obj' => ['existing' => 1, '-' => 'literal-dash'],
        'a/b' => ['c~d' => 'escaped'],
    ]);
});

// C1: End-to-end mixed replacements (JSON Pointer + JSONPath + XPath) with WorkflowContext & custom resolver
it('applies mixed json pointer, jsonpath, and xpath replacements end to end', function (): void {
    $expression = Expression::make();
    $context = new WorkflowContext(
        definitionId: 'def-mix',
        inputs: [
            'newName' => 'Grace',
            'extraItem' => 'cherry',
            'orderId' => 'ORD-99',
        ],
    );

    $step = replacerStep([
        new PayloadReplacement(target: '/items/-', value: '$inputs.extraItem'),
        new PayloadReplacement(target: '$.user.name', value: '$inputs.newName', targetSelectorType: 'jsonpath'),
        new PayloadReplacement(target: '/order/id', value: '$inputs.orderId', targetSelectorType: 'xpath'),
    ]);

    $body = [
        'items' => ['apple', 'banana'],
        'user' => ['name' => 'Ada'],
        'order' => ['id' => 'ORD-1'],
    ];

    expect($expression->replacePayload($step, $body, null, $context))->toBe([
        'items' => ['apple', 'banana', 'cherry'],
        'user' => ['name' => 'Grace'],
        'order' => ['id' => 'ORD-99'],
    ]);
});

it('handles additional pointer, jsonpath, and xpath edge cases safely', function (): void {
    $expression = Expression::make();

    // No requestBody or empty replacements returns body verbatim.
    $noBodyStep = new Step('s', null, new StepTarget(), new StepFlow(), new StepIo());
    expect(PayloadReplacer::apply($expression, $noBodyStep, ['a' => 1]))->toBe(['a' => 1]);
    expect(PayloadReplacer::apply($expression, replacerStep([]), ['a' => 1]))->toBe(['a' => 1]);

    // Explicit jsonpointer, intermediate /- append, non-array root ignored, scalar intermediate replaced, and custom resolver.
    $pointerEdgeStep = replacerStep([
        new PayloadReplacement(target: '', value: 'not-an-array', targetSelectorType: 'jsonpointer'),
        new PayloadReplacement(target: '/items/-/sku', value: 'B2', targetSelectorType: ['type' => 'jsonpointer']),
        new PayloadReplacement(target: '/scalar/child', value: 'nested'),
        new PayloadReplacement(target: 'bare-non-pointer', value: 'ignored'),
    ]);
    $pointerResult = PayloadReplacer::apply(
        $expression,
        $pointerEdgeStep,
        ['items' => [['sku' => 'A1']], 'scalar' => 'old'],
        static fn (PayloadReplacement $r): mixed => is_string($r->value) ? strtoupper($r->value) : $r->value,
    );
    expect($pointerResult)->toBe([
        'items' => [['sku' => 'A1'], ['sku' => 'B2']],
        'scalar' => ['child' => 'NESTED'],
    ]);

    // JSONPath unions, reverse/zero slices, non-list/scalar/out-of-bounds guards, and non-array root replacement.
    $jsonPathEdgeStep = replacerStep([
        new PayloadReplacement(target: "$['a','b']", value: 'AB', targetSelectorType: 'jsonpath'),
        new PayloadReplacement(target: '$.nums[2:0:-1]', value: 0, targetSelectorType: 'jsonpath'),
        new PayloadReplacement(target: '$.nums[0:2:0]', value: 999, targetSelectorType: 'jsonpath'),
        new PayloadReplacement(target: '$.a[0]', value: 'noop', targetSelectorType: 'jsonpath'),
        new PayloadReplacement(target: '$.nums[99]', value: 'noop', targetSelectorType: 'jsonpath'),
        new PayloadReplacement(target: '$.a.*', value: 'noop', targetSelectorType: 'jsonpath'),
        new PayloadReplacement(target: '$.a[?@.x == 1]', value: 'noop', targetSelectorType: 'jsonpath'),
        new PayloadReplacement(target: '$', value: 'scalar-root-ignored', targetSelectorType: 'jsonpath'),
    ]);
    expect(PayloadReplacer::apply($expression, $jsonPathEdgeStep, [
        'a' => 'oldA',
        'b' => 'oldB',
        'nums' => [10, 20, 30],
    ]))->toBe([
        'a' => 'AB',
        'b' => 'AB',
        'nums' => [10, 0, 0],
    ]);

    // XPath attributes, boolean/null scalars, list root, invalid XML keys, numeric-only array, wrapped DOMDocument, and invalid XML.
    $xpathAttrStep = replacerStep([
        new PayloadReplacement(target: '/order/@currency', value: 'EUR', targetSelectorType: 'xpath'),
        new PayloadReplacement(target: '/order/id', value: '42', targetSelectorType: 'xpath'),
    ]);
    expect(PayloadReplacer::apply($expression, $xpathAttrStep, [
        'order' => [
            '@currency' => 'USD',
            '@bad attr' => 'skip',
            'bad key' => 'skip',
            0 => 'skip',
            'flag' => true,
            'off' => false,
            'empty' => null,
            'id' => '1',
        ],
    ]))->toBe([
        'order' => [
            '@currency' => 'EUR',
            '@bad attr' => 'skip',
            'bad key' => 'skip',
            0 => 'skip',
            'flag' => true,
            'off' => false,
            'empty' => null,
            'id' => '42',
        ],
    ]);

    // Single-key list root wraps cleanly in synthetic root.
    $listRootStep = replacerStep([
        new PayloadReplacement(target: '/items[2]', value: 'SECOND', targetSelectorType: 'xpath'),
    ]);
    expect(PayloadReplacer::apply($expression, $listRootStep, ['items' => ['a', 'b']]))
        ->toBe(['items' => ['a', 'SECOND']]);

    // Numeric-only array and malformed/non-XML wrapped strings never crash.
    expect(PayloadReplacer::apply($expression, $xpathAttrStep, [1, 2, 3]))->toBe([1, 2, 3]);
    expect(PayloadReplacer::apply($expression, $xpathAttrStep, ['xml' => '<broken']))->toBe(['xml' => '<broken']);
    expect(PayloadReplacer::apply($expression, $xpathAttrStep, ['text' => 'plain']))->toBe(['text' => 'plain']);

    // Wrapped DOMDocument mutates element, attribute, and text nodes in place.
    $dom = new DOMDocument();
    $dom->loadXML('<order currency="USD"><id>1</id><note>hi</note></order>');
    $domStep = replacerStep([
        new PayloadReplacement(target: '/order/id', value: '77', targetSelectorType: 'xpath'),
        new PayloadReplacement(target: '/order/@currency', value: 'GBP', targetSelectorType: 'xpath'),
        new PayloadReplacement(target: '/order/note/text()', value: 'bye', targetSelectorType: 'xpath'),
    ]);
    PayloadReplacer::apply($expression, $domStep, ['dom' => $dom]);
    expect($dom->saveXML($dom->documentElement))
        ->toBe('<order currency="GBP"><id>77</id><note>bye</note></order>');
});

it('enforces jsonpath admission budgets in JsonPathMutator', function (): void {
    $budget = new JsonPathBudget(
        maxExpressionLength: 10,
        maxSelectorDepth: 2,
        maxNodesVisited: 100,
        maxResultSetSize: 1,
    );
    $mutator = new JsonPathMutator($budget);

    $body = ['a' => ['b' => ['c' => 1]]];
    expect(fn () => $mutator->replace($body, '$.aaaaaaaaaaa', 'x'))
        ->toThrow(SelectorEvaluationException::class);
    expect(fn () => $mutator->replace($body, '$.a.b.c', 'x'))
        ->toThrow(SelectorEvaluationException::class);

    $listBody = ['x' => [1, 2, 3]];
    expect(fn () => $mutator->replace($listBody, '$.x[*]', 'y'))
        ->toThrow(SelectorEvaluationException::class);
});
