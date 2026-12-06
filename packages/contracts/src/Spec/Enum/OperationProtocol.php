<?php

declare(strict_types=1);

namespace Alama\Arazzo\Contracts\Spec\Enum;

/**
 * Canonical protocol identifiers shipped with first-party Arazzo protocol packages.
 *
 * Third-party protocol extensions may use any custom string identifier alongside
 * these canonical enum values.
 */
enum OperationProtocol: string
{
    case Soap = 'soap';
    case Rpc = 'rpc';
    case AsyncApi = 'asyncapi';
    case Http = 'http';
}
