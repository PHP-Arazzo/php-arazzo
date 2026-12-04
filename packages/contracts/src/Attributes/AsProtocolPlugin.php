<?php

declare(strict_types=1);

namespace Alama\Arazzo\Contracts\Attributes;

use Alama\Arazzo\Contracts\Spec\Enum\OperationProtocol;
use Attribute;

/**
 * Declares a protocol plugin class discoverable by the composition root
 * for registering protocol executors and operation resolvers.
 */
#[Attribute(Attribute::TARGET_CLASS)]
final readonly class AsProtocolPlugin
{
    public function __construct(
        public OperationProtocol|string $protocol,
    ) {}

    public function key(): string
    {
        return $this->protocol instanceof OperationProtocol
            ? $this->protocol->value
            : $this->protocol;
    }
}
