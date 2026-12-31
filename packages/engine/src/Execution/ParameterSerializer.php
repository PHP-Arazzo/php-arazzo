<?php

declare(strict_types=1);

namespace Alama\Arazzo\Engine\Execution;

use Alama\Arazzo\Document\Parser\Exceptions\UnsupportedSerializationStyleException;

/**
 * @internal stays out of the advertised contract; not part of the public API surface
 */
class ParameterSerializer
{
    /**
     * @param  array<string, array<string, mixed>>  $normalizedParams
     * @param  array<string, mixed>  $payload
     * @return array<string, string>
     */
    public function serialize(string $location, array $normalizedParams, array $payload): array
    {
        $serialized = [];
        foreach ($payload as $name => $value) {
            $def = $normalizedParams[$name] ?? [];
            /** @var string $style */
            $style = $def['style'] ?? self::getDefaultStyle($location);
            /** @var bool $explode */
            $explode = $def['explode'] ?? self::isDefaultExplode($style);

            $serialized[$name] = self::serializeValue($name, $value, $style, $explode, $location);
        }

        return $serialized;
    }

    private function getDefaultStyle(string $location): string
    {
        return match ($location) {
            'query', 'cookie' => 'form',
            'path', 'header' => 'simple',
            default => 'simple',
        };
    }

    private function isDefaultExplode(string $style): bool
    {
        return $style === 'form';
    }

    public function serializeValue(string $name, mixed $value, string $style, bool $explode, string $location): string
    {
        return match ($style) {
            'simple' => self::serializeSimple($value, $explode, $location),
            'form' => self::serializeForm($name, $value, $explode),
            'matrix' => self::serializeMatrix($name, $value, $explode),
            'label' => self::serializeLabel($value, $explode),
            'spaceDelimited' => self::serializeDelimited($name, $value, $explode, ' '),
            'pipeDelimited' => self::serializeDelimited($name, $value, $explode, '|'),
            'deepObject' => self::serializeDeepObject($name, $value),
            default => throw UnsupportedSerializationStyleException::forStyle($style, $location),
        };
    }

    /**
     * Path values are percent-encoded per RFC 3986 (spaces become %20) while
     * `,`/`=` style delimiters stay literal; header values remain raw.
     */
    private function serializeSimple(mixed $value, bool $explode, string $location): string
    {
        if (is_array($value)) {
            // associative vs sequential
            if (array_is_list($value)) {
                $mapped = array_map(
                    fn ($v) => self::encodeForLocation(ParameterValueFormatter::stringify($v), $location),
                    $value,
                );

                return implode(',', $mapped);
            }

            $encode = $location === 'path' ? 'rawurlencode' : 'none';

            return implode(',', ParameterValueFormatter::assocParts($value, '', $explode ? '=' : ',', $encode));
        }

        return self::encodeForLocation(ParameterValueFormatter::stringify($value), $location);
    }

    private static function encodeForLocation(string $value, string $location): string
    {
        return $location === 'path' ? rawurlencode($value) : $value;
    }

    private function serializeForm(string $name, mixed $value, bool $explode): string
    {
        if (is_array($value)) {
            if (array_is_list($value)) {
                if ($explode) {
                    // ?id=3&id=4&id=5
                    $parts = array_map(fn ($v) => urlencode($name).'='.urlencode(ParameterValueFormatter::stringify($v)), $value);

                    return implode('&', $parts);
                }

                // ?id=3,4,5
                return urlencode($name).'='.implode(',', array_map(fn ($v) => urlencode(ParameterValueFormatter::stringify($v)), $value));
            }

            return $explode
                ? implode('&', ParameterValueFormatter::assocParts($value, '', '='))
                : urlencode($name).'='.implode(',', ParameterValueFormatter::assocParts($value, '', ','));
        }

        return urlencode($name).'='.urlencode(ParameterValueFormatter::stringify($value));
    }

    private function serializeMatrix(string $name, mixed $value, bool $explode): string
    {
        // Matrix styles are path-only: rawurlencode so spaces become %20, never +.
        if (is_array($value)) {
            if (array_is_list($value)) {
                if ($explode) {
                    $parts = array_map(fn ($v) => ';'.rawurlencode($name).'='.rawurlencode(ParameterValueFormatter::stringify($v)), $value);

                    return implode('', $parts);
                }

                return ';'.rawurlencode($name).'='.implode(',', array_map(fn ($v) => rawurlencode(ParameterValueFormatter::stringify($v)), $value));
            }

            return $explode
                ? implode('', ParameterValueFormatter::assocParts($value, ';', '=', 'rawurlencode'))
                : ';'.rawurlencode($name).'='.implode(',', ParameterValueFormatter::assocParts($value, '', ',', 'rawurlencode'));
        }

        return ';'.rawurlencode($name).'='.rawurlencode(ParameterValueFormatter::stringify($value));
    }

    private function serializeLabel(mixed $value, bool $explode): string
    {
        // Label styles are path-only: rawurlencode so spaces become %20, never +.
        if (is_array($value)) {
            if (array_is_list($value)) {
                return '.'.implode($explode ? '.' : ',', array_map(fn ($v) => rawurlencode(ParameterValueFormatter::stringify($v)), $value));
            }

            return '.'.implode($explode ? '.' : ',', ParameterValueFormatter::assocParts($value, '', $explode ? '=' : ',', 'rawurlencode'));
        }

        return '.'.rawurlencode(ParameterValueFormatter::stringify($value));
    }

    /**
     * deepObject (query only): ?param[prop]=value&param[prop2]=value2 —
     * nested objects recurse as param[a][b]=v.
     */
    private function serializeDeepObject(string $name, mixed $value): string
    {
        if (!is_array($value) || array_is_list($value)) {
            // Non-object values degrade to a plain form pair.
            return urlencode($name).'='.urlencode(ParameterValueFormatter::stringify($value));
        }

        $parts = [];
        foreach ($value as $k => $v) {
            foreach (self::deepObjectPairs(urlencode($name).'['.urlencode(ParameterValueFormatter::stringify($k)).']', $v) as $pair) {
                $parts[] = $pair;
            }
        }

        return implode('&', $parts);
    }

    /**
     * @return list<string>
     */
    private function deepObjectPairs(string $prefix, mixed $value): array
    {
        if (is_array($value) && !array_is_list($value)) {
            /** @var list<string> $pairs */
            $pairs = [];
            foreach ($value as $k => $v) {
                foreach (self::deepObjectPairs($prefix.'['.urlencode(ParameterValueFormatter::stringify($k)).']', $v) as $pair) {
                    $pairs[] = $pair;
                }
            }

            return $pairs;
        }

        return [$prefix.'='.urlencode(ParameterValueFormatter::stringify($value))];
    }

    private function serializeDelimited(string $name, mixed $value, bool $explode, string $delimiter): string
    {
        $encodedDelimiter = urlencode($delimiter);
        if (is_array($value)) {
            if ($explode) {
                $parts = array_map(fn ($v) => urlencode($name).'='.urlencode(ParameterValueFormatter::stringify($v)), $value);

                return implode('&', $parts);
            }

            return urlencode($name).'='.implode($encodedDelimiter, array_map(fn ($v) => urlencode(ParameterValueFormatter::stringify($v)), $value));
        }

        return urlencode($name).'='.urlencode(ParameterValueFormatter::stringify($value));
    }
}
