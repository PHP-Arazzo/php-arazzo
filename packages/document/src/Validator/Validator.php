<?php

declare(strict_types=1);

namespace Alama\Arazzo\Document\Validator;

use Alama\Arazzo\Contracts\Data\KnownOperations;
use Alama\Arazzo\Contracts\Data\SourceResolutionCollection;
use Alama\Arazzo\Contracts\Spec\ArazzoDocument;
use Alama\Arazzo\Contracts\Validation\Error;
use Alama\Arazzo\Contracts\Validation\ErrorCollector;
use Alama\Arazzo\Contracts\Validation\Severity;
use Alama\Arazzo\Contracts\Validation\SymbolTable;
use Alama\Arazzo\Contracts\Validation\ValidationResult;

/**
 * @internal stays out of the advertised contract; not part of the public API surface
 */
final readonly class Validator
{
    /**
     * @param  KnownOperations|array<string,array<string,true>>|null  $resolvedOperations
     */
    public function __construct(
        private readonly RuleSet $rules,
        private readonly KnownOperations|array|null $resolvedOperations = null,
        private readonly InputsSchemaValidator $inputsValidator = new InputsSchemaValidator(),
    ) {}

    /**
     * @param  KnownOperations|array<string,array<string,true>>|null  $resolvedOperations
     */
    public function validate(
        ArazzoDocument $doc,
        KnownOperations|array|null $resolvedOperations = null,
        ?SourceResolutionCollection $sourceResolutions = null,
    ): ValidationResult {
        $raw = $resolvedOperations ?? $this->resolvedOperations;
        $ops = match (true) {
            $raw instanceof KnownOperations => $raw,
            is_array($raw) => new KnownOperations($raw),
            default => KnownOperations::none(),
        };

        $symbols = SymbolTable::build(
            $doc,
            $ops,
            $this->rules->policy->isConformance(),
            $sourceResolutions,
        );
        $collector = new ErrorCollector($this->rules->policy);

        foreach ($this->rules->activeRules() as $rule) {
            $rule->check($doc, $symbols, $collector);
        }

        return new ValidationResult($doc, $collector->errors(), $collector->warnings());
    }

    /**
     * Validates supplied runtime inputs against the workflow's declared
     * `inputs` JSON Schema (2020-12).
     *
     * @param  array<string, mixed>  $inputs
     */
    public function validateInputs(ArazzoDocument $document, string $workflowId, array $inputs): ValidationResult
    {
        $collector = new ErrorCollector();

        $workflow = $document->findWorkflow($workflowId);

        if ($workflow === null) {
            return new ValidationResult($document, [
                new Error('preflight.unknown_workflow', "Workflow '{$workflowId}' does not exist.", '/workflows/'.$workflowId),
            ], [], $inputs);
        }

        $schema = $workflow->inputs;

        if ($schema === null || $schema === []) {
            return new ValidationResult($document, [], [], $inputs);
        }

        $result = $this->inputsValidator->validate($inputs, $schema, $document->components->inputs);

        foreach ($result['violations'] as $violation) {
            $pointer = '/workflows/'.$workflowId.'/inputs'.$violation['pointer'];

            $collector->add(new Error(
                'preflight.inputs_schema',
                $violation['message'],
                $pointer,
                severity: Severity::Error,
            ));
        }

        return new ValidationResult($document, $collector->errors(), $collector->warnings(), $result['inputs']);
    }
}
