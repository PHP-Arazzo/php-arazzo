<?php

declare(strict_types=1);

namespace Alama\Arazzo\Tests\Validation\Rules;

use Alama\Arazzo\Contracts\Spec\ArazzoDocument;
use Alama\Arazzo\Contracts\Spec\Components;
use Alama\Arazzo\Contracts\Spec\Info;
use Alama\Arazzo\Contracts\Validation\ErrorCollector;
use Alama\Arazzo\Contracts\Validation\SymbolTable;
use Alama\Arazzo\Document\Document;
use Alama\Arazzo\Document\Plugins\ValidationRule\OfficialSchemaRule;

/**
 * @param  array<string, mixed>  $raw
 */
function officialSchemaDoc(array $raw, string $version = '1.0.1'): ArazzoDocument
{
    return new ArazzoDocument(
        arazzo: $version,
        info: new Info('Test', null, null, '1.0.0'),
        sourceDescriptions: [],
        workflows: [],
        components: new Components([], [], [], []),
        specificationExtensions: [],
        rawRoot: $raw,
    );
}

it('accepts empty yaml objects and emits valid json pointers', function (): void {
    $yaml = <<<'YAML'
arazzo: 1.0.1
info:
  title: Empty Objects
  version: 1.0.0
sourceDescriptions:
  - name: api
    url: https://api.example.com/openapi.yaml
    type: openapi
workflows:
  - workflowId: main
    inputs: {}
    steps:
      - stepId: s1
        operationId: getItem
        outputs: {}
    outputs: {}
components: {}
YAML;

    $document = Document::make();
    $parsed = $document->loadFromYaml($yaml);
    $result = $document->validate($parsed);

    expect($result->errors)->toBeEmpty()
        ->and($result->isValid())->toBeTrue();

    // Nested empty objects in JSON (components.* maps and requestBody: {})
    $json = json_encode([
        'arazzo' => '1.1.0',
        'info' => ['title' => 'Empty JSON Objects', 'version' => '1.0.0'],
        'sourceDescriptions' => [[
            'name' => 'api',
            'url' => 'https://api.example.com/openapi.json',
            'type' => 'openapi',
        ]],
        'workflows' => [[
            'workflowId' => 'main',
            'inputs' => new \stdClass(),
            'steps' => [[
                'stepId' => 's1',
                'operationId' => 'createItem',
                'requestBody' => new \stdClass(),
                'outputs' => new \stdClass(),
            ]],
            'outputs' => new \stdClass(),
        ]],
        'components' => [
            'inputs' => new \stdClass(),
            'parameters' => new \stdClass(),
            'successActions' => new \stdClass(),
            'failureActions' => new \stdClass(),
        ],
    ], JSON_THROW_ON_ERROR);

    $jsonResult = $document->validate($document->loadFromJson($json));
    expect($jsonResult->errors)->toBeEmpty();

    // Invalid nested field produces single-slash pointer (never '//')
    $invalidYaml = <<<'YAML'
arazzo: 1.0.1
info:
  title: Invalid Field
  version: 1.0.0
sourceDescriptions:
  - name: api
    url: https://api.example.com/openapi.yaml
    type: openapi
workflows:
  - workflowId: main
    steps:
      - stepId: s1
        operationId: getItem
        x-valid: true
        unknownField: nope
components: {}
YAML;

    $invalidResult = $document->validate($document->loadFromYaml($invalidYaml));
    $schemaErrors = array_values(array_filter(
        $invalidResult->errors,
        static fn ($e): bool => $e->code === 'schema.invalid',
    ));

    // Also test a nested type error via OfficialSchemaRule directly
    $nestedInvalidDoc = officialSchemaDoc([
        'arazzo' => '1.0.1',
        'info' => ['title' => 123, 'version' => '1.0.0'],
        'sourceDescriptions' => [[
            'name' => 'api',
            'url' => 'https://api.example.com/openapi.yaml',
            'type' => 'openapi',
        ]],
        'workflows' => [[
            'workflowId' => 'main',
            'steps' => [[
                'stepId' => 's1',
                'operationId' => 'getItem',
            ]],
        ]],
        'components' => [],
    ]);
    $nestedCollector = new ErrorCollector();
    (new OfficialSchemaRule())->check($nestedInvalidDoc, SymbolTable::build($nestedInvalidDoc), $nestedCollector);

    expect($nestedCollector->errors())->not->toBeEmpty();
    foreach ([...$schemaErrors, ...$nestedCollector->errors()] as $error) {
        expect($error->path)->toStartWith('/')
            ->and($error->path)->not->toStartWith('//');
    }
    expect($nestedCollector->errors()[0]->path)->toBe('/info/title');

    // Root-level schema error emits single '/' (never '//')
    $rootInvalidDoc = officialSchemaDoc([
        'arazzo' => '1.0.1',
        'workflows' => [[
            'workflowId' => 'main',
            'steps' => [['stepId' => 's1', 'operationId' => 'getItem']],
        ]],
    ]);
    $rootCollector = new ErrorCollector();
    (new OfficialSchemaRule())->check($rootInvalidDoc, SymbolTable::build($rootInvalidDoc), $rootCollector);

    expect($rootCollector->errors())->not->toBeEmpty();
    foreach ($rootCollector->errors() as $error) {
        expect($error->path)->toStartWith('/')
            ->and($error->path)->not->toStartWith('//');
    }
});

