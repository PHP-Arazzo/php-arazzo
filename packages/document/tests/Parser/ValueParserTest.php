<?php

declare(strict_types=1);

namespace Alama\Arazzo\Tests\Document\Parser;

use Alama\Arazzo\Contracts\Spec\Enum\ExpressionType;
use Alama\Arazzo\Contracts\Spec\Expression;
use Alama\Arazzo\Contracts\Spec\Selector;
use Alama\Arazzo\Document\Parser\ParseContext;
use Alama\Arazzo\Document\Parser\RequestBodyParser;
use Alama\Arazzo\Document\Parser\ValueParser;

it('preserves arbitrary maps containing selector and type keys', function (): void {
    $parser = new ValueParser();
    $ctx = new ParseContext('/workflows/0/steps/0/parameters/0/value');

    // Domain map with non-selector type and extra keys
    $widget = ['type' => 'widget', 'selector' => '#app', 'label' => 'Primary'];
    expect($parser->parseValueOrSelector($widget, $ctx))->toBe($widget);

    // Domain map with non-selector type and no extra keys
    $nonSelectorType = ['type' => 'widget', 'selector' => '#app'];
    expect($parser->parseValueOrSelector($nonSelectorType, $ctx))->toBe($nonSelectorType);

    // Domain map with valid selector type string but extra unrelated domain key
    $extraKey = ['type' => 'jsonpath', 'selector' => '$.items', 'label' => 'Primary'];
    expect($parser->parseValueOrSelector($extraKey, $ctx))->toBe($extraKey);

    // Domain map with nested object type containing non-selector type or extra key
    $badTypeObj = ['type' => ['type' => 'widget', 'version' => '1.0'], 'selector' => '#app'];
    expect($parser->parseValueOrSelector($badTypeObj, $ctx))->toBe($badTypeObj);

    $extraTypeObjKey = ['type' => ['type' => 'xpath', 'version' => 'xpath-31', 'extra' => 'x'], 'selector' => '//item'];
    expect($parser->parseValueOrSelector($extraTypeObjKey, $ctx))->toBe($extraTypeObjKey);

    // Domain map with non-string selector value
    $nonStringSelector = ['type' => 'jsonpath', 'selector' => ['nested' => true]];
    expect($parser->parseValueOrSelector($nonStringSelector, $ctx))->toBe($nonStringSelector);

    // Nested runtime expressions inside preserved arbitrary maps are still parsed
    $withNestedExpr = ['type' => 'widget', 'selector' => '#app', 'label' => '{$inputs.label}'];
    $parsedWithExpr = $parser->parseValueOrSelector($withNestedExpr, $ctx);
    expect($parsedWithExpr)->toBeArray()
        ->and($parsedWithExpr['type'])->toBe('widget')
        ->and($parsedWithExpr['selector'])->toBe('#app')
        ->and($parsedWithExpr['label'])->toBeInstanceOf(Expression::class)
        ->and($parsedWithExpr['label']->raw)->toBe('{$inputs.label}');

    // Parameter and payload replacement callers preserve arbitrary maps as associative arrays
    $param = $parser->parseParameter([
        'name' => 'config',
        'in' => 'query',
        'value' => $widget,
    ], new ParseContext('/workflows/0/steps/0/parameters/0'));
    expect($param->value)->toBe($widget);

    $replacement = (new RequestBodyParser($parser))->parsePayloadReplacement([
        'target' => '/ui',
        'value' => $widget,
    ], new ParseContext('/workflows/0/steps/0/requestBody/replacements/0'));
    expect($replacement->value)->toBe($widget);
});

it('still parses valid Selector maps as Selector DTOs', function (): void {
    $parser = new ValueParser();
    $ctx = new ParseContext('/test');

    $simple = $parser->parseValueOrSelector([
        'type' => 'jsonpath',
        'selector' => '$.items[0].id',
    ], $ctx);
    expect($simple)->toBeInstanceOf(Selector::class)
        ->and($simple->type)->toBe(ExpressionType::JsonPath)
        ->and($simple->selector)->toBe('$.items[0].id');

    $full = $parser->parseValueOrSelector([
        'context' => '$response.body',
        'type' => ['type' => 'xpath', 'version' => 'xpath-31'],
        'selector' => '//ns:item',
        'namespaces' => ['ns' => 'https://example.com/ns'],
    ], $ctx);
    expect($full)->toBeInstanceOf(Selector::class)
        ->and($full->context)->toBe('$response.body')
        ->and($full->type)->toBe(ExpressionType::XPath)
        ->and($full->version)->toBe('xpath-31')
        ->and($full->selector)->toBe('//ns:item')
        ->and($full->namespaces)->toBe(['ns' => 'https://example.com/ns']);

    $pointer = $parser->parseValueOrSelector([
        'type' => 'jsonpointer',
        'selector' => '/data/id',
    ], $ctx);
    expect($pointer)->toBeInstanceOf(Selector::class)
        ->and($pointer->type)->toBe(ExpressionType::JsonPointer)
        ->and($pointer->selector)->toBe('/data/id');
});
