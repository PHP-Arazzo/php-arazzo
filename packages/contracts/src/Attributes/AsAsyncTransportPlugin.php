<?php

declare(strict_types=1);

namespace Alama\Arazzo\Contracts\Attributes;

use Attribute;

/**
 * Declares an AsyncAPI wire-transport plugin class discoverable by
 * `AsyncTransportRegistry` for one or more URI schemes or protocol identifiers.
 */
#[Attribute(Attribute::TARGET_CLASS)]
final readonly class AsAsyncTransportPlugin
{
    /**
     * @param  list<string>  $protocols
     */
    public function __construct(
        public array $protocols,
        public int $priority = 0,
    ) {}
}
