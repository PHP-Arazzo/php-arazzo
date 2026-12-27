<?php

declare(strict_types=1);

namespace Alama\Arazzo\Document\Validator\Schema;

/**
 * Repairs defects in the vendored official schemas where the specification
 * prose is the authority. Each repair cites the section that defines the
 * intended shape.
 *
 * @internal stays out of the advertised contract; not part of the public API surface
 */
final class DefectRepairs
{
    /**
     * @param  array<array-key, mixed>  $schema
     * @return array<array-key, mixed>
     */
    public static function apply(array $schema, string $minor, bool $conformance = false): array
    {
        $defs = $schema['$defs'] ?? null;
        if (!is_array($defs)) {
            return $schema;
        }

        $defs = self::criterionObject($defs, $minor);
        $defs = self::expressionTypeObject($defs, $minor);

        if ($minor !== '1.0') {
            $defs = self::stepObjectDiscrimination($defs);
            $defs = self::rejectSendWithCorrelationId($defs);
            $defs = self::payloadReplacementValue($defs);
        }

        if (!$conformance) {
            $defs = self::allowExtensions($defs);
        }

        $schema['$defs'] = $defs;

        return $schema;
    }

    /**
     * In permissive mode, allow php-arazzo beyond-spec extensions in the schema.
     * In strict conformance mode, this is skipped so the official schema rejects them.
     *
     * @param  array<array-key, mixed>  $defs
     * @return array<array-key, mixed>
     */
    private static function allowExtensions(array $defs): array
    {
        $defs = self::appendEnumValues($defs, 'parameter-object', 'in', [
            'body', 'x-body',
            'querystring', 'x-querystring',
            'metadata', 'x-metadata',
            'variable', 'x-variable',
        ]);

        $defs = self::appendEnumValues($defs, 'success-action-object', 'type', [
            'invoke', 'x-invoke',
        ]);

        return self::appendEnumValues($defs, 'failure-action-object', 'type', [
            'invoke', 'x-invoke',
        ]);
    }

    /**
     * @param  array<array-key, mixed>  $defs
     * @param  list<string>  $values
     * @return array<array-key, mixed>
     */
    private static function appendEnumValues(array $defs, string $defKey, string $propKey, array $values): array
    {
        $def = $defs[$defKey] ?? null;
        if (!is_array($def)) {
            return $defs;
        }

        $props = $def['properties'] ?? null;
        if (!is_array($props)) {
            return $defs;
        }

        $prop = $props[$propKey] ?? null;
        if (!is_array($prop)) {
            return $defs;
        }

        $enum = $prop['enum'] ?? null;
        if (!is_array($enum)) {
            return $defs;
        }

        /** @var list<string> $current */
        $current = array_values(array_filter($enum, 'is_string'));
        $prop['enum'] = array_values(array_unique([...$current, ...$values]));
        $props[$propKey] = $prop;
        $def['properties'] = $props;
        $defs[$defKey] = $def;

        return $defs;
    }

    /**
     * Repairs Criterion Object across Arazzo 1.0, 1.1, and 1.2 for draft-07
     * validation (`justinrainbow/json-schema`):
     * - Arazzo 1.0.1 §4.6.11.3 (OAI PR #338): move `type` from root `anyOf`
     *   to `properties.type.oneOf` so Criterion Expression Type Object validates
     *   against the `type` property rather than the criterion root.
     * - Translate draft 2020-12 `dependentRequired` (`type` -> `context`) to
     *   draft-07 `dependencies`.
     * - Enforce draft-07 `additionalProperties: false` alongside `^x-`
     *   `patternProperties` so flattened `version` (OAI #336) and unknown keys
     *   fail while `x-*` extensions remain valid.
     *
     * @param  array<array-key, mixed>  $defs
     * @return array<array-key, mixed>
     */
    private static function criterionObject(array $defs, string $minor): array
    {
        $criterion = $defs['criterion-object'] ?? null;
        if (!is_array($criterion)) {
            return $defs;
        }

        if ($minor === '1.0') {
            unset($criterion['anyOf']);
            $props = is_array($criterion['properties'] ?? null) ? $criterion['properties'] : [];
            $props['type'] = [
                'description' => 'The type of condition to be applied or a reference to a criterion expression type object',
                'oneOf' => [
                    [
                        'type' => 'string',
                        'enum' => ['simple', 'regex', 'jsonpath', 'xpath'],
                        'default' => 'simple',
                    ],
                    [
                        '$ref' => '#/$defs/criterion-expression-type-object',
                    ],
                ],
            ];
            $criterion['properties'] = $props;
        }

        $depReq = $criterion['dependentRequired'] ?? null;
        if (is_array($depReq)) {
            $criterion['dependencies'] = $depReq;
            unset($criterion['dependentRequired']);
        }

        $defs['criterion-object'] = self::closeWithExtensions($criterion);

        return $defs;
    }

