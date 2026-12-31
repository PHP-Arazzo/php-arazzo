<?php

declare(strict_types=1);

namespace Alama\Arazzo\Contracts\Async;

final readonly class AsyncMessageEnvelope
{
    /**
     * @param  array<string, string>  $headers
     * @param  array<string, mixed>  $bindings
     * @param  array<string, mixed>  $query
     */
    public function __construct(
        public mixed $payload = null,
        public ?string $contentType = 'application/json',
        public array $headers = [],
        public array $bindings = [],
        public array $query = [],
    ) {}
}
