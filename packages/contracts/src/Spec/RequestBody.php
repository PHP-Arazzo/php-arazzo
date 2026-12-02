<?php

declare(strict_types=1);

namespace Alama\Arazzo\Contracts\Spec;

final readonly class RequestBody
{
    /** @param list<PayloadReplacement> $replacements */
    public function __construct(
        public ?string $contentType = null,
        public mixed $payload = null,
        public array $replacements = [],
    ) {}
}
