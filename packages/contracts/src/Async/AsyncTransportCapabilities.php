<?php

declare(strict_types=1);

namespace Alama\Arazzo\Contracts\Async;

final readonly class AsyncTransportCapabilities
{
    public function __construct(
        public bool $blockingReceive = false,
        public bool $retainedMessages = false,
    ) {}

    public function supportsBlockingReceive(): bool
    {
        return $this->blockingReceive;
    }

    public function supportsRetainedMessages(): bool
    {
        return $this->retainedMessages;
    }
}
