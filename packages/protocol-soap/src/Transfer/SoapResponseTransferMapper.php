<?php

declare(strict_types=1);

namespace Alama\Arazzo\Protocol\Soap\Transfer;

use DOMDocument;
use DOMElement;
use DOMXPath;
use Psr\Http\Message\ResponseInterface;

/**
 * Maps a raw PSR-7 SOAP response into a `SoapResponseTransfer`.
 *
 * Rules (documented homes, consumed by the SOAP executor):
 *   - 2xx + parsable XML envelope → view('xml') set; SOAP 1.1/1.2 fault
 *     envelopes additionally set meta['soap.faultcode'] / ['soap.faultstring']
 *     and optional fault metadata ('soap.faultsubcode', 'soap.faultactor',
 *     'soap.faultdetail').
 *   - HTTP 400/500 + parsable XML SOAP 1.1/1.2 fault envelope (SOAP 1.1 §6.2,
 *     SOAP 1.2 §7.5.1.2) → view('xml') set and fault metadata populated so the
 *     response is classified as 'soap-fault' rather than 'transport'.
 *   - other non-2xx, unparsable body, or non-fault 400/500 body → raw status
 *     preserved, meta['error'] set.
 *
 * @internal stays out of the advertised contract; not part of the public API surface
 */
final class SoapResponseTransferMapper
{
    private const SOAP11_NS = 'http://schemas.xmlsoap.org/soap/envelope/';

    private const SOAP12_NS = 'http://www.w3.org/2003/05/soap-envelope';

    /** @var list<int> */
    private const FAULT_HTTP_STATUSES = [400, 500];

    public function map(ResponseInterface $response): SoapResponseTransfer
    {
        $status = $response->getStatusCode();
        $headers = $this->flattenHeaders($response->getHeaders());
        $rawBody = (string) $response->getBody();

        $isSuccess = $status >= 200 && $status < 300;
        $dom = ($isSuccess || $this->allowsFaultEnvelope($status)) ? $this->parseXml($rawBody) : null;

        if ($dom !== null) {
            $meta = $this->extractFaultMeta($dom);
            if ($isSuccess || $meta !== []) {
                return new SoapResponseTransfer(
                    status: $status,
                    headers: $headers,
                    rawBody: $rawBody,
                    views: ['xml' => $dom],
                    meta: $meta,
                );
            }
        }

        return new SoapResponseTransfer(
            status: $status,
            headers: $headers,
            rawBody: $rawBody,
            views: [],
            meta: ['error' => 'Unparsable or non-2xx SOAP response.'],
        );
    }

    private function allowsFaultEnvelope(int $status): bool
    {
        return in_array($status, self::FAULT_HTTP_STATUSES, true);
    }

    private function parseXml(string $rawBody): ?DOMDocument
    {
        if ($rawBody === '') {
            return null;
        }

        $dom = new DOMDocument();

        $previous = libxml_use_internal_errors(true);
        libxml_clear_errors();
        try {
            $loaded = $dom->loadXML($rawBody, LIBXML_NONET);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }

        return $loaded ? $dom : null;
    }

    /**
     * @return array<string, string>
     */
    private function extractFaultMeta(DOMDocument $dom): array
    {
        $xpath = new DOMXPath($dom);
        $xpath->registerNamespace('s11', self::SOAP11_NS);
        $xpath->registerNamespace('s12', self::SOAP12_NS);

        $soap11Fault = $this->firstElement($xpath, '/s11:Envelope/s11:Body/s11:Fault');
        if ($soap11Fault !== null) {
            return $this->extractSoap11Fault($dom, $xpath, $soap11Fault);
        }

        $soap12Fault = $this->firstElement($xpath, '/s12:Envelope/s12:Body/s12:Fault');
        if ($soap12Fault !== null) {
            return $this->extractSoap12Fault($dom, $xpath, $soap12Fault);
        }

        return [];
    }

    /**
     * @return array<string, string>
     */
    private function extractSoap11Fault(DOMDocument $dom, DOMXPath $xpath, DOMElement $fault): array
    {
        return $this->buildFaultMeta(
            code: $this->firstText($xpath, './*[local-name()="faultcode"]', $fault),
            reason: $this->firstText($xpath, './*[local-name()="faultstring"]', $fault),
            subcode: null,
            actor: $this->firstText($xpath, './*[local-name()="faultactor"]', $fault),
            detail: $this->innerXml($dom, $this->firstElement($xpath, './*[local-name()="detail"]', $fault)),
        );
    }

    /**
     * @return array<string, string>
     */
    private function extractSoap12Fault(DOMDocument $dom, DOMXPath $xpath, DOMElement $fault): array
    {
        return $this->buildFaultMeta(
            code: $this->firstText($xpath, './*[local-name()="Code"]/*[local-name()="Value"]', $fault),
            reason: $this->firstText($xpath, './*[local-name()="Reason"]/*[local-name()="Text"]', $fault),
            subcode: $this->firstText($xpath, './*[local-name()="Code"]/*[local-name()="Subcode"]/*[local-name()="Value"]', $fault),
            actor: $this->firstText($xpath, './*[local-name()="Role"]', $fault),
            detail: $this->innerXml($dom, $this->firstElement($xpath, './*[local-name()="Detail"]', $fault)),
        );
    }

    /**
     * @return array<string, string>
     */
    private function buildFaultMeta(
        ?string $code,
        ?string $reason,
        ?string $subcode,
        ?string $actor,
        ?string $detail,
    ): array {
        if ($code === null) {
            return [];
        }

        $optional = [
            'soap.faultstring' => $reason,
            'soap.faultsubcode' => $subcode,
            'soap.faultactor' => $actor,
            'soap.faultdetail' => $detail,
        ];

        $meta = ['soap.faultcode' => $code];
        foreach ($optional as $key => $value) {
            if ($value !== null) {
                $meta[$key] = $value;
            }
        }

        return $meta;
    }

    private function firstElement(DOMXPath $xpath, string $expression, ?DOMElement $context = null): ?DOMElement
    {
        $nodes = $xpath->query($expression, $context);
        $node = $nodes === false ? null : $nodes->item(0);

        return $node instanceof DOMElement ? $node : null;
    }

    private function firstText(DOMXPath $xpath, string $expression, DOMElement $context): ?string
    {
        $element = $this->firstElement($xpath, $expression, $context);
        if ($element === null) {
            return null;
        }

        $text = trim($element->textContent);

        return $text !== '' ? $text : null;
    }

    private function innerXml(DOMDocument $dom, ?DOMElement $element): ?string
    {
        if ($element === null) {
            return null;
        }

        $buffer = '';
        foreach ($element->childNodes as $child) {
            $chunk = $dom->saveXML($child);
            if ($chunk !== false) {
                $buffer .= $chunk;
            }
        }

        $trimmed = trim($buffer);

        return $trimmed !== '' ? $trimmed : null;
    }

    /**
     * @param  array<array-key, array<string>>  $headers
     * @return array<string, string>
     */
    private function flattenHeaders(array $headers): array
    {
        $flattened = [];
        foreach ($headers as $name => $values) {
            $first = ($values[array_key_first($values)] ?? '');

            $flattened[(string) $name] = (string) $first;
        }

        return $flattened;
    }
}
