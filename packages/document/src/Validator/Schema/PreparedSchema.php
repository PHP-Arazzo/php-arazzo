<?php

declare(strict_types=1);

namespace Alama\Arazzo\Document\Validator\Schema;

use JsonSchema\SchemaStorage;

/**
 * Loads and prepares an official Arazzo JSON Schema (draft 2020-12) for
 * offline validation together with its schema-guided {@see SchemaDataNormalizer}.
 *
 * @internal stays out of the advertised contract; not part of the public API surface
 */
final readonly class PreparedSchema
{
    private const SCHEMA_FILES = [
        '1.0' => __DIR__.'/../../../resources/schemas/arazzo-1.0.schema.json',
        '1.1' => __DIR__.'/../../../resources/schemas/arazzo-1.1.schema.json',
        '1.2' => __DIR__.'/../../../resources/schemas/arazzo-1.2.schema.json',
    ];

    public function __construct(
        public object $schema,
        public SchemaDataNormalizer $normalizer,
    ) {}

    public static function load(string $arazzo, bool $conformance = false): ?self
    {
        $minor = self::resolveMinor($arazzo);
        $decoded = self::readSchemaFile(self::SCHEMA_FILES[$minor]);
        if ($decoded === null) {
            return null;
        }

        $schemaId = $decoded['$id'];
        $prepared = self::prepareSchema($decoded, $minor, $conformance);
        $resolved = self::buildResolvedSchema($schemaId, $prepared);
        if ($resolved === null) {
            return null;
        }

        return new self($resolved, new SchemaDataNormalizer($prepared));
    }

    private static function resolveMinor(string $arazzo): string
    {
        return match (true) {
            str_starts_with($arazzo, '1.0') => '1.0',
            str_starts_with($arazzo, '1.2') => '1.2',
            default => '1.1',
        };
    }

    /**
     * @return (array<array-key, mixed>&array{'$id': string, '$defs': array<array-key, mixed>})|null
     */
    private static function readSchemaFile(string $schemaFile): ?array
    {
        if (!is_file($schemaFile)) {
            return null;
        }

        $decoded = json_decode((string) file_get_contents($schemaFile), true);
        if (!is_array($decoded) || !is_string($decoded['$id'] ?? null)) {
            return null;
        }

        $defs = $decoded['$defs'] ?? null;
        if (!is_array($defs) || !is_array($defs['schema'] ?? null)) {
            return null;
        }

        /** @var array<array-key, mixed>&array{'$id': string, '$defs': array<array-key, mixed>} $decoded */
        return $decoded;
    }

    /**
     * @param  array<array-key, mixed>&array{'$id': string, '$defs': array<array-key, mixed>}  $decoded
     * @return array<array-key, mixed>
     */
    private static function prepareSchema(array $decoded, string $minor, bool $conformance): array
    {
        // Neutralize remote refs into the 2020-12 metaschema (workflow inputs)
        // so validation works fully offline.
        $decoded['$defs']['schema'] = ['type' => 'object'];

        // Repair defects in the vendored schema where it disagrees with the
        // spec prose. Each repair names the section it enforces.
        $repaired = DefectRepairs::apply($decoded, $minor, $conformance);

        // The official schemas are written for draft 2020-12, where $ref may
        // appear alongside sibling keywords. Justinrainbow treats a $ref as
        // exclusive (draft-7 style), which silently skips "required" checks.
        // Hoist every sibling $ref into allOf to restore correct semantics.
        return RefHoister::hoist($repaired);
    }

    /**
     * @param  array<array-key, mixed>  $prepared
     */
    private static function buildResolvedSchema(string $schemaId, array $prepared): ?object
    {
        $schemaData = json_decode((string) json_encode($prepared));
        if (!$schemaData instanceof \stdClass) {
            return null;
        }

        $storage = new SchemaStorage();
        $storage->addSchema($schemaId, $schemaData);

        $resolved = $storage->getSchema($schemaId);

        return is_object($resolved) ? $resolved : null;
    }
}
