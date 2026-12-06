<?php

declare(strict_types=1);

namespace Alama\Arazzo;

use Alama\Arazzo\Contracts\Composition\ObservabilityContext;
use Alama\Arazzo\Contracts\Composition\ProtocolBindings;
use Alama\Arazzo\Contracts\Composition\ProtocolContext;
use Alama\Arazzo\Contracts\Composition\ProtocolExtensionInterface;
use Alama\Arazzo\Contracts\Composition\ProtocolPolicies;
use Alama\Arazzo\Contracts\Composition\SourceContext;
use Alama\Arazzo\Contracts\Composition\TransportContext;
use Alama\Arazzo\Document\Document;
use Alama\Arazzo\Expression\Expression;
use Alama\Arazzo\Runner\AsyncRunner;
use Alama\Arazzo\Runner\Runner;
use Alama\Arazzo\Sources\Sources;
use Alama\Arazzo\Sources\SourcesInterface;

/**
 * Lazily constructs and memoizes the wired Arazzo object graph for a single
 * immutable {@see Arazzo} facade configuration.
 *
 * @internal stays out of the advertised contract; not part of the public API surface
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
        private readonly ObservabilityContext $observability,
        private readonly ?SourcesInterface $customSources,
        private readonly array $extensions,
        private readonly array $policies,
    ) {}

    public static function createDocument(): Document
    {
        return Document::create();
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

    private function document(): Document
    {
        return $this->document ??= self::createDocument();
    }

    private function expression(): Expression
    {
        return $this->expression ??= Expression::create($this->observability->dispatcher);
    }

    private function baseSources(): SourcesInterface
    {
        if ($this->baseSources !== null) {
            return $this->baseSources;
        }

        if ($this->customSources !== null) {
            return $this->baseSources = $this->customSources;
        }

        $sources = Sources::create()->withHttpClient(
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

        $sources = $this->baseSources();
        $context = new ProtocolContext(
            expression: $this->expression(),
            sources: new SourceContext(
                resolver: $sources,
                fetcher: $sources,
            ),
            transport: $this->transport,
            observability: $this->observability,
            policies: new ProtocolPolicies($this->policies),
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
