<?php

declare(strict_types=1);

namespace Alama\Arazzo\Contracts\Async;

final readonly class AsyncChannelTarget
{
    public function __construct(
        public string $protocol,
        public string $targetUrl,
        public string $channelAddress = '',
        public ?string $brokerUri = null,
        public ?string $sourceName = null,
    ) {}
}
