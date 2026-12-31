<?php

declare(strict_types=1);

namespace Alama\Arazzo\Contracts\Async;

use Alama\Arazzo\Contracts\Policy\SourcePolicy;

final readonly class AsyncReceiveRequest
{
    /**
     * @param  array<string, mixed>  $bindings
     */
    public function __construct(
        public AsyncChannelTarget $target,
        public int $timeoutMs,
        public ?string $correlationId = null,
        public ?SourcePolicy $sourcePolicy = null,
        public array $bindings = [],
    ) {}
}
