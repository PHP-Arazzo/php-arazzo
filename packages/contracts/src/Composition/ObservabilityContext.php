<?php

declare(strict_types=1);

namespace Alama\Arazzo\Contracts\Composition;

use Alama\Arazzo\Contracts\Observability\TracerInterface;
use Psr\Clock\ClockInterface;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Log\LoggerInterface;

/**
 * Immutable observability ports shared across facades and protocol extensions.
 */
final readonly class ObservabilityContext
{
    public function __construct(
        public ?LoggerInterface $logger = null,
        public ?TracerInterface $tracer = null,
        public ?EventDispatcherInterface $dispatcher = null,
        public ?ClockInterface $clock = null,
    ) {}

    public static function create(): self
    {
        return new self();
    }

    public function withLogger(LoggerInterface $logger): self
    {
        return new self($logger, $this->tracer, $this->dispatcher, $this->clock);
    }

    public function withTracer(TracerInterface $tracer): self
    {
        return new self($this->logger, $tracer, $this->dispatcher, $this->clock);
    }

    public function withEventDispatcher(EventDispatcherInterface $dispatcher): self
    {
        return new self($this->logger, $this->tracer, $dispatcher, $this->clock);
    }

    public function withClock(ClockInterface $clock): self
    {
        return new self($this->logger, $this->tracer, $this->dispatcher, $clock);
    }
}
