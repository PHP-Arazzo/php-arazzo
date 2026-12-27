<?php

declare(strict_types=1);

namespace Alama\Arazzo\Protocol\Soap\Execution;

use Alama\Arazzo\Protocol\Soap\Exceptions\SoapEnvelopeException;
use DOMDocument;
use DOMElement;
use DOMException;

/**
 * DOM-based SOAP envelope builder (plan F4.2).
 *
 * Produces a SOAP 1.1/1.2 envelope whose body carries the operation element
 * (`<tns:{operationName}>` in the WSDL target namespace) with the step's
 * resolved parameters serialised as child elements: booleans use the XML
 * lexical form (true/false), nested arrays become nested elements, nulls
 * become empty elements, and an optional correlation id becomes a Header
 * child while the whole envelope round-trips through DOM.
 *
 * @internal stays out of the advertised contract; not part of the public API surface
 */
final class SoapEnvelope
{
    private const SOAP11_NS = 'http://schemas.xmlsoap.org/soap/envelope/';

    private const SOAP12_NS = 'http://www.w3.org/2003/05/soap-envelope';

    private const PREFIX = 'soapenv';

    /**
     * @param  array<string, mixed>  $parameters
     */
    public static function build(
        string $operationName,
        string $namespace,
        array $parameters,
        ?string $correlationId = null,
        string $soapVersion = '1.1',
    ): self {
        $soapNamespace = $soapVersion === '1.2' ? self::SOAP12_NS : self::SOAP11_NS;
        $dom = new DOMDocument('1.0', 'UTF-8');

        $envelope = self::element($dom, $soapNamespace, self::PREFIX.':Envelope');
        $dom->appendChild($envelope);

        if ($correlationId !== null) {
            $header = self::element($dom, $soapNamespace, self::PREFIX.':Header');
            $identifier = $dom->createElement('CorrelationId');
            $identifier->textContent = $correlationId;
            $header->appendChild($identifier);
            $envelope->appendChild($header);
        }

        $body = self::element($dom, $soapNamespace, self::PREFIX.':Body');
        $envelope->appendChild($body);

        $operation = self::element($dom, $namespace, 'tns:'.$operationName);
        $body->appendChild($operation);

        foreach ($parameters as $name => $value) {
            self::appendParameter($dom, $operation, (string) $name, $value);
        }

        return new self($dom);
    }

    public static function fromXml(string $xml): self
    {
        if (trim($xml) === '') {
            throw SoapEnvelopeException::invalidXml();
        }

        $dom = new DOMDocument('1.0', 'UTF-8');
        $previous = libxml_use_internal_errors(true);
        libxml_clear_errors();
        try {
            $loaded = $dom->loadXML($xml, LIBXML_NONET);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }

        if (!$loaded) {
            throw SoapEnvelopeException::invalidXml();
        }

        return new self($dom);
    }

    private function __construct(private readonly DOMDocument $dom) {}

    /**
     * The underlying DOM, exposed so the request builder can apply payload
     * replacements of selector type `xpath` to the built envelope (F4.6).
     */
    public function dom(): DOMDocument
    {
        return $this->dom;
    }

    public function __toString(): string
    {
        $xml = $this->dom->saveXML();

        return $xml === false ? '' : $xml;
    }

    private static function appendParameter(DOMDocument $dom, DOMElement $parent, string $name, mixed $value): void
    {
        if (is_array($value) && $value !== [] && array_is_list($value)) {
            foreach ($value as $item) {
                self::appendParameter($dom, $parent, $name, $item);
            }

            return;
        }

        $element = self::createElement($dom, $name);
        $parent->appendChild($element);

        if (is_array($value)) {
            foreach ($value as $childName => $childValue) {
                self::appendParameter($dom, $element, (string) $childName, $childValue);
            }

            return;
        }

        if ($value === null) {
            return;
        }

        $element->textContent = self::textFor($value);
    }

    private static function textFor(mixed $value): string
    {
        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }

        return is_scalar($value) ? (string) $value : '';
    }

    private static function createElement(DOMDocument $dom, string $name): DOMElement
    {
        try {
            return $dom->createElement($name);
        } catch (DOMException $e) {
            throw SoapEnvelopeException::invalidElementName($name, $e);
        }
    }

    private static function element(DOMDocument $dom, string $namespace, string $qualifiedName): DOMElement
    {
        try {
            $element = $dom->createElementNS($namespace, $qualifiedName);
        } catch (DOMException $e) {
            throw SoapEnvelopeException::invalidElementName($qualifiedName, $e);
        }

        if ($element === false) {
            throw SoapEnvelopeException::elementCreationFailed();
        }

        return $element;
    }
}
