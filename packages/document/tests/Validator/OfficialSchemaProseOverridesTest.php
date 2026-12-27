<?php

declare(strict_types=1);

namespace Tests\Validator;

use Alama\Arazzo\Contracts\Spec\ArazzoDocument;
use Alama\Arazzo\Contracts\Spec\Components;
use Alama\Arazzo\Contracts\Spec\Info;
use Alama\Arazzo\Contracts\Validation\ErrorCollector;
use Alama\Arazzo\Contracts\Validation\SymbolTable;
use Alama\Arazzo\Document\Plugins\ValidationRule\OfficialSchemaRule;
use Alama\Arazzo\Expression\Plugins\ValidationRule\JsonPathCriterionConditionRule;

/**
 * @param  list<array<string, mixed>>  $steps
 * @param  array<string, mixed>|null  $components
 * @return array<string, mixed>
 */
function proseRaw(
    string $version,
    array $steps,
    ?array $components = null,
    string $sourceType = 'openapi',
): array {
    $raw = [
        'arazzo' => $version,
        'info' => ['title' => 'T', 'version' => '1'],
        'sourceDescriptions' => [[
            'name' => 'api',
            'url' => 'https://api.test/description.yaml',
            'type' => $sourceType,
        ]],
        'workflows' => [[
            'workflowId' => 'w',
            'steps' => $steps,
        ]],
    ];

    if ($components !== null) {
        $raw['components'] = $components;
    }

    return $raw;
}

function proseDoc(array $raw): ArazzoDocument
{
    return new ArazzoDocument(
        arazzo: (string) $raw['arazzo'],
        info: new Info('T', null, null, '1'),
        sourceDescriptions: [],
        workflows: [],
        components: new Components([], [], [], []),
        specificationExtensions: [],
        rawRoot: $raw,
    );
}

/**
 * @param  array<string, mixed>  $raw
 */
function proseErrors(array $raw): ErrorCollector
{
    $doc = proseDoc($raw);
    $errors = new ErrorCollector();

    (new OfficialSchemaRule())->check($doc, SymbolTable::build($doc), $errors);

    return $errors;
}

it('accepts a 1.0 criterion type given as a Criterion Expression Type Object', function (): void {
    $errors = proseErrors(proseRaw('1.0.1', [[
        'stepId' => 's',
        'operationId' => 'getPet',
        'successCriteria' => [[
            'context' => '$response.body',
            'condition' => '$.name',
            'type' => ['type' => 'jsonpath', 'version' => 'draft-goessner-dispatch-jsonpath-00'],
        ]],
    ]]));

    expect($errors->errors())->toBeEmpty();
});

it('rejects a 1.0 criterion type object that is not a Criterion Expression Type Object', function (): void {
    $errors = proseErrors(proseRaw('1.0.1', [[
        'stepId' => 's',
        'operationId' => 'getPet',
        'successCriteria' => [[
            'context' => '$response.body',
            'condition' => '$.name',
            'type' => ['kind' => 'body'],
        ]],
    ]]));

    expect($errors->errors())->not->toBeEmpty()
        ->and($errors->errors()[0]->code)->toBe('schema.invalid');
});

it('rejects a 1.0 jsonpath condition that is not a JSONPath query', function (): void {
    $doc = proseDoc(proseRaw('1.0.1', [[
        'stepId' => 's',
        'operationId' => 'getToken',
        'successCriteria' => [[
            'context' => '$response.body',
            'condition' => '$.access_token != null',
            'type' => 'jsonpath',
        ]],
    ]]));
    $errors = new ErrorCollector();
    (new JsonPathCriterionConditionRule())->check($doc, SymbolTable::build($doc), $errors);

    expect($errors->errors())->toHaveCount(1)
        ->and($errors->errors()[0]->code)->toBe('expr.jsonpath_condition')
        ->and($errors->errors()[0]->message)->toContain('JSONPath')
        ->and($errors->errors()[0]->path)->toBe('/workflows/0/steps/0/successCriteria/0/condition');
});

