<?php

declare(strict_types=1);

namespace Alama\Arazzo;

use Alama\Arazzo\Contracts\Composition\ObservabilityContext;
use Alama\Arazzo\Contracts\Composition\TransportContext;
use Alama\Arazzo\Contracts\Interfaces\DocumentInterface;
use Alama\Arazzo\Engine\Protocol\ProtocolExtensionInterface;
use Alama\Arazzo\Protocol\Http\Plugins\Protocol\HttpProtocolExtension;
use Alama\Arazzo\Protocol\Http\Policy\HttpPolicy;
use Alama\Arazzo\Runner\AsyncRunnerInterface;
use Alama\Arazzo\Runner\RunnerInterface;
use Alama\Arazzo\Sources\SourcesInterface;

/**
 * Single, statically typed composition root for wiring Arazzo facades and
 * installed protocol extensions without any DI container dependency.
 */
final class Arazzo
{
    private ?ArazzoRuntime $runtime = null;

    /**
     * @param  list<ProtocolExtensionInterface>  $extensions
     */
    private function __construct(
        private readonly ?TransportContext $transport,
        private readonly ObservabilityContext $observability,
        private readonly ?SourcesInterface $customSources,
        private readonly array $extensions,
    ) {}

    public static function create(): self
    {
        return new self(
            transport: null,
            observability: ObservabilityContext::create(),
            customSources: null,
            extensions: ProtocolExtensionDiscovery::discover(),
        );
    }

    public function withExtension(ProtocolExtensionInterface $extension): self
    {
        return new self(
            $this->transport,
            $this->observability,
            $this->customSources,
            [...$this->extensions, $extension],
        );
    }

    public function withTransport(TransportContext $transport): self
    {
        return new self(
            $transport,
            $this->observability,
            $this->customSources,
            $this->extensions,
        );
    }

    public function withObservability(ObservabilityContext $observability): self
    {
        return new self(
            $this->transport,
            $observability,
            $this->customSources,
            $this->extensions,
        );
    }

    public function withHttpPolicy(HttpPolicy $policy): self
    {
        $updated = [];
        $replaced = false;

        foreach ($this->extensions as $extension) {
            if ($extension instanceof HttpProtocolExtension) {
                $updated[] = $extension->withPolicy($policy);
                $replaced = true;

                continue;
            }
            $updated[] = $extension;
        }

        if (!$replaced) {
            $updated[] = new HttpProtocolExtension($policy);
        }

        return new self(
            $this->transport,
            $this->observability,
            $this->customSources,
            $updated,
        );
    }

    public function withSources(SourcesInterface $sources): self
    {
        return new self(
            $this->transport,
            $this->observability,
            $sources,
            $this->extensions,
        );
    }

    public function runner(): RunnerInterface
    {
        return $this->runtime()->runner();
    }

    public function asyncRunner(): AsyncRunnerInterface
    {
        return $this->runtime()->asyncRunner();
    }

    public function document(): DocumentInterface
    {
        return $this->runtime()->document();
    }

    public function sources(): SourcesInterface
    {
        return $this->runtime()->sources();
    }

    private function runtime(): ArazzoRuntime
    {
        return $this->runtime ??= new ArazzoRuntime(
            $this->transport,
            $this->observability,
            $this->customSources,
            $this->extensions,
        );
    }
}
