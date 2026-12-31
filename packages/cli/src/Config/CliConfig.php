<?php

declare(strict_types=1);

namespace Alama\Arazzo\Cli\Config;

use Alama\Arazzo\Cli\Enum\CliProfile;

/**
 * Unified immutable CLI policy configuration root uniting document, runtime,
 * and optional protocol policy settings (ADR-023).
 */
final readonly class CliConfig
{
    public function __construct(
        public DocumentConfig $document = new DocumentConfig(),
        public RuntimeConfig $runtime = new RuntimeConfig(),
        public ProtocolConfig $protocol = new ProtocolConfig(),
        public ?CliProfile $profile = null,
        public bool $noPhpConfig = false,
    ) {}

    public static function default(): self
    {
        return new self();
    }

    public static function forProfile(?CliProfile $profile): self
    {
        return CliProfilePreset::build($profile);
    }

    public function withDocument(DocumentConfig $document): self
    {
        return $this->with(document: $document);
    }

    public function withRuntime(RuntimeConfig $runtime): self
    {
        return $this->with(runtime: $runtime);
    }

    public function withProtocol(ProtocolConfig $protocol): self
    {
        return $this->with(protocol: $protocol);
    }

    public function withProfile(?CliProfile $profile): self
    {
        return $this->with(profile: $profile);
    }

    public function withNoPhpConfig(bool $noPhpConfig = true): self
    {
        return $this->with(noPhpConfig: $noPhpConfig);
    }

    private function with(
        ?DocumentConfig $document = null,
        ?RuntimeConfig $runtime = null,
        ?ProtocolConfig $protocol = null,
        CliProfile|false|null $profile = false,
        ?bool $noPhpConfig = null,
    ): self {
        return new self(
            document: $document ?? $this->document,
            runtime: $runtime ?? $this->runtime,
            protocol: $protocol ?? $this->protocol,
            profile: $profile === false ? $this->profile : $profile,
            noPhpConfig: $noPhpConfig ?? $this->noPhpConfig,
        );
    }
}
