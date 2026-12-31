<?php

declare(strict_types=1);

namespace Alama\Arazzo\Contracts\Async;

final readonly class AsyncSendReceipt
{
    /**
     * @param  array<string, string>  $headers
     */
    public function __construct(
        public ?int $statusCode = null,
        public array $headers = [],
        public mixed $payload = null,
    ) {}
}