    /**
     * Repairs Criterion Expression Type Object (1.0 §4.6.12) and Expression
     * Type Object (1.1/1.2) for draft-07 validation:
     * - Replace `justinrainbow`-ignored `allOf[].if/then` `type`/`version`
     *   checks with draft-07 `oneOf` branches per expression `type`.
     * - Enforce `additionalProperties: false` alongside `^x-` `patternProperties`
     *   so unknown keys are rejected while `x-*` extensions remain valid.
     *
     * @param  array<array-key, mixed>  $defs
     * @return array<array-key, mixed>
     */
    private static function expressionTypeObject(array $defs, string $minor): array
    {
        $isV10 = $minor === '1.0';
        $defKey = $isV10 ? 'criterion-expression-type-object' : 'expression-type-object';
        $def = $defs[$defKey] ?? null;
        if (!is_array($def)) {
            return $defs;
        }

        unset($def['allOf']);
        $def['oneOf'] = $isV10 ? [
            [
                'properties' => [
                    'type' => ['const' => 'jsonpath'],
                    'version' => ['const' => 'draft-goessner-dispatch-jsonpath-00'],
                ],
                'required' => ['type', 'version'],
            ],
            [
                'properties' => [
                    'type' => ['const' => 'xpath'],
                    'version' => ['enum' => ['xpath-10', 'xpath-20', 'xpath-30']],
                ],
                'required' => ['type', 'version'],
            ],
        ] : [
            [
                'properties' => [
                    'type' => ['const' => 'jsonpath'],
                    'version' => ['enum' => ['rfc9535', 'draft-goessner-dispatch-jsonpath-00']],
                ],
                'required' => ['type', 'version'],
            ],
            [
                'properties' => [
                    'type' => ['const' => 'xpath'],
                    'version' => ['enum' => ['xpath-10', 'xpath-20', 'xpath-30', 'xpath-31']],
                ],
                'required' => ['type', 'version'],
            ],
            [
                'properties' => [
                    'type' => ['const' => 'jsonpointer'],
                    'version' => ['const' => 'rfc6901'],
                ],
                'required' => ['type', 'version'],
            ],
        ];

        $defs[$defKey] = self::closeWithExtensions($def);

        return $defs;
    }

    /**
     * @param  array<array-key, mixed>  $def
     * @return array<array-key, mixed>
     */
    private static function closeWithExtensions(array $def): array
    {
        $patterns = is_array($def['patternProperties'] ?? null) ? $def['patternProperties'] : [];
        $patterns['^x-'] = true;
        $def['patternProperties'] = $patterns;
        $def['additionalProperties'] = false;

        return $def;
    }

