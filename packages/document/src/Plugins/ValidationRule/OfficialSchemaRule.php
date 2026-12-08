<?php

declare(strict_types=1);

namespace Alama\Arazzo\Document\Plugins\ValidationRule;

use Alama\Arazzo\Contracts\Attributes\AsValidationRulePlugin;
use Alama\Arazzo\Contracts\Interfaces\ValidationRuleInterface;
use Alama\Arazzo\Contracts\Spec\ArazzoDocument;
use Alama\Arazzo\Contracts\Validation\ErrorCollector;
use Alama\Arazzo\Contracts\Validation\SymbolTable;
use Alama\Arazzo\Contracts\Validation\ValidationPhase;
use Alama\Arazzo\Document\Validator\Schema\PreparedSchema;
use JsonSchema\Constraints\Constraint;
use JsonSchema\Exception\ValidationException;
use JsonSchema\Validator as JsonSchemaValidator;

/**
 * Structural validation of the raw document against the official Arazzo
 * JSON Schemas (draft 2020-12), layered *before* the semantic rules.
 *
 * Known limitation: workflow `inputs` schemas $ref the full 2020-12
 * metaschema over the network; structural checks for those subtrees are
 * skipped offline (the semantic rules still cover their shape).
 *
 * @internal stays out of the advertised contract; not part of the public API surface
 */
#[AsValidationRulePlugin(ValidationPhase::Schema)]
final class OfficialSchemaRule implements ValidationRuleInterface
{
    public function __construct() {}

    public function check(ArazzoDocument $doc, SymbolTable $symbols, ErrorCollector $errors): void
    {
        $raw = $doc->rawRoot;
        if (!is_array($raw)) {
            return; // parser-built documents (tests) carry no raw payload
        }

        $prepared = PreparedSchema::load($doc->arazzo, $symbols->conformance);

        if ($prepared !== null) {
            $data = $prepared->normalizer->normalize($raw);
            if (!is_object($data) && !is_array($data)) {
                $errors->error('schema.invalid', 'Raw document is not a JSON object.', '/');

                return;
            }

            $validator = new JsonSchemaValidator();

            try {
                $validator->validate(
                    $data,
                    $prepared->schema,
                    Constraint::CHECK_MODE_APPLY_DEFAULTS | Constraint::CHECK_MODE_DISABLE_FORMAT,
                );
            } catch (ValidationException) {
                self::applyProseOverrides($raw, $doc->arazzo, $errors);

                return; // unsupported schema construct - defer to semantic rules
            }

            if (!$validator->isValid()) {
                self::reportErrors($validator, $errors);
            }
        }

        self::applyProseOverrides($raw, $doc->arazzo, $errors);
    }

    private static function reportErrors(JsonSchemaValidator $validator, ErrorCollector $errors): void
    {
        /** @var array{property: string, message: string, pointer: string} $error */
        foreach (array_slice($validator->getErrors(), 0, 25) as $error) {
            $pointer = $error['pointer'];
            $path = $pointer === '' ? '/' : '/'.ltrim($pointer, '/');
            $errors->error(
                'schema.invalid',
                sprintf('[%s] %s', $error['property'] !== '' ? $error['property'] : '(root)', $error['message']),
                $path,
            );
        }
    }

    /**
     * Applies spec prose where it is stricter than the official schema.
     *
     * - Arazzo 1.0.1 types a Reusable Object `value` as a string; the vendored
     *   1.0 schema also accepts booleans, numbers, arrays, objects, and null.
     *   The 1.1 typing is contested by the conformance suite and left unscored.
     *
     * Scoped strictly to Arazzo 1.0 Reusable Object slots (never walking
     * `requestBody.payload`, `replacements`, `inputs`, `outputs`, or `x-*`).
     *
     * @param  array<array-key, mixed>  $raw
     */
    private static function applyProseOverrides(array $raw, string $arazzo, ErrorCollector $errors): void
    {
        if (!str_starts_with($arazzo, '1.0')) {
            return;
        }

        $workflows = $raw['workflows'] ?? null;
        if (!is_array($workflows)) {
            return;
        }

        foreach ($workflows as $wi => $workflow) {
            if (!is_array($workflow)) {
                continue;
            }

            self::checkWorkflowReusables($workflow, "/workflows/{$wi}", $errors);
        }
    }

    /**
     * @param  array<array-key, mixed>  $workflow
     */
    private static function checkWorkflowReusables(array $workflow, string $basePath, ErrorCollector $errors): void
    {
        self::checkReusableList($workflow['parameters'] ?? null, "{$basePath}/parameters", $errors);
        self::checkActionList($workflow['successActions'] ?? null, "{$basePath}/successActions", $errors);
        self::checkActionList($workflow['failureActions'] ?? null, "{$basePath}/failureActions", $errors);

        $steps = $workflow['steps'] ?? null;
        if (!is_array($steps)) {
            return;
        }

        foreach ($steps as $si => $step) {
            if (!is_array($step)) {
                continue;
            }

            $stepPath = "{$basePath}/steps/{$si}";
            self::checkReusableList($step['parameters'] ?? null, "{$stepPath}/parameters", $errors);
            self::checkActionList($step['onSuccess'] ?? null, "{$stepPath}/onSuccess", $errors);
            self::checkActionList($step['onFailure'] ?? null, "{$stepPath}/onFailure", $errors);
        }
    }

    private static function checkActionList(mixed $list, string $path, ErrorCollector $errors): void
    {
        if (!is_array($list)) {
            return;
        }

        foreach ($list as $i => $item) {
            if (!is_array($item)) {
                continue;
            }

            $itemPath = "{$path}/{$i}";
            self::checkReusableStringValue($item, $itemPath, $errors);
            self::checkReusableList($item['parameters'] ?? null, "{$itemPath}/parameters", $errors);
        }
    }

    private static function checkReusableList(mixed $list, string $path, ErrorCollector $errors): void
    {
        if (!is_array($list)) {
            return;
        }

        foreach ($list as $i => $item) {
            if (!is_array($item)) {
                continue;
            }

            self::checkReusableStringValue($item, "{$path}/{$i}", $errors);
        }
    }

    /**
     * @param  array<array-key, mixed>  $node
     */
    private static function checkReusableStringValue(array $node, string $path, ErrorCollector $errors): void
    {
        if (!array_key_exists('reference', $node) || !array_key_exists('value', $node)) {
            return;
        }

        if (is_string($node['value'])) {
            return;
        }

        $errors->error(
            'schema.invalid',
            'Reusable Object value MUST be a string (Arazzo 1.0.1 Reusable Object).',
            $path.'/value',
        );
    }

    public function code(): string
    {
        return 'schema.invalid';
    }
}
