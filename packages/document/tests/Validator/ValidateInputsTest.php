<?php

declare(strict_types=1);

namespace Alama\Arazzo\Tests\Validator;

use Alama\Arazzo\Document\Document;
use Alama\Arazzo\Document\Parser\Loader;
use Alama\Arazzo\Document\Parser\Parser;
use Alama\Arazzo\Document\Validator\DenyingUriRetriever;
use Alama\Arazzo\Document\Validator\ExternalSchemaRefException;
use Alama\Arazzo\Document\Validator\InputsSchemaValidator;
use Alama\Arazzo\Document\Validator\RuleSet;
use Alama\Arazzo\Document\Validator\Validator;
use JsonSchema\SchemaStorage;

it('validates inputs against workflow declared schema', function (): void {
    $validator = new Validator(RuleSet::default());

    $yaml = <<<'YAML'
arazzo: '1.0.0'
info:
  title: Test
  version: '1.0'
workflows:
  - workflowId: wf-1
    inputs:
      type: object
      required:
        - userId
      properties:
        userId:
          type: integer
    steps: []
YAML;

    $doc = (new Parser())->parse((Loader::new())->loadFromYaml($yaml));

    // Valid inputs
    $validResult = $validator->validateInputs($doc, 'wf-1', ['userId' => 42]);
    expect($validResult->isValid())->toBeTrue()
        ->and($validResult->errors)->toBeEmpty();

    // Invalid inputs
    $invalidResult = $validator->validateInputs($doc, 'wf-1', ['userId' => 'not-an-int']);
    expect($invalidResult->isValid())->toBeFalse()
        ->and($invalidResult->errors)->toHaveCount(1)
        ->and($invalidResult->errors[0]->code)->toBe('preflight.inputs_schema')
        ->and($invalidResult->errors[0]->path)->toBe('/workflows/wf-1/inputs/userId');

    // Unknown workflow
    $unknownResult = $validator->validateInputs($doc, 'unknown-wf', []);
    expect($unknownResult->isValid())->toBeFalse()
        ->and($unknownResult->errors[0]->code)->toBe('preflight.unknown_workflow');
});

it('blocks external ref URIs in workflow inputs without local file reads or SSRF', function (string $refUri, ?string $forbiddenLeak): void {
    $yaml = <<<YAML
arazzo: '1.0.0'
info:
  title: External Ref Test
  version: '1.0'
sourceDescriptions:
  - name: api
    url: 'https://example.com/openapi.yaml'
workflows:
  - workflowId: wf1
    inputs:
      \$ref: '{$refUri}'
    steps: []
YAML;

    $document = Document::make()->loadFromYaml($yaml);
    $result = Document::make()->validateInputs($document, 'wf1', []);

    expect($result->isValid())->toBeFalse()
        ->and($result->errors)->toHaveCount(1)
        ->and($result->errors[0]->code)->toBe('preflight.inputs_schema')
        ->and($result->errors[0]->path)->toBe('/workflows/wf1/inputs');

    if ($forbiddenLeak !== null) {
        expect($result->errors[0]->message)->not->toContain($forbiddenLeak);
    }
})->with(function (): array {
    $composerPath = realpath(__DIR__.'/../../../../composer.json');
    $normalized = str_replace('\\', '/', (string) $composerPath);
    $fileUri = str_starts_with($normalized, '/') ? 'file://'.$normalized : 'file:///'.$normalized;

    return [
        'file URI pointing to local composer.json' => [$fileUri, 'project'],
        'http SSRF URI' => ['http://127.0.0.1:1/secret-schema.json', null],
        'https SSRF URI' => ['https://example.invalid/secret-schema.json', null],
        'phar stream wrapper URI' => ['phar:///tmp/nonexistent-498.phar/schema.json', null],
    ];
});

it('blocks external ref URIs nested inside workflow input properties', function (): void {
    $composerPath = realpath(__DIR__.'/../../../../composer.json');
    $normalized = str_replace('\\', '/', (string) $composerPath);
    $fileUri = str_starts_with($normalized, '/') ? 'file://'.$normalized : 'file:///'.$normalized;

    $yaml = <<<YAML
arazzo: '1.0.0'
info:
  title: Nested External Ref Test
  version: '1.0'
workflows:
  - workflowId: wf1
    inputs:
      type: object
      properties:
        secret:
          \$ref: '{$fileUri}'
    steps: []
YAML;

    $document = Document::make()->loadFromYaml($yaml);
    $result = Document::make()->validateInputs($document, 'wf1', ['secret' => 'probe']);

    expect($result->isValid())->toBeFalse()
        ->and($result->errors)->toHaveCount(1)
        ->and($result->errors[0]->code)->toBe('preflight.inputs_schema')
        ->and($result->errors[0]->message)->not->toContain('project');
});

