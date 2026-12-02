<?php

declare(strict_types=1);

namespace Alama\Arazzo\Engine\Protocol;

use Alama\Arazzo\Contracts\Composition\ProtocolBindings;

/**
 * Extension point for protocol packages (HTTP/OpenAPI, AsyncAPI, SOAP, RPC,
 * or third-party protocols) to register their operation executors and resolvers
 * into the composition root.
 */
interface ProtocolExtensionInterface
{
    public function register(ProtocolContext $context, ProtocolBindings $bindings): ProtocolBindings;
}
