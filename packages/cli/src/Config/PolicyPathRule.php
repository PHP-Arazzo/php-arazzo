<?php

declare(strict_types=1);

namespace Alama\Arazzo\Cli\Config;

/**
 * Strategy contract for resolving and mutating dot-paths on {@see CliConfig}.
 *
 * @internal
 */
interface PolicyPathRule
{
    /**
     * Applies `$path = $value` onto `$config`, or returns `null` if this rule
     * does not claim `$path`.
     */
    public function apply(CliConfig $config, string $path, mixed $value): ?CliConfig;

    public function isListPath(string $path): bool;

    /**
     * Canonical dot-paths exposed for `ARAZZO_POLICY_*` environment binding.
     *
     * @return list<string>
     */
    public function knownPaths(): array;
}