it('rejects a 1.1 jsonpath condition that is not a JSONPath query', function (): void {
    $doc = proseDoc(proseRaw('1.1.0', [[
        'stepId' => 's',
        'operationId' => 'getToken',
        'successCriteria' => [[
            'context' => '$response.body',
            'condition' => '$.access_token != null',
            'type' => 'jsonpath',
        ]],
    ]]));
    $errors = new ErrorCollector();
    (new JsonPathCriterionConditionRule())->check($doc, SymbolTable::build($doc), $errors);

    expect($errors->errors())->toHaveCount(1)
        ->and($errors->errors()[0]->code)->toBe('expr.jsonpath_condition')
        ->and($errors->errors()[0]->message)->toContain('JSONPath');
});

it('rejects a 1.0 reusable object value that is not a string', function (): void {
    $errors = proseErrors(proseRaw('1.0.1', [[
        'stepId' => 's',
        'operationId' => 'findPets',
        'parameters' => [['reference' => '$components.parameters.page', 'value' => 1]],
    ]], [
        'parameters' => ['page' => ['name' => 'page', 'in' => 'query', 'value' => '1']],
    ]));

    expect($errors->errors())->toHaveCount(1)
        ->and($errors->errors()[0]->code)->toBe('schema.invalid')
        ->and($errors->errors()[0]->message)->toContain('string')
        ->and($errors->errors()[0]->path)->toBe('/workflows/0/steps/0/parameters/0/value');
});

it('does not enforce the contested 1.1 reusable object value typing', function (): void {
    $errors = proseErrors(proseRaw('1.1.0', [[
        'stepId' => 's',
        'operationId' => 'findPets',
        'parameters' => [['reference' => '$components.parameters.page', 'value' => 1]],
    ]], [
        'parameters' => ['page' => ['name' => 'page', 'in' => 'query', 'value' => '1']],
    ]));

    expect($errors->errors())->toBeEmpty();
});

it('accepts literal values in 1.1 payload replacements', function (): void {
    $errors = proseErrors(proseRaw('1.1.0', [[
        'stepId' => 's',
        'operationId' => 'updateItem',
        'requestBody' => [
            'contentType' => 'application/json',
            'replacements' => [
                ['target' => '/count', 'value' => 42],
                ['target' => '/enabled', 'value' => true],
                ['target' => '/items', 'value' => [1, 'two', null]],
                ['target' => '/metadata', 'value' => ['label' => 'example', 'count' => 42]],
                ['target' => '/optional', 'value' => null],
            ],
        ],
    ]]));

    expect($errors->errors())->toBeEmpty();
});

it('accepts an async step that selects its operation with operationId', function (): void {
    $errors = proseErrors(proseRaw('1.1.0', [[
        'stepId' => 's',
        'operationId' => 'createUser',
        'action' => 'send',
    ]], sourceType: 'asyncapi'));

    expect($errors->errors())->toBeEmpty();
});

it('accepts an async step that selects its channel with channelPath', function (): void {
    $errors = proseErrors(proseRaw('1.1.0', [[
        'stepId' => 's',
        'channelPath' => 'createUser',
        'action' => 'receive',
    ]], sourceType: 'asyncapi'));

    expect($errors->errors())->toBeEmpty();
});

it('rejects an async step with an unknown action', function (): void {
    $errors = proseErrors(proseRaw('1.1.0', [[
        'stepId' => 's',
        'operationId' => 'createUser',
        'action' => 'invalid',
    ]], sourceType: 'asyncapi'));

    expect($errors->errors())->not->toBeEmpty()
        ->and($errors->errors()[0]->code)->toBe('schema.invalid');
});

it('rejects an async step that declares both operationId and channelPath', function (): void {
    $errors = proseErrors(proseRaw('1.1.0', [[
        'stepId' => 's',
        'operationId' => 'createUser',
        'channelPath' => 'createUser',
        'action' => 'send',
    ]], sourceType: 'asyncapi'));

    expect($errors->errors())->not->toBeEmpty()
        ->and($errors->errors()[0]->code)->toBe('schema.invalid');
});

it('rejects an async send step that declares correlationId', function (): void {
    $errors = proseErrors(proseRaw('1.1.0', [[
        'stepId' => 's',
        'action' => 'send',
        'channelPath' => 'createUser',
        'correlationId' => 'id123',
    ]], sourceType: 'asyncapi'));

    expect($errors->errors())->not->toBeEmpty()
        ->and($errors->errors()[0]->code)->toBe('schema.invalid');
});

