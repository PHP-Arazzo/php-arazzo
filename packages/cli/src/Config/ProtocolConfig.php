<?php

declare(strict_types=1);

namespace Alama\Arazzo\Cli\Config;

/**
 * Immutable optional protocol override bag (`soap`, `rpc`, `mqtt`, etc.)
 * applied dynamically via `class_exists(...)` when optional protocol packages
 * are installed.
 */
final readonly class ProtocolConfig
{
    /**
     * @param  array<string, array<string, mixed>>  $overrides
     */
    public function __construct(
        public array $overrides = [],
    ) {}

    public static function default(): self
    {
        return new self();
    }

    public function withOverride(string $protocol, string $key, mixed $value): self
    {
        $overrides = $this->overrides;
        $section = $overrides[$protocol] ?? [];
        $section[$key] = $value;
        $overrides[$protocol] = $section;

        return new self($overrides);
    }

    /**
     * @param  array<string, mixed>  $settings
     */
    public function withProtocol(string $protocol, array $settings): self
    {
        $overrides = $this->overrides;
        $existing = $overrides[$protocol] ?? [];
        $overrides[$protocol] = [...$existing, ...$settings];

        return new self($overrides);
    }

    /**
     * @return array<string, mixed>
     */
    public function forProtocol(string $protocol): array
    {
        return $this->overrides[$protocol] ?? [];
    }

    public function hasOverrides(): bool
    {
        return $this->overrides !== [];
    }
}
