<?php

declare(strict_types=1);

namespace Alama\Arazzo;

use Alama\Arazzo\Contracts\Composition\ObservabilityContext;
use Alama\Arazzo\Contracts\Composition\ProtocolBindings;
use Alama\Arazzo\Contracts\Composition\TransportContext;
use Alama\Arazzo\Contracts\Interfaces\DocumentInterface;
use Alama\Arazzo\Engine\Protocol\ProtocolContext;
use Alama\Arazzo\Engine\Protocol\ProtocolExtensionInterface;
use Alama\Arazzo\Expression\ExpressionInterface;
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
        return $this->sources ??= ($this->customSources ?? ArazzoCoreFactory::sources(
            $this->transport(),
            $this->observability,
        ));
    }

    public function bindings(): ProtocolBindings
    {
        if ($this->bindings !== null) {
            return $this->bindings;
        }

        $sources = $this->sources();
        $context = new ProtocolContext(
            expression: $this->expression(),
            sources: $sources,
            sourceFetcher: $sources,
            transport: $this->transport(),
            observability: $this->observability,
        );

        $bindings = new ProtocolBindings();
        foreach ($this->extensions as $extension) {
            $bindings = $extension->register($context, $bindings);
        }

        return $this->bindings = $bindings;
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