it('accepts an async receive step with correlationId', function (): void {
    $errors = proseErrors(proseRaw('1.1.0', [[
        'stepId' => 's',
        'action' => 'receive',
        'channelPath' => 'createUser',
        'correlationId' => 'id123',
    ]], sourceType: 'asyncapi'));

    expect($errors->errors())->toBeEmpty();
});

it('rejects a workflow step that also declares an async action', function (): void {
    $errors = proseErrors(proseRaw('1.1.0', [[
        'stepId' => 's',
        'workflowId' => 'child',
        'action' => 'send',
    ]]));

    expect($errors->errors())->not->toBeEmpty()
        ->and($errors->errors()[0]->code)->toBe('schema.invalid');
});

it('rejects a workflow step that also declares a channelPath', function (): void {
    $errors = proseErrors(proseRaw('1.1.0', [[
        'stepId' => 's',
        'workflowId' => 'child',
        'channelPath' => 'orders',
    ]]));

    expect($errors->errors())->not->toBeEmpty()
        ->and($errors->errors()[0]->code)->toBe('schema.invalid');
});

it('applies the same step discrimination to 1.2 documents', function (): void {
    $accepted = proseErrors(proseRaw('1.2.0', [[
        'stepId' => 's',
        'operationId' => 'createUser',
        'action' => 'send',
    ]], sourceType: 'asyncapi'));

    $rejected = proseErrors(proseRaw('1.2.0', [[
        'stepId' => 's',
        'workflowId' => 'child',
        'action' => 'send',
    ]]));

    expect($accepted->errors())->toBeEmpty()
        ->and($rejected->errors())->not->toBeEmpty();
});

it('rejects flattened version and unknown fields on criterion objects across 1.0, 1.1, and 1.2', function (string $version): void {
    $flattened = proseErrors(proseRaw($version, [[
        'stepId' => 's',
        'operationId' => 'getPet',
        'successCriteria' => [[
            'context' => '$response.body',
            'condition' => '$.id',
            'type' => 'jsonpath',
            'version' => 'draft-goessner-dispatch-jsonpath-00',
        ]],
    ]]));

    $unknownCriterionKey = proseErrors(proseRaw($version, [[
        'stepId' => 's',
        'operationId' => 'getPet',
        'successCriteria' => [[
            'context' => '$response.body',
            'condition' => '$.id',
            'type' => 'jsonpath',
            'unknownKey' => true,
        ]],
    ]]));

    $unknownExprTypeKey = proseErrors(proseRaw($version, [[
        'stepId' => 's',
        'operationId' => 'getPet',
        'successCriteria' => [[
            'context' => '$response.body',
            'condition' => '$.id',
            'type' => [
                'type' => 'jsonpath',
                'version' => 'draft-goessner-dispatch-jsonpath-00',
                'extraKey' => 'nope',
            ],
        ]],
    ]]));

    $withExtensions = proseErrors(proseRaw($version, [[
        'stepId' => 's',
        'operationId' => 'getPet',
        'successCriteria' => [[
            'context' => '$response.body',
            'condition' => '$.id',
            'x-custom' => true,
            'type' => [
                'type' => 'jsonpath',
                'version' => 'draft-goessner-dispatch-jsonpath-00',
                'x-expr-ext' => 'ok',
            ],
        ]],
    ]]));

    expect($flattened->errors())->not->toBeEmpty()
        ->and($flattened->errors()[0]->code)->toBe('schema.invalid')
        ->and($unknownCriterionKey->errors())->not->toBeEmpty()
        ->and($unknownCriterionKey->errors()[0]->code)->toBe('schema.invalid')
        ->and($unknownExprTypeKey->errors())->not->toBeEmpty()
        ->and($unknownExprTypeKey->errors()[0]->code)->toBe('schema.invalid')
        ->and($withExtensions->errors())->toBeEmpty();
})->with(['1.0.1', '1.1.0', '1.2.0']);

