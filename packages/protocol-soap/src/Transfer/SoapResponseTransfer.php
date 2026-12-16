<?php

declare(strict_types=1);

namespace Alama\Arazzo\Protocol\Soap\Transfer;

use Alama\Arazzo\Contracts\Interfaces\ResponseTransferInterface;

/**
 * Typed SOAP response seam (spec D6). Mirrors the generic `ResponseTransfer`
 * of contracts (A6): six accessors over constructor state, no flat xml/json
 * properties — facets live in `views`, protocol extras in `meta`.
 *
 * Key homes (documented, consumed by the SOAP executor + criteria layer):
 *   - view('xml')               = parsed DOMDocument of the response envelope
 *   - meta['soap.faultcode']    = SOAP fault code, when the envelope is a fault
 *   - meta['soap.faultstring']  = SOAP fault reason/string, when the envelope is a fault
 *   - meta['soap.faultsubcode'] = SOAP 1.2 fault subcode, when present
 *   - meta['soap.faultactor']   = SOAP 1.1 faultactor or SOAP 1.2 Role, when present
 *   - meta['soap.faultdetail']  = serialized inner XML of fault detail, when present
 *   - meta['error']             = transport/parse failure signal
 *
 * @internal stays out of the advertised contract; not part of the public API surface
 */
final readonly class SoapResponseTransfer implements ResponseTransferInterface
{
    /**
     * @param  array<string, string>  $headers
     * @param  array<string, mixed>  $views
     * @param  array<string, mixed>  $meta
     */
    public function __construct(
        private mixed $status,
        private array $headers,
        private mixed $rawBody,
        private array $views = [],
        private array $meta = [],
    ) {}

    public function status(): mixed
    {
        return $this->status;
    }

    /** @return array<string, string> */
    public function headers(): array
    {
        return $this->headers;
    }

    public function rawBody(): mixed
    {
        return $this->rawBody;
    }

    public function hasView(string $name): bool
    {
        return array_key_exists($name, $this->views);
    }

    public function view(string $name): mixed
    {
        return $this->views[$name] ?? null;
    }

    /** @return array<string, mixed> */
    public function meta(): array
    {
        return $this->meta;
    }

    public function hasFailure(): bool
    {
        return isset($this->meta['soap.faultcode']) || isset($this->meta['error']);
    }

    public function failureCategory(): ?string
    {
        if (isset($this->meta['soap.faultcode'])) {
            return 'soap-fault';
        }

        return isset($this->meta['error']) ? 'transport' : null;
    }

    public function httpStatusCode(): int
    {
        return is_int($this->status) ? $this->status : 500;
    }

    public function rawXmlBody(): ?string
    {
        return is_string($this->rawBody) ? $this->rawBody : null;
    }
}
