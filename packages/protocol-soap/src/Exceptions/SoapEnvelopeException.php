<?php

declare(strict_types=1);

namespace Alama\Arazzo\Protocol\Soap\Exceptions;

use Alama\Arazzo\Engine\Exceptions\EngineException;
use Throwable;

/**
 * @internal stays out of the advertised contract; not part of the public API surface
 */
final class SoapEnvelopeException extends EngineException
{
    public static function elementCreationFailed(): self
    {
        return new self('Failed to create SOAP envelope element.', '/', 'soap.envelope_element_failed');
    }

    public static function invalidElementName(string $name, ?Throwable $previous = null): self
    {
        return new self(
            "Invalid XML element name '{$name}' in SOAP envelope.",
            '/',
            'soap.invalid_element_name',
            $previous,
        );
    }

    public static function invalidXml(): self
    {
        return new self(
            'SOAP requestBody XML payload is not well-formed XML.',
            '/',
            'soap.invalid_xml_payload',
        );
    }
}
