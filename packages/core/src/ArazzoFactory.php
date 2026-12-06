<?php

declare(strict_types=1);

namespace Alama\Arazzo;

use Alama\Arazzo\Contracts\Composition\ObservabilityContext;
use Alama\Arazzo\Contracts\Composition\ProtocolBindings;
use Alama\Arazzo\Contracts\Composition\ProtocolContext;
use Alama\Arazzo\Contracts\Composition\ProtocolExtensionInterface;
use Alama\Arazzo\Contracts\Composition\TransportContext;
use Alama\Arazzo\Document\Document;
use Alama\Arazzo\Expression\Expression;
use Alama\Arazzo\Runner\AsyncRunner;
use Alama\Arazzo\Runner\Runner;
use Alama\Arazzo\Sources\Sources;
use Alama\Arazzo\Sources\SourcesInterface;

/**
 * Immutable fluent factory that lazily constructs and memoizes the wired Arazzo
 * object graph without any DI container dependency.
 *
 * Use {@see Arazzo::make()} for standard auto-discovery of installed
 * `#[AsProtocolPlugin]` packages, or construct `ArazzoFactory` directly for
 * explicit zero-discovery wiring in DI containers and isolated tests.
 */
final class ArazzoFactory
{
    private ?Document $document = null;

    private ?Expression $expression = null;

    private ?SourcesInterface $baseSources = null;

    private ?SourcesInterface $sources = null;

    private ?ProtocolBindings $bindings = null;

    private ?Runner $runner = null;

    private ?AsyncRunner $asyncRunner = null;

    /**
     * @param  list<ProtocolExtensionInterface>  $extensions
     * @param  array<class-string, object>  $policies
     */
    public function __construct(
        private readonly TransportContext $transport,
        private readonly ObservabilityContext $observability = new ObservabilityContext(),
        private readonly ?SourcesInterface $customSources = null,
        private readonly array $extensions = [],
        private readonly array $policies = [],
    ) {}

    public function withExtension(ProtocolExtensionInterface $extension): self
    {
        return new self(
            $this->transport,
            $this->observability,
            $this->customSources,
            [...$this->extensions, $extension],
            $this->policies,
        );
    }

    public function withTransport(TransportContext $transport): self
    {
        return new self(
            $transport,
            $this->observability,
            $this->customSources,
            $this->extensions,
            $this->policies,
        );
    }

    public function withObservability(ObservabilityContext $observability): self
    {
        return new self(
            $this->transport,
            $observability,
            $this->customSources,
            $this->extensions,
            $this->policies,
        );
    }

    /**
     * Immutably register or override a protocol-specific policy value object
     * (e.g. HttpPolicy, SoapPolicy, RpcPolicy) consumed by its protocol plugin
     * via `ProtocolContext::policy()`.
     */
    public function withProtocolPolicy(object $policy): self
    {
        return new self(
            $this->transport,
            $this->observability,
            $this->customSources,
            $this->extensions,
            [...$this->policies, $policy::class => $policy],
        );
    }

    public function withSources(SourcesInterface $sources): self
    {
        return new self(
            $this->transport,
            $this->observability,
            $sources,
            $this->extensions,
            $this->policies,
        );
    }

    public function document(): Document
    {
        return $this->document ??= Document::make();
    }

    public function expression(): Expression
    {
        return $this->expression ??= Expression::make($this->observability->dispatcher);
    }

    public function sources(): SourcesInterface
    {
        if ($this->sources !== null) {
            return $this->sources;
        }

        $sources = $this->baseSources();
        foreach ($this->bindings()->normalizers as $normalizer) {
            $sources = $sources->withNormalizer($normalizer);
        }

        return $this->sources = $sources;
    }

    public function runner(): Runner
    {
        return $this->runner ??= $this->configureRunner(
            new Runner($this->document(), $this->expression()),
        );
    }

    public function asyncRunner(): AsyncRunner
    {
        return $this->asyncRunner ??= $this->configureRunner(
            new AsyncRunner($this->document(), $this->expression()),
        );
    }

    private function baseSources(): SourcesInterface
    {
        if ($this->baseSources !== null) {
            return $this->baseSources;
        }

        if ($this->customSources !== null) {
            return $this->baseSources = $this->customSources;
        }

        $sources = Sources::make()->withHttpClient(
            $this->transport->httpClient,
            $this->transport->requestFactory,
        );

        if ($this->observability->logger !== null) {
            $sources = $sources->withLogger($this->observability->logger);
        }

        if ($this->observability->tracer !== null) {
            $sources = $sources->withTracer($this->observability->tracer);
        }

        return $this->baseSources = $sources;
    }

    private function bindings(): ProtocolBindings
    {
        if ($this->bindings !== null) {
            return $this->bindings;
        }

        $context = ProtocolContext::from(
            expression: $this->expression(),
            sources: $this->baseSources(),
            transport: $this->transport,
            observability: $this->observability,
            policies: $this->policies,
        );

        $bindings = new ProtocolBindings();
        foreach ($this->extensions as $extension) {
            $bindings = $extension->register($context, $bindings);
        }

        return $this->bindings = $bindings;
    }

    /**
     * @template T of Runner|AsyncRunner
     *
     * @param  T  $runner
     * @return T
     */
    private function configureRunner(Runner|AsyncRunner $runner): Runner|AsyncRunner
    {
        foreach ($this->bindings()->executors as $executor) {
            $runner = $runner->withExecutor($executor);
        }

        if ($this->observability->logger !== null) {
            $runner = $runner->withLogger($this->observability->logger);
        }

        if ($this->observability->tracer !== null) {
            $runner = $runner->withTracer($this->observability->tracer);
        }

        if ($this->observability->dispatcher !== null) {
            $runner = $runner->withEventDispatcher($this->observability->dispatcher);
        }

        if ($this->observability->clock !== null) {
            $runner = $runner->withClock($this->observability->clock);
        }

        return $runner;
    }
}
