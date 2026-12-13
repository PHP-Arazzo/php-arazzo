<?php

declare(strict_types=1);

namespace Alama\Arazzo\Document\Validator;

use Alama\Arazzo\Contracts\Support\InputSchemaResolver;
use JsonSchema\Constraints\Constraint;
use JsonSchema\Constraints\Factory;
use JsonSchema\Exception\ExceptionInterface as JsonSchemaException;
use JsonSchema\SchemaStorage;
use JsonSchema\UriRetrieverInterface;
use JsonSchema\Validator as JsonSchemaValidator;

/**
 * Zero-I/O JSON Schema validator for Arazzo workflow `inputs`.
 *
 * Resolves local `#/components/inputs/*` pointers against the document's
 * component schemas and wires a denying {@see UriRetrieverInterface} into
 * both {@see SchemaStorage} and {@see Factory} so external `$ref` URIs
 * cannot perform local file reads or SSRF.
 *
 * @internal stays out of the advertised contract; not part of the public API surface
 */
final readonly class InputsSchemaValidator
{
    private const SCHEMA_ID = 'memory://inputs-schema';

    public function __construct(
        private UriRetrieverInterface $uriRetriever = new DenyingUriRetriever(),
    ) {}

    /**
     * @param  array<string, mixed>  $inputs
     * @param  array<array-key, mixed>  $schema
     * @param  array<array-key, mixed>  $componentInputs
     * @return array{violations: list<array{message: string, pointer: string}>, inputs: array<string, mixed>}
     */
    public function validate(array $inputs, array $schema, array $componentInputs): array
    {
        $resolved = InputSchemaResolver::resolve($schema, $componentInputs) ?? [];
        $schemaObject = json_decode((string) json_encode($resolved), false);

        if (!$schemaObject instanceof \stdClass) {
            return ['violations' => [], 'inputs' => $inputs];
        }

        $dataObject = json_decode((string) json_encode($inputs ?: new \stdClass()), false);

        try {
            $validator = new JsonSchemaValidator($this->createFactory($schemaObject));
            $validator->validate(
                $dataObject,
                $schemaObject,
                Constraint::CHECK_MODE_APPLY_DEFAULTS,
            );
        } catch (JsonSchemaException $exception) {
            return [
                'violations' => [[
                    'message' => $exception->getMessage(),
                    'pointer' => '',
                ]],
                'inputs' => $inputs,
            ];
        }

        if ($validator->isValid()) {
            $populated = json_decode((string) json_encode($dataObject), true);
            /** @var array<string, mixed> $populated */
            $populated = is_array($populated) ? $populated : [];

            return ['violations' => [], 'inputs' => $populated];
        }

        return [
            'violations' => $this->collectViolations($validator),
            'inputs' => $inputs,
        ];
    }

    public function createFactory(\stdClass $schemaObject): Factory
    {
        $storage = new SchemaStorage($this->uriRetriever);
        $storage->addSchema(self::SCHEMA_ID, $schemaObject);

        return new Factory($storage, $this->uriRetriever);
    }

    /**
     * @return list<array{message: string, pointer: string}>
     */
    private function collectViolations(JsonSchemaValidator $validator): array
    {
        $out = [];
        /** @var array{message: string, pointer?: string} $error */
        foreach ($validator->getErrors() as $error) {
            $pointer = is_string($error['pointer'] ?? null) ? $error['pointer'] : '';
            $out[] = [
                'message' => (string) $error['message'],
                'pointer' => $pointer !== '' ? '/'.ltrim($pointer, '/') : '',
            ];
        }

        return $out;
    }
}
