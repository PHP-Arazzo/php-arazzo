<?php

declare(strict_types=1);

namespace Alama\Arazzo\Tests\Validation\Rules;

use Alama\Arazzo\Contracts\Spec\PayloadReplacement;
use Alama\Arazzo\Contracts\Spec\RequestBody;
use Alama\Arazzo\Contracts\Validation\ErrorCollector;
use Alama\Arazzo\Contracts\Validation\SymbolTable;
use Alama\Arazzo\Document\Document;
use Alama\Arazzo\Document\Plugins\ValidationRule\StepRequestBodyReplacementsTargetRule;
use Alama\Arazzo\Tests\Support\Fx;

it('skips steps without body and flags invalid json pointer targets', function (): void {
    $doc = Fx::doc(workflows: [
        Fx::wf('w', [
            Fx::step('a', 'op', body: null),
            Fx::step('b', 'op', body: new RequestBody(null, null, [
                new PayloadReplacement('no-slash', 'v'),
                new PayloadReplacement('/bad~2escape', 'v'),
                new PayloadReplacement('/ok', 'v'),
                new PayloadReplacement('/escaped~0tilde~1slash', 'v'),
                new PayloadReplacement('', 'v'),
            ])),
        ]),
    ]);
    $ec = new ErrorCollector();
    (new StepRequestBodyReplacementsTargetRule())->check($doc, SymbolTable::build($doc), $ec);
    expect($ec->errors())->toHaveCount(2)
        ->and($ec->errors()[0]->path)->toBe('/workflows/0/steps/1/requestBody/replacements/0/target')
        ->and($ec->errors()[1]->path)->toBe('/workflows/0/steps/1/requestBody/replacements/1/target');
});

it('accepts jsonpath xpath and root pointer targets', function (): void {
    $yaml = <<<'YAML'
arazzo: 1.1.0
info:
  title: Replacement Targets
  version: 1.0.0
sourceDescriptions:
  - name: api
    url: https://api.example.com/openapi.yaml
    type: openapi
workflows:
  - workflowId: main
    steps:
      - stepId: updateJson
        operationId: updateOrder
        requestBody:
          contentType: application/json
          payload:
            user:
              name: old
          replacements:
            - target: $.user.name
              targetSelectorType: jsonpath
              value: new
            - target: order/id
              targetSelectorType: xpath
              value: '123'
            - target: ''
              value: '{"replaced": true}'
YAML;

    $document = Document::make();
    $parsed = $document->loadFromYaml($yaml);
    $result = $document->validate($parsed);

    $targetErrors = array_values(array_filter(
        $result->errors,
        static fn ($e): bool => $e->code === 'step.request_body_replacements_target',
    ));

    expect($targetErrors)->toBeEmpty()
        ->and($result->errors)->toBeEmpty();
});

it('accepts expression type object targetSelectorType forms', function (): void {
    $doc = Fx::doc(workflows: [
        Fx::wf('w', [
            Fx::step('s', 'op', body: new RequestBody('application/json', null, [
                new PayloadReplacement('$.items[0].name', 'v', ['type' => 'jsonpath', 'version' => 'rfc9535']),
                new PayloadReplacement('$', 'v', ['type' => 'jsonpath', 'version' => 'rfc9535']),
                new PayloadReplacement('$[\'a\']', 'v', 'jsonpath'),
                new PayloadReplacement('order/id', 'v', ['type' => 'xpath', 'version' => 'xpath-30']),
                new PayloadReplacement('//order/id', 'v', 'xpath'),
                new PayloadReplacement('', 'v', ['type' => 'jsonpointer']),
                new PayloadReplacement('/a/b', 'v', 'jsonpointer'),
            ])),
        ]),
    ]);
    $ec = new ErrorCollector();
    (new StepRequestBodyReplacementsTargetRule())->check($doc, SymbolTable::build($doc), $ec);

    expect($ec->errors())->toBeEmpty();
});

it('defaults omitted targetSelectorType to xpath for XML media types', function (string $contentType): void {
    $doc = Fx::doc(workflows: [
        Fx::wf('w', [
            Fx::step('s', 'op', body: new RequestBody($contentType, null, [
                new PayloadReplacement('order/id', '123'),
                new PayloadReplacement('/order/id', '123'),
                new PayloadReplacement('//order/id', '123'),
            ])),
        ]),
    ]);
    $ec = new ErrorCollector();
    (new StepRequestBodyReplacementsTargetRule())->check($doc, SymbolTable::build($doc), $ec);

    expect($ec->errors())->toBeEmpty();
})->with([
    'application/xml' => ['application/xml'],
    'text/xml' => ['text/xml'],
    'application/soap+xml with charset' => ['application/soap+xml; charset=utf-8'],
    'uppercase XML media type' => ['Application/Atom+XML'],
]);

it('rejects invalid targets for each selector type', function (
    ?string $contentType,
    string $target,
    mixed $selectorType,
): void {
    $doc = Fx::doc(workflows: [
        Fx::wf('w', [
            Fx::step('s', 'op', body: new RequestBody($contentType, null, [
                new PayloadReplacement($target, 'v', $selectorType),
            ])),
        ]),
    ]);
    $ec = new ErrorCollector();
    (new StepRequestBodyReplacementsTargetRule())->check($doc, SymbolTable::build($doc), $ec);

    expect($ec->errors())->toHaveCount(1)
        ->and($ec->errors()[0]->code)->toBe('step.request_body_replacements_target')
        ->and($ec->errors()[0]->path)->toBe('/workflows/0/steps/0/requestBody/replacements/0/target');
})->with([
    'jsonpointer missing slash' => ['application/json', 'user.name', null],
    'jsonpointer trailing tilde' => ['application/json', '/foo~', 'jsonpointer'],
    'jsonpointer invalid tilde escape' => ['application/json', '/foo~2bar', 'jsonpointer'],
    'jsonpath empty' => ['application/json', '', 'jsonpath'],
    'jsonpath pointer syntax' => ['application/json', '/user/name', 'jsonpath'],
    'jsonpath bare property' => ['application/json', 'user.name', 'jsonpath'],
    'jsonpath invalid root suffix' => ['application/json', '$foo', 'jsonpath'],
    'xpath empty explicit' => ['application/json', '', 'xpath'],
    'xpath whitespace explicit' => ['application/json', '   ', 'xpath'],
    'xpath empty xml default' => ['application/xml', '', null],
    'xpath whitespace xml default' => ['text/xml; charset=utf-8', '   ', null],
]);
