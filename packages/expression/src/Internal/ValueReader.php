<?php

declare(strict_types=1);

namespace Alama\Arazzo\Expression\Internal;

use Alama\Arazzo\Contracts\Interfaces\ResponseTransferInterface;
use Alama\Arazzo\Expression\JsonPointer;

/**
 * @internal stays out of the advertised contract; shared by the reference evaluators.
 */
final readonly class ValueReader
{
    public function __construct(private JsonPointer $jsonPointer) {}

    /**
     * Apply an optional `#/json-pointer` suffix to a value. An absent or empty
     * pointer is the value itself (RFC 6901 §3); a non-empty pointer addresses
     * structure, so a scalar value yields null.
     */
    public function withPointer(mixed $value, ?string $pointer): mixed
    {
        if ($pointer === null || $pointer === '') {
            return $value;
        }

        return is_array($value) ? $this->jsonPointer->resolve($value, $pointer) : null;
    }

    /**
     * Resolve a pointer against a step response body. Protocol executors that
     * wrap a {@see ResponseTransferInterface} expose their structured view
     * (`json`, `proto`, `xml`) or raw payload transparently through
     * `$response.body`. Without a pointer the value is returned as-is so
     * XPath/text criteria can read DOM/XML strings directly (#274).
     */
    public function body(mixed $body, ?string $pointer): mixed
    {
        $unwrapped = self::unwrapTransfer($body);

        return $pointer === null ? $unwrapped : $this->withPointer($unwrapped, $pointer);
    }

    private static function unwrapTransfer(mixed $body): mixed
    {
        if (is_array($body) && ($body['transfer'] ?? null) instanceof ResponseTransferInterface) {
            $body = $body['transfer'];
        }

        if (!$body instanceof ResponseTransferInterface) {
            return $body;
        }

        return $body->view('json')
            ?? $body->view('proto')
            ?? $body->view('xml')
            ?? $body->rawBody();
    }

    /**
     * @param  array<array-key, mixed>  $data
     * @return array<array-key, mixed>
     */
    public function map(array $data, string $key): array
    {
        $value = $data[$key] ?? [];

        return is_array($value) ? $value : [];
    }

    /**
     * @param  array<array-key, mixed>  $data
     */
    public function pointer(array $data, ?string $pointer): mixed
    {
        return $this->jsonPointer->resolve($data, $pointer);
    }
}