    /**
     * Arazzo 1.1 §5.8.5 makes operationId/operationPath (OpenAPI), action plus
     * operationId/channelPath (AsyncAPI), workflowId (workflow), and
     * operationName (WSDL, 1.2) mutually exclusive step targets. The vendored
     * schema relies on `unevaluatedProperties: false`, which justinrainbow does
     * not enforce, so an async step also matches the OpenAPI/workflow branches
     * and fails `oneOf`. Spell the exclusivity out with explicit `not` guards.
     *
     * @param  array<array-key, mixed>  $defs
     * @return array<array-key, mixed>
     */
    private static function stepObjectDiscrimination(array $defs): array
    {
        $defs = self::forbidFields($defs, 'openapi-step-object', [
            'action', 'channelPath', 'correlationId', 'workflowId', 'operationName',
        ]);
        $defs = self::forbidFields($defs, 'asyncapi-step-object', [
            'operationPath', 'workflowId', 'operationName',
        ]);
        $defs = self::forbidFields($defs, 'workflow-step-object', [
            'operationId', 'operationPath', 'action', 'channelPath', 'correlationId', 'operationName',
        ]);
        $defs = self::forbidFields($defs, 'wsdl-step-object', [
            'operationId', 'operationPath', 'action', 'channelPath', 'correlationId', 'workflowId',
        ]);

        return $defs;
    }

    /**
     * Arazzo 1.1 §5.8.5 types AsyncAPI `correlationId` as "only specified for async
     * receive steps". The vendored schema spells this with an `if`/`then` that
     * justinrainbow does not enforce inside an `allOf`, so a `send` step carrying
     * a `correlationId` slips through. Spell the exclusivity out with an explicit
     * `not` guard: an async step must not combine `action: send` with `correlationId`.
     *
     * @param  array<array-key, mixed>  $defs
     * @return array<array-key, mixed>
     */
    private static function rejectSendWithCorrelationId(array $defs): array
    {
        $definition = $defs['asyncapi-step-object'] ?? null;
        if (!is_array($definition)) {
            return $defs;
        }

        $allOf = $definition['allOf'] ?? null;
        $definition['allOf'] = is_array($allOf) ? $allOf : [];
        $definition['allOf'][] = [
            'not' => [
                'allOf' => [
                    [
                        'properties' => [
                            'action' => ['const' => 'send'],
                        ],
                        'required' => ['action'],
                    ],
                    ['required' => ['correlationId']],
                ],
            ],
        ];
        $defs['asyncapi-step-object'] = $definition;

        return $defs;
    }

    /**
     * @param  array<array-key, mixed>  $defs
     * @param  list<string>  $fields
     * @return array<array-key, mixed>
     */
    private static function forbidFields(array $defs, string $name, array $fields): array
    {
        $definition = $defs[$name] ?? null;
        if (!is_array($definition)) {
            return $defs;
        }

        $allOf = $definition['allOf'] ?? null;
        $definition['allOf'] = is_array($allOf) ? $allOf : [];
        $definition['allOf'][] = [
            'not' => [
                'anyOf' => array_map(
                    static fn (string $field): array => ['required' => [$field]],
                    $fields,
                ),
            ],
        ];
        $defs[$name] = $definition;

        return $defs;
    }

    /**
     * Arazzo 1.1 §5.8.15.1 types Payload Replacement Object `value` as
     * "Any | {expression} | Selector Object"; the vendored schema only allows a
     * string or a Selector Object. A selector object is recognised by its three
     * required members, so everything else is accepted as a literal.
     *
     * @param  array<array-key, mixed>  $defs
     * @return array<array-key, mixed>
     */
    private static function payloadReplacementValue(array $defs): array
    {
        $replacement = $defs['payload-replacement-object'] ?? null;
        if (!is_array($replacement)) {
            return $defs;
        }

        $properties = $replacement['properties'] ?? null;
        if (!is_array($properties) || !isset($properties['value'])) {
            return $defs;
        }

        $properties['value'] = [
            'description' => 'The value to set at the location defined by the target. May be a literal, a runtime expression string, or a selector object.',
            'if' => [
                'type' => 'object',
                'required' => ['context', 'selector', 'type'],
            ],
            'then' => ['$ref' => '#/$defs/selector-object'],
        ];
        $replacement['properties'] = $properties;

        $defs['payload-replacement-object'] = $replacement;

        return $defs;
    }
}