it('keeps empty array-typed fields as arrays so minItems violations still fail', function (): void {
    $doc = officialSchemaDoc([
        'arazzo' => '1.0.1',
        'info' => ['title' => 'Empty Arrays', 'version' => '1.0.0'],
        'sourceDescriptions' => [],
        'workflows' => [],
    ]);
    $errors = new ErrorCollector();
    (new OfficialSchemaRule())->check($doc, SymbolTable::build($doc), $errors);

    $paths = array_map(static fn ($e): string => $e->path, $errors->errors());
    expect($paths)->toContain('/sourceDescriptions')
        ->and($paths)->toContain('/workflows');
});

it('does not misclassify request body payload as reusable object', function (): void {
    $yaml = <<<'YAML'
arazzo: 1.0.1
info:
  title: Invoice Payload
  version: 1.0.0
x-doc-meta:
  reference: DOC-001
  value: 10
sourceDescriptions:
  - name: api
    url: https://api.example.com/openapi.yaml
    type: openapi
workflows:
  - workflowId: createInvoice
    x-workflow-meta:
      reference: WF-001
      value: 20
    steps:
      - stepId: submit
        operationId: postInvoice
        x-step-meta:
          reference: STEP-001
          value: 30
        requestBody:
          contentType: application/json
          payload:
            reference: INV-123
            value: 42
            lines:
              - reference: LINE-1
                value: 100
YAML;

    $document = Document::make();
    $parsed = $document->loadFromYaml($yaml);
    $result = $document->validate($parsed);

    expect($result->errors)->toBeEmpty()
        ->and($result->isValid())->toBeTrue();
});

it('still flags non-string reusable object values in real arazzo 1.0 reusable slots', function (array $workflow, string $expectedPath): void {
    $doc = officialSchemaDoc([
        'arazzo' => '1.0.1',
        'info' => ['title' => 'Reusable Check', 'version' => '1.0.0'],
        'sourceDescriptions' => [[
            'name' => 'api',
            'url' => 'https://api.example.com/openapi.yaml',
            'type' => 'openapi',
        ]],
        'workflows' => [$workflow],
        'components' => [
            'parameters' => [
                'page' => ['name' => 'page', 'in' => 'query', 'value' => '1'],
            ],
            'successActions' => [
                'done' => ['name' => 'done', 'type' => 'end'],
            ],
            'failureActions' => [
                'abort' => ['name' => 'abort', 'type' => 'end'],
            ],
        ],
    ]);

    $errors = new ErrorCollector();
    (new OfficialSchemaRule())->check($doc, SymbolTable::build($doc), $errors);

    $reusableErrors = array_values(array_filter(
        $errors->errors(),
        static fn ($e): bool => str_contains($e->message, 'Reusable Object value MUST be a string'),
    ));

    expect($reusableErrors)->toHaveCount(1)
        ->and($reusableErrors[0]->code)->toBe('schema.invalid')
        ->and($reusableErrors[0]->path)->toBe($expectedPath);
})->with([
    'workflow.parameters' => [
        [
            'workflowId' => 'w',
            'parameters' => [['reference' => '$components.parameters.page', 'value' => 42]],
            'steps' => [['stepId' => 's', 'operationId' => 'op']],
        ],
        '/workflows/0/parameters/0/value',
    ],
    'workflow.successActions' => [
        [
            'workflowId' => 'w',
            'successActions' => [['reference' => '$components.successActions.done', 'value' => true]],
            'steps' => [['stepId' => 's', 'operationId' => 'op']],
        ],
        '/workflows/0/successActions/0/value',
    ],
    'workflow.failureActions' => [
        [
            'workflowId' => 'w',
            'failureActions' => [['reference' => '$components.failureActions.abort', 'value' => 0]],
            'steps' => [['stepId' => 's', 'operationId' => 'op']],
        ],
        '/workflows/0/failureActions/0/value',
    ],
    'step.parameters' => [
        [
            'workflowId' => 'w',
            'steps' => [[
                'stepId' => 's',
                'operationId' => 'op',
                'parameters' => [['reference' => '$components.parameters.page', 'value' => 42]],
            ]],
        ],
        '/workflows/0/steps/0/parameters/0/value',
    ],
    'step.onSuccess' => [
        [
            'workflowId' => 'w',
            'steps' => [[
                'stepId' => 's',
                'operationId' => 'op',
                'onSuccess' => [['reference' => '$components.successActions.done', 'value' => 123]],
            ]],
        ],
        '/workflows/0/steps/0/onSuccess/0/value',
    ],
    'step.onFailure' => [
        [
            'workflowId' => 'w',
            'steps' => [[
                'stepId' => 's',
                'operationId' => 'op',
                'onFailure' => [['reference' => '$components.failureActions.abort', 'value' => ['a' => 1]]],
            ]],
        ],
        '/workflows/0/steps/0/onFailure/0/value',
    ],
    'action.parameters' => [
        [
            'workflowId' => 'w',
            'steps' => [[
                'stepId' => 's',
                'operationId' => 'op',
                'onSuccess' => [[
                    'name' => 'go',
                    'type' => 'goto',
                    'stepId' => 's',
                    'parameters' => [['reference' => '$components.parameters.page', 'value' => 99]],
                ]],
            ]],
        ],
        '/workflows/0/steps/0/onSuccess/0/parameters/0/value',
    ],
]);