it('requires context when criterion type is set across 1.0, 1.1, and 1.2', function (string $version): void {
    $stepSimple = proseErrors(proseRaw($version, [[
        'stepId' => 's',
        'operationId' => 'getPet',
        'successCriteria' => [[
            'condition' => '$statusCode == 200',
            'type' => 'simple',
        ]],
    ]]));

    $actionCriterion = proseErrors(proseRaw($version, [[
        'stepId' => 's',
        'operationId' => 'getPet',
        'onSuccess' => [[
            'name' => 'done',
            'type' => 'end',
            'criteria' => [[
                'condition' => '$.id',
                'type' => 'jsonpath',
            ]],
        ]],
    ]]));

    $componentCriterion = proseErrors(proseRaw($version, [[
        'stepId' => 's',
        'operationId' => 'getPet',
    ]], [
        'failureActions' => [
            'abort' => [
                'name' => 'abort',
                'type' => 'end',
                'criteria' => [[
                    'condition' => '$statusCode == 500',
                    'type' => 'simple',
                ]],
            ],
        ],
    ]));

    $omittedType = proseErrors(proseRaw($version, [[
        'stepId' => 's',
        'operationId' => 'getPet',
        'successCriteria' => [[
            'condition' => '$statusCode == 200',
        ]],
    ]]));

    $simpleWithContext = proseErrors(proseRaw($version, [[
        'stepId' => 's',
        'operationId' => 'getPet',
        'successCriteria' => [[
            'context' => '$statusCode',
            'condition' => '$statusCode == 200',
            'type' => 'simple',
        ]],
    ]]));

    expect($stepSimple->errors())->not->toBeEmpty()
        ->and($stepSimple->errors()[0]->code)->toBe('schema.invalid')
        ->and($actionCriterion->errors())->not->toBeEmpty()
        ->and($actionCriterion->errors()[0]->code)->toBe('schema.invalid')
        ->and($componentCriterion->errors())->not->toBeEmpty()
        ->and($componentCriterion->errors()[0]->code)->toBe('schema.invalid')
        ->and($omittedType->errors())->toBeEmpty()
        ->and($simpleWithContext->errors())->toBeEmpty();
})->with(['1.0.1', '1.1.0', '1.2.0']);

it('validates criterion expression type and version pairings on 1.0', function (string $exprType, string $exprVersion, bool $valid): void {
    $errors = proseErrors(proseRaw('1.0.1', [[
        'stepId' => 's',
        'operationId' => 'getPet',
        'successCriteria' => [[
            'context' => '$response.body',
            'condition' => '$.id',
            'type' => ['type' => $exprType, 'version' => $exprVersion],
        ]],
    ]]));

    if ($valid) {
        expect($errors->errors())->toBeEmpty();
    } else {
        expect($errors->errors())->not->toBeEmpty()
            ->and($errors->errors()[0]->code)->toBe('schema.invalid');
    }
})->with([
    '1.0 jsonpath goessner valid' => ['jsonpath', 'draft-goessner-dispatch-jsonpath-00', true],
    '1.0 xpath-10 valid' => ['xpath', 'xpath-10', true],
    '1.0 xpath-20 valid' => ['xpath', 'xpath-20', true],
    '1.0 xpath-30 valid' => ['xpath', 'xpath-30', true],
    '1.0 jsonpath rfc9535 invalid' => ['jsonpath', 'rfc9535', false],
    '1.0 jsonpath unknown version invalid' => ['jsonpath', 'not-a-version', false],
    '1.0 jsonpath xpath-10 mismatch invalid' => ['jsonpath', 'xpath-10', false],
    '1.0 xpath-31 invalid' => ['xpath', 'xpath-31', false],
    '1.0 xpath goessner mismatch invalid' => ['xpath', 'draft-goessner-dispatch-jsonpath-00', false],
    '1.0 jsonpointer invalid' => ['jsonpointer', 'rfc6901', false],
]);

