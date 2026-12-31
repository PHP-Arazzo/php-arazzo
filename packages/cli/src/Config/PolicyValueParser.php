<?php

declare(strict_types=1);

namespace Alama\Arazzo\Cli\Config;

use Alama\Arazzo\Cli\Exceptions\CliConfigException;

/**
 * Strict scalar and list parser for declarative config and `--policy` overrides.
 *
 * @internal
 */
final readonly class PolicyValueParser
{
    public function parseBool(mixed $value, string $path): bool
    {
        if (is_bool($value)) {
            return $value;
        }

        if (is_int($value) && ($value === 0 || $value === 1)) {
            return $value === 1;
        }

        if (is_string($value)) {
            $normalized = strtolower(trim($value));
            if ($normalized === 'true' || $normalized === '1') {
                return true;
            }
            if ($normalized === 'false' || $normalized === '0') {
                return false;
            }
        }

        throw CliConfigException::invalidValue($path, 'expected a boolean (true|false)');
    }

    public function parseInt(mixed $value, string $path, int $min = PHP_INT_MIN): int
    {
        $parsed = $this->extractInt($value, $path);

        if ($parsed < $min) {
            throw CliConfigException::invalidValue($path, sprintf('must be >= %d', $min));
        }

        return $parsed;
    }

    public function parseFloat(mixed $value, string $path, bool $positive = false): float
    {
        $parsed = $this->extractFloat($value, $path);

        if ($positive && $parsed <= 0.0) {
            throw CliConfigException::invalidValue($path, 'must be > 0');
        }

        return $parsed;
    }

    public function parseNullableFloat(mixed $value, string $path, bool $positive = false): ?float
    {
        if ($value === null || (is_string($value) && strtolower(trim($value)) === 'null')) {
            return null;
        }

        return $this->parseFloat($value, $path, $positive);
    }

    /**
     * @return list<string>
     */
    public function parseStringList(mixed $value, string $path): array
    {
        if (is_array($value)) {
            return $this->parseListArray($value, $path);
        }

        if (is_string($value)) {
            $trimmed = trim($value);
            if ($trimmed === '') {
                return [];
            }

            return array_values(array_filter(
                array_map(trim(...), explode(',', $trimmed)),
                static fn (string $item): bool => $item !== '',
            ));
        }

        throw CliConfigException::invalidValue($path, 'expected a list of strings');
    }

    public function parseString(mixed $value, string $path): string
    {
        if (is_string($value)) {
            return $value;
        }

        throw CliConfigException::invalidValue($path, 'expected a string');
    }

    private function extractInt(mixed $value, string $path): int
    {
        if (is_int($value)) {
            return $value;
        }

        if (is_string($value)) {
            $trimmed = trim($value);
            if (preg_match('/^-?\d+$/', $trimmed) === 1) {
                return (int) $trimmed;
            }
        }

        throw CliConfigException::invalidValue($path, 'expected an integer');
    }

    private function extractFloat(mixed $value, string $path): float
    {
        if (is_int($value) || is_float($value)) {
            $parsed = (float) $value;
        } elseif (is_string($value) && is_numeric(trim($value))) {
            $parsed = (float) trim($value);
        } else {
            throw CliConfigException::invalidValue($path, 'expected a number');
        }

        if (!is_finite($parsed)) {
            throw CliConfigException::invalidValue($path, 'expected a finite number');
        }

        return $parsed;
    }

    /**
     * @param  array<array-key, mixed>  $items
     * @return list<string>
     */
    private function parseListArray(array $items, string $path): array
    {
        $result = [];
        foreach ($items as $item) {
            if (!is_string($item)) {
                throw CliConfigException::invalidValue($path, 'expected all list entries to be strings');
            }
            $trimmed = trim($item);
            if ($trimmed !== '') {
                $result[] = $trimmed;
            }
        }

        return $result;
    }
}
