<?php

declare(strict_types=1);

namespace Alama\Arazzo\Document\Validator\Schema;

use Alama\Arazzo\Contracts\Support\Regex\RegexBudgetGuard;

/**
 * Normalizes decoded PHP arrays into JSON-Schema-ready values (`stdClass` for
 * objects, lists for arrays) using the prepared Arazzo schema to resolve PHP's
 * `[]` ambiguity between JSON `{}` and `[]`.
 *
 * @internal stays out of the advertised contract; not part of the public API surface
 */
final class SchemaDataNormalizer
{
    /**
     * @param  array<array-key, mixed>  $rootSchema
     */
    public function __construct(
        private readonly array $rootSchema,
        private readonly RegexBudgetGuard $regexGuard = new RegexBudgetGuard(),
    ) {}

    /**
     * @param  array<array-key, mixed>  $raw
     */
    public function normalize(array $raw): mixed
    {
        return $this->normalizeValue($raw, [$this->rootSchema]);
    }

    /**
     * @param  list<array<array-key, mixed>>  $schemas
     */
    private function normalizeValue(mixed $value, array $schemas): mixed
    {
        if (!is_array($value)) {
            return $value;
        }

        if ($value === []) {
            return $this->expectsObjectOnly($schemas) ? new \stdClass() : [];
        }

        if (array_is_list($value)) {
            return $this->normalizeList($value, $this->collectItems($schemas));
        }

        return $this->normalizeObject($value, $schemas);
    }

    /**
     * @param  list<mixed>  $items
     * @param  list<array<array-key, mixed>>  $itemSchemas
     * @return list<mixed>
     */
    private function normalizeList(array $items, array $itemSchemas): array
    {
        $result = [];
        foreach ($items as $item) {
            $result[] = $this->normalizeValue($item, $itemSchemas);
        }

        return $result;
    }

    /**
     * @param  array<array-key, mixed>  $map
     * @param  list<array<array-key, mixed>>  $schemas
     */
    private function normalizeObject(array $map, array $schemas): \stdClass
    {
        $object = new \stdClass();
        foreach ($map as $key => $value) {
            $name = (string) $key;
            $propSchemas = $this->collectProperty($schemas, $name);
            $object->{$name} = $this->normalizeValue($value, $propSchemas);
        }

        return $object;
    }

    /**
     * @param  list<array<array-key, mixed>>  $schemas
     */
    private function expectsObjectOnly(array $schemas): bool
    {
        $hasObject = false;
        foreach ($this->expand($schemas) as $node) {
            $type = $node['type'] ?? null;
            if (self::typeContains($type, 'array')) {
                return false;
            }
            if (self::typeContains($type, 'object')) {
                $hasObject = true;
            }
        }

        return $hasObject;
    }

    private static function typeContains(mixed $type, string $target): bool
    {
        if ($type === $target) {
            return true;
        }

        return is_array($type) && in_array($target, $type, true);
    }

    /**
     * @param  list<array<array-key, mixed>>  $schemas
     * @return list<array<array-key, mixed>>
     */
    private function collectItems(array $schemas): array
    {
        $found = [];
        foreach ($this->expand($schemas) as $node) {
            $items = $node['items'] ?? null;
            if (is_array($items)) {
                $found[] = $items;
            }
        }

        return $found;
    }

    /**
     * @param  list<array<array-key, mixed>>  $schemas
     * @return list<array<array-key, mixed>>
     */
    private function collectProperty(array $schemas, string $name): array
    {
        $found = [];
        foreach ($this->expand($schemas) as $node) {
            $props = $node['properties'] ?? null;
            if (is_array($props) && isset($props[$name]) && is_array($props[$name])) {
                $found[] = $props[$name];
            }

            $found = [...$found, ...$this->matchPatternProps($node, $name)];

            $additional = $node['additionalProperties'] ?? null;
            if (is_array($additional)) {
                $found[] = $additional;
            }
        }

        return $found;
    }

    /**
     * @param  array<array-key, mixed>  $node
     * @return list<array<array-key, mixed>>
     */
    private function matchPatternProps(array $node, string $name): array
    {
        $patterns = $node['patternProperties'] ?? null;
        if (!is_array($patterns)) {
            return [];
        }

        $matched = [];
        foreach ($patterns as $pattern => $subschema) {
            if (is_array($subschema) && $this->regexGuard->matchPattern((string) $pattern, $name) === 1) {
                $matched[] = $subschema;
            }
        }

        return $matched;
    }

    /**
     * @param  list<array<array-key, mixed>>  $schemas
     * @return list<array<array-key, mixed>>
     */
    private function expand(array $schemas): array
    {
        $queue = $schemas;
        $expanded = [];
        $seenRefs = [];

        while ($queue !== []) {
            $node = array_shift($queue);
            $expanded[] = $node;

            $ref = $node['$ref'] ?? null;
            if (is_string($ref) && !isset($seenRefs[$ref])) {
                $seenRefs[$ref] = true;
                $resolved = $this->resolveRef($ref);
                if ($resolved !== null) {
                    $queue[] = $resolved;
                }
            }

            foreach (self::extractBranches($node) as $branch) {
                $queue[] = $branch;
            }
        }

        return $expanded;
    }

    /**
     * @param  array<array-key, mixed>  $node
     * @return list<array<array-key, mixed>>
     */
    private static function extractBranches(array $node): array
    {
        $branches = [];
        foreach (['allOf', 'anyOf', 'oneOf'] as $keyword) {
            $list = $node[$keyword] ?? null;
            if (!is_array($list)) {
                continue;
            }
            foreach ($list as $branch) {
                if (is_array($branch)) {
                    $branches[] = $branch;
                }
            }
        }

        return $branches;
    }

    /**
     * @return array<array-key, mixed>|null
     */
    private function resolveRef(string $ref): ?array
    {
        if (!str_starts_with($ref, '#/')) {
            return null;
        }

        $cursor = $this->rootSchema;
        foreach (explode('/', substr($ref, 2)) as $segment) {
            $key = str_replace(['~1', '~0'], ['/', '~'], $segment);
            if (!array_key_exists($key, $cursor) || !is_array($cursor[$key])) {
                return null;
            }
            $cursor = $cursor[$key];
        }

        return $cursor;
    }
}