it('validates criterion expression type and version pairings on 1.1 and 1.2', function (string $arazzo, string $exprType, string $exprVersion, bool $valid): void {
    $errors = proseErrors(proseRaw($arazzo, [[
        'stepId' => 's',
        'operationId' => 'getPet',
        'successCriteria' => [[
            'context' => '$response.body',
            'condition' => '$.id',
            'type' => ['type' => $exprType, 'version' => $exprVersion],
        ]],
    ]]));

    if ($valid) {
        expect($errors->errors())->toBeEmpty();
    } else {
        expect($errors->errors())->not->toBeEmpty()
            ->and($errors->errors()[0]->code)->toBe('schema.invalid');
    }
})->with([
    '1.1 jsonpath rfc9535 valid' => ['1.1.0', 'jsonpath', 'rfc9535', true],
    '1.1 jsonpath goessner valid' => ['1.1.0', 'jsonpath', 'draft-goessner-dispatch-jsonpath-00', true],
    '1.1 xpath-10 valid' => ['1.1.0', 'xpath', 'xpath-10', true],
    '1.1 xpath-20 valid' => ['1.1.0', 'xpath', 'xpath-20', true],
    '1.1 xpath-30 valid' => ['1.1.0', 'xpath', 'xpath-30', true],
    '1.1 xpath-31 valid' => ['1.1.0', 'xpath', 'xpath-31', true],
    '1.1 jsonpointer rfc6901 valid' => ['1.1.0', 'jsonpointer', 'rfc6901', true],
    '1.1 jsonpath xpath-10 mismatch invalid' => ['1.1.0', 'jsonpath', 'xpath-10', false],
    '1.1 jsonpath unknown invalid' => ['1.1.0', 'jsonpath', 'not-a-version', false],
    '1.1 xpath rfc9535 mismatch invalid' => ['1.1.0', 'xpath', 'rfc9535', false],
    '1.1 jsonpointer wrong version invalid' => ['1.1.0', 'jsonpointer', 'rfc9535', false],
    '1.2 jsonpath rfc9535 valid' => ['1.2.0', 'jsonpath', 'rfc9535', true],
    '1.2 jsonpointer rfc6901 valid' => ['1.2.0', 'jsonpointer', 'rfc6901', true],
    '1.2 jsonpath xpath-10 mismatch invalid' => ['1.2.0', 'jsonpath', 'xpath-10', false],
    '1.2 xpath unknown invalid' => ['1.2.0', 'xpath', 'xpath-99', false],
]);

it('reports 1.0 criterion type mismatch at the type property pointer via properties.type.oneOf', function (): void {
    $errors = proseErrors(proseRaw('1.0.1', [[
        'stepId' => 's',
        'operationId' => 'getPet',
        'successCriteria' => [[
            'context' => '$response.body',
            'condition' => '$.id',
            'type' => 'unknown-type',
        ]],
    ]]));

    $paths = array_map(static fn ($e): string => $e->path, $errors->errors());

    expect($errors->errors())->not->toBeEmpty()
        ->and($errors->errors()[0]->code)->toBe('schema.invalid')
        ->and($paths)->toContain('/workflows/0/steps/0/successCriteria/0/type');
});

it('rejects all four OAI #336 repro defects in conformance mode', function (): void {
    $errors = proseErrors(proseRaw('1.0.1', [[
        'stepId' => 's1',
        'operationId' => 'getPet',
        'successCriteria' => [
            [
                'context' => '$response.body',
                'condition' => '$.id',
                'type' => 'jsonpath',
                'version' => 'draft-goessner-dispatch-jsonpath-00',
            ],
            [
                'condition' => '$statusCode == 200',
                'type' => 'simple',
            ],
            [
                'context' => '$response.body',
                'condition' => '$.id',
                'type' => ['type' => 'jsonpath', 'version' => 'not-a-version'],
            ],
        ],
        'onSuccess' => [[
            'name' => 'done',
            'type' => 'end',
            'criteria' => [[
                'condition' => '$.id',
                'type' => 'jsonpath',
            ]],
        ]],
    ]]));

    $paths = array_map(static fn ($e): string => $e->path, $errors->errors());

    expect($paths)->toContain('/workflows/0/steps/0/successCriteria/0')
        ->and($paths)->toContain('/workflows/0/steps/0/successCriteria/1')
        ->and($paths)->toContain('/workflows/0/steps/0/successCriteria/2/type')
        ->and($paths)->toContain('/workflows/0/steps/0/onSuccess/0/criteria/0');
});
