<?php

declare(strict_types=1);

namespace Alama\Arazzo\Expression\Internal;

/**
 * Canonical scalar-to-string conversion that serializes booleans as JSON-style
 * `"true"` / `"false"` rather than PHP's `"1"` / `""`.
 *
 * @internal stays out of the advertised contract; consumed by evaluators and interpolators.
 */
final readonly class ScalarStringifier
{
    public static function stringify(bool|int|float|string $value): string
    {
        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }

        return (string) $value;
    }
}