it('resolves component input schema refs cleanly without throwing', function (): void {
    $yaml = <<<'YAML'
arazzo: '1.0.0'
info:
  title: Component Inputs Test
  version: '1.0'
components:
  inputs:
    MyIn:
      type: object
      required:
        - id
      properties:
        id:
          type: integer
        role:
          type: string
          default: member
    UserProfile:
      type: object
      required:
        - age
      properties:
        age:
          type: integer
workflows:
  - workflowId: wf1
    inputs:
      $ref: '#/components/inputs/MyIn'
    steps: []
  - workflowId: wfNested
    inputs:
      type: object
      required:
        - user
      properties:
        user:
          $ref: '#/components/inputs/UserProfile'
    steps: []
  - workflowId: wfDefs
    inputs:
      type: object
      $defs:
        PositiveCount:
          type: integer
          minimum: 1
      required:
        - count
      properties:
        count:
          $ref: '#/$defs/PositiveCount'
    steps: []
  - workflowId: wfMissingRef
    inputs:
      $ref: '#/components/inputs/DoesNotExist'
    steps: []
YAML;

    $doc = Document::make()->loadFromYaml($yaml);

    // Direct #/components/inputs/MyIn valid input with default application
    $valid = Document::make()->validateInputs($doc, 'wf1', ['id' => 1]);
    expect($valid->isValid())->toBeTrue()
        ->and($valid->errors)->toBeEmpty()
        ->and($valid->inputs)->toBe(['id' => 1, 'role' => 'member']);

    // Direct #/components/inputs/MyIn invalid input
    $invalid = Document::make()->validateInputs($doc, 'wf1', ['id' => 'not-an-int']);
    expect($invalid->isValid())->toBeFalse()
        ->and($invalid->errors)->toHaveCount(1)
        ->and($invalid->errors[0]->code)->toBe('preflight.inputs_schema')
        ->and($invalid->errors[0]->path)->toBe('/workflows/wf1/inputs/id');

    // Nested component ref inside properties
    $nestedValid = Document::make()->validateInputs($doc, 'wfNested', ['user' => ['age' => 30]]);
    expect($nestedValid->isValid())->toBeTrue();

    $nestedInvalid = Document::make()->validateInputs($doc, 'wfNested', ['user' => ['age' => 'thirty']]);
    expect($nestedInvalid->isValid())->toBeFalse()
        ->and($nestedInvalid->errors)->toHaveCount(1)
        ->and($nestedInvalid->errors[0]->path)->toBe('/workflows/wfNested/inputs/user/age');

    // Internal $defs ref resolved from wired SchemaStorage
    $defsValid = Document::make()->validateInputs($doc, 'wfDefs', ['count' => 3]);
    expect($defsValid->isValid())->toBeTrue();

    $defsInvalid = Document::make()->validateInputs($doc, 'wfDefs', ['count' => 0]);
    expect($defsInvalid->isValid())->toBeFalse()
        ->and($defsInvalid->errors[0]->path)->toBe('/workflows/wfDefs/inputs/count');

    // Unresolvable local ref produces validation error instead of uncaught vendor exception
    $missingRef = Document::make()->validateInputs($doc, 'wfMissingRef', ['id' => 1]);
    expect($missingRef->isValid())->toBeFalse()
        ->and($missingRef->errors)->toHaveCount(1)
        ->and($missingRef->errors[0]->code)->toBe('preflight.inputs_schema')
        ->and($missingRef->errors[0]->path)->toBe('/workflows/wfMissingRef/inputs');
});

it('formats nested input violation pointers using RFC 6901 slash separators', function (): void {
    $yaml = <<<'YAML'
arazzo: '1.0.0'
info:
  title: Pointer Formatting Test
  version: '1.0'
workflows:
  - workflowId: wf1
    inputs:
      type: object
      additionalProperties: false
      required:
        - user
      properties:
        user:
          type: object
          required:
            - age
          properties:
            age:
              type: integer
            tags:
              type: array
              items:
                type: string
    steps: []
YAML;

    $doc = Document::make()->loadFromYaml($yaml);

    // Nested object property violation: /workflows/wf1/inputs/user/age
    $nestedAge = Document::make()->validateInputs($doc, 'wf1', ['user' => ['age' => 'twenty']]);
    expect($nestedAge->isValid())->toBeFalse()
        ->and($nestedAge->errors)->toHaveCount(1)
        ->and($nestedAge->errors[0]->code)->toBe('preflight.inputs_schema')
        ->and($nestedAge->errors[0]->path)->toBe('/workflows/wf1/inputs/user/age');

    // Nested array item violation: /workflows/wf1/inputs/user/tags/0
    $nestedArray = Document::make()->validateInputs($doc, 'wf1', ['user' => ['age' => 20, 'tags' => [99]]]);
    expect($nestedArray->isValid())->toBeFalse()
        ->and($nestedArray->errors)->toHaveCount(1)
        ->and($nestedArray->errors[0]->path)->toBe('/workflows/wf1/inputs/user/tags/0');

    // Root-level violation: /workflows/wf1/inputs
    $rootViolation = Document::make()->validateInputs($doc, 'wf1', ['user' => ['age' => 20], 'extra' => true]);
    expect($rootViolation->isValid())->toBeFalse()
        ->and($rootViolation->errors)->toHaveCount(1)
        ->and($rootViolation->errors[0]->path)->toBe('/workflows/wf1/inputs');
});

it('wires DenyingUriRetriever into both SchemaStorage and Factory for zero-IO validation', function (): void {
    $retriever = new DenyingUriRetriever();

    expect(fn () => $retriever->retrieve('file:///etc/passwd'))
        ->toThrow(ExternalSchemaRefException::class, 'file:///etc/passwd');

    expect(fn () => $retriever->retrieve('', 'https://example.invalid/base.json'))
        ->toThrow(ExternalSchemaRefException::class, 'https://example.invalid/base.json');

    $inputsValidator = new InputsSchemaValidator($retriever);
    $factory = $inputsValidator->createFactory(new \stdClass());
    $storage = $factory->getSchemaStorage();

    expect($factory->getUriRetriever())->toBe($retriever)
        ->and($storage)->toBeInstanceOf(SchemaStorage::class)
        ->and($storage->getUriRetriever())->toBe($retriever);
});
