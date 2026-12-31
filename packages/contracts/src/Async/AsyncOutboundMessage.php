<?php

declare(strict_types=1);

namespace Alama\Arazzo\Contracts\Async;

use Alama\Arazzo\Contracts\Policy\SourcePolicy;

final readonly class AsyncOutboundMessage
{
    public function __construct(
        public AsyncChannelTarget $target,
        public AsyncMessageEnvelope $envelope = new AsyncMessageEnvelope(),
        public ?SourcePolicy $sourcePolicy = null,
        public ?float $timeoutSeconds = null,
        public string $stepId = '',
    ) {}
}
