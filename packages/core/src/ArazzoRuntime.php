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
use Alama\Arazzo\Contracts\Interfaces\DocumentInterface;
use Alama\Arazzo\Contracts\Interfaces\ExpressionInterface;
use Alama\Arazzo\Runner\AsyncRunnerInterface;
use Alama\Arazzo\Runner\RunnerInterface;
use Alama\Arazzo\Sources\SourcesInterface;

/**
 * Lazily constructs and memoizes the wired Arazzo object graph for a single
 * immutable {@see Arazzo} configuration.
 *
 * @internal stays out of the advertised contract; not part of the public API surface
 */
final class ArazzoRuntime
{
    private ?DocumentInterface $document = null;

    private ?ExpressionInterface $expression = null;

    private ?TransportContext $resolvedTransport = null;

    private ?SourcesInterface $baseSources = null;

    private ?SourcesInterface $sources = null;

    private ?ProtocolBindings $bindings = null;

    private ?RunnerInterface $runner = null;

    private ?AsyncRunnerInterface $asyncRunner = null;

    /**
     * @param  list<ProtocolExtensionInterface>  $extensions
     */
    public function __construct(
        private readonly ?TransportContext $transport,
        private readonly ObservabilityContext $observability,
        private readonly ?SourcesInterface $customSources,
        private readonly array $extensions,
        private readonly ProtocolPolicies $policies,
    ) {}

    public function document(): DocumentInterface
    {
        return $this->document ??= ArazzoCoreFactory::document();
    }

    public function expression(): ExpressionInterface
    {
        return $this->expression ??= ArazzoCoreFactory::expression($this->observability);
    }

    public function transport(): TransportContext
    {
        return $this->resolvedTransport ??= ($this->transport ?? ArazzoCoreFactory::defaultTransport());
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

    public function bindings(): ProtocolBindings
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
            transport: $this->transport(),
            observability: $this->observability,
            policies: $this->policies,
        );

        $bindings = new ProtocolBindings();
        foreach ($this->extensions as $extension) {
            $bindings = $extension->register($context, $bindings);
        }

        return $this->bindings = $bindings;
    }

    private function baseSources(): SourcesInterface
    {
        return $this->baseSources ??= ($this->customSources ?? ArazzoCoreFactory::sources(
            $this->transport(),
            $this->observability,
        ));
    }

    public function runner(): RunnerInterface
    {
        return $this->runner ??= ArazzoRunnerBuilder::buildRunner(
            $this->document(),
            $this->expression(),
            $this->bindings(),
            $this->observability,
        );
    }

    public function asyncRunner(): AsyncRunnerInterface
    {
        return $this->asyncRunner ??= ArazzoRunnerBuilder::buildAsyncRunner(
            $this->document(),
            $this->expression(),
            $this->bindings(),
            $this->observability,
        );
    }
}
