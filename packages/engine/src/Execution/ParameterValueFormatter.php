<?php

declare(strict_types=1);

namespace Alama\Arazzo\Engine\Execution;

use Stringable;

/**
 * Formats scalar, boolean, object, and associative parameter values for
 * RFC 6570 / OpenAPI parameter serialization.
 *
 * @internal stays out of the advertised contract; not part of the public API surface
 */
final class ParameterValueFormatter
{
    public static function stringify(mixed $val): string
    {
        if (is_bool($val)) {
            return $val ? 'true' : 'false';
        }

        if (is_scalar($val) || $val instanceof Stringable) {
            return (string) $val;
        }

        return is_array($val) || is_object($val) ? (json_encode($val) ?: '') : '';
    }

    /**
     * @param  array<array-key, mixed>  $value
     * @param  'urlencode'|'rawurlencode'|'none'  $encode  Path styles use rawurlencode (RFC 3986, spaces as %20); query/form styles keep form-urlencoded.
     * @return list<string>
     */
    public static function assocParts(array $value, string $prefix, string $kvSep, string $encode = 'urlencode'): array
    {
        $parts = [];
        foreach ($value as $k => $v) {
            $key = self::stringify($k);
            $val = self::stringify($v);
            $encodedPair = match ($encode) {
                'none' => $key.$kvSep.$val,
                'rawurlencode' => rawurlencode($key).$kvSep.rawurlencode($val),
                'urlencode' => urlencode($key).$kvSep.urlencode($val),
            };
            $parts[] = $prefix.$encodedPair;
        }

        return $parts;
    }
}
