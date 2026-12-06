<?php

declare(strict_types=1);

namespace Alama\Arazzo;

use Alama\Arazzo\Contracts\Attributes\AsProtocolPlugin;
use Alama\Arazzo\Contracts\Composition\ObservabilityContext;
use Alama\Arazzo\Contracts\Composition\ProtocolExtensionInterface;
use Alama\Arazzo\Contracts\Composition\TransportContext;
use Alama\Arazzo\Contracts\Discovery\PluginDiscovery;
use Alama\Arazzo\Contracts\Interfaces\DocumentInterface;
use Alama\Arazzo\Runner\AsyncRunnerInterface;
use Alama\Arazzo\Runner\RunnerInterface;
use Alama\Arazzo\Sources\SourcesInterface;
use GuzzleHttp\Client;
use GuzzleHttp\Psr7\HttpFactory;

/**
 * Single, statically typed composition root for wiring Arazzo facades and
 * installed protocol extensions without any DI container dependency.
 */
final class Arazzo
{
    private ?DocumentInterface $document = null;

    private ?ArazzoFactory $factory = null;

    /**
     * @param  list<ProtocolExtensionInterface>  $extensions
     * @param  array<class-string, object>  $policies
     */
    private function __construct(
        private readonly ?TransportContext $transport,
        private readonly ObservabilityContext $observability,
        private readonly ?SourcesInterface $customSources,
        private readonly array $extensions,
        private readonly array $policies,
    ) {}

    public static function create(): self
    {
        return new self(
            transport: null,
            observability: ObservabilityContext::create(),
            customSources: null,
            extensions: array_values(array_filter(
                PluginDiscovery::instantiate(AsProtocolPlugin::class),
                static fn (object $plugin): bool => $plugin instanceof ProtocolExtensionInterface,
            )),
            policies: [],
        );
    }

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

    public function runner(): RunnerInterface
    {
        return $this->factory()->runner();
    }

    public function asyncRunner(): AsyncRunnerInterface
    {
        return $this->factory()->asyncRunner();
    }

    public function document(): DocumentInterface
    {
        return $this->document ??= ArazzoFactory::createDocument();
    }

    public function sources(): SourcesInterface
    {
        return $this->factory()->sources();
    }

    private function factory(): ArazzoFactory
    {
        return $this->factory ??= new ArazzoFactory(
            $this->transport ?? TransportContext::fromPsrClient(new Client(), new HttpFactory()),
            $this->observability,
            $this->customSources,
            $this->extensions,
            $this->policies,
        );
    }
}
