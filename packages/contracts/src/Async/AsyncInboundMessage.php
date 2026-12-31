<?php

declare(strict_types=1);

namespace Alama\Arazzo\Contracts\Async;

final readonly class AsyncInboundMessage
{
    /**
     * @param  array<string, string>  $headers
     */
    public function __construct(
        public mixed $payload,
        public array $headers = [],
        public ?string $contentType = null,
        public ?string $rawBody = null,
    ) {}
}
