<?php

declare(strict_types=1);

namespace Alama\Arazzo\Tests\Plugins;

use Alama\Arazzo\Contracts\Spec\Enum\ExpressionType;
use Alama\Arazzo\Expression\Exceptions\SelectorEvaluationException;
use Alama\Arazzo\Expression\JsonPathEvaluator;
use Alama\Arazzo\Expression\Plugins\Selector\JsonPathSelectorPlugin;

it('supports only the jsonpath expression type', function () {
    $plugin = new JsonPathSelectorPlugin();

    expect($plugin->supports(ExpressionType::JsonPath))->toBeTrue();
    expect($plugin->supports(ExpressionType::XPath))->toBeFalse();
    expect($plugin->supports(ExpressionType::JsonPointer))->toBeFalse();
});

it('advertises rfc9535 as the supported version', function () {
    $plugin = new JsonPathSelectorPlugin();

    expect($plugin->supportedVersions())->toBe(['rfc9535']);
});

it('returns null for a non-array/object root value', function () {
    $plugin = new JsonPathSelectorPlugin();

    expect($plugin->evaluate('not-a-root', '$.x', null))->toBeNull();
    expect($plugin->evaluate(42, '$.x', null))->toBeNull();
    expect($plugin->evaluate(null, '$.x', null))->toBeNull();
});

it('delegates evaluation to its evaluator', function () {
    $evaluator = new JsonPathEvaluator();
    $plugin = new JsonPathSelectorPlugin($evaluator);

    expect($plugin->evaluate(['a' => 1], '$.a', null))->toBe(1)
        ->and($plugin->evaluate(['a' => 1], '$.a', 'rfc9535'))->toBe(1);
});

it('rejects unsupported jsonpath versions before checking root shape', function (mixed $root) {
    $plugin = new JsonPathSelectorPlugin();

    expect(fn () => $plugin->evaluate($root, '$.a', 'draft-99'))
        ->toThrow(SelectorEvaluationException::class, 'draft-99');

    try {
        $plugin->evaluate($root, '$.a', 'draft-99');
    } catch (SelectorEvaluationException $e) {
        expect($e->codeId)->toBe('selector.unsupported_jsonpath_version');
    }
})->with([
    'structured root' => [['a' => 1]],
    'scalar root' => ['not-a-root'],
    'null root' => [null],
]);
