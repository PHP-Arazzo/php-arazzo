<?php

declare(strict_types=1);

namespace Alama\Arazzo\Expression\JsonPath;

/**
 * RFC 9535 §2.1 `Nothing` sentinel representing the absence of a JSON value.
 *
 * Distinct from JSON `null`: `Nothing == Nothing` is true, while
 * `Nothing == null` is false.
 *
 * @internal stays out of the advertised contract; used by JsonPath evaluation.
 */
final class Nothing
{
    private static ?self $instance = null;

    private function __construct() {}

    public static function value(): self
    {
        return self::$instance ??= new self();
    }
}
