<?php

declare(strict_types=1);

namespace Alama\Arazzo\Cli\Config;

use Alama\Arazzo\Cli\Exceptions\CliConfigException;

/**
 * Open/closed dot-path and `ARAZZO_POLICY_*` dispatcher over composable
 * {@see PolicyPathRule} handlers.
 *
 * @internal
 */
final readonly class PolicyPathBinder
{
    /** @var list<PolicyPathRule> */
    private array $rules;

    /**
     * @param  list<PolicyPathRule>  $rules
     */
    public function __construct(
        private PolicyOverrideParser $overrideParser = new PolicyOverrideParser(),
        array $rules = [],
    ) {
        $this->rules = $rules !== [] ? $rules : [
            new SpecialPolicyPathRule(),
            new ObjectPolicyPathRule(),
            new OptionalProtocolPathRule(),
        ];
    }

    /**
     * @param  list<string>  $specs
     */
    public function applyOverrides(CliConfig $config, array $specs): CliConfig
    {
        return $this->applyBatch($config, $this->overrideParser->parseSpecs($specs));
    }

    public function applyEnvOverrides(CliConfig $config): CliConfig
    {
        return $this->applyBatch($config, $this->overrideParser->collectEnvPairs($this->allKnownPaths()));
    }

    /**
     * Applies a batch of `[path, value]` pairs, ordering coupled HTTP transfer
     * timeout keys so valid `(connectTimeout, totalTimeout)` pairs never trip an
     * intermediate invariant check regardless of input order.
     *
     * @param  list<array{0: string, 1: mixed}>  $pairs
     */
    public function applyBatch(CliConfig $config, array $pairs): CliConfig
    {
        $ordered = $this->overrideParser->orderTransferPairs(
            $config->runtime->http->safety->transfer->connectTimeout,
            $pairs,
        );

        foreach ($ordered as [$path, $value]) {
            $config = $this->apply($config, $path, $value);
        }

        return $config;
    }

    public function isListPath(string $path): bool
    {
        $normalized = $this->normalizePrefix($path);
        foreach ($this->rules as $rule) {
            if ($rule->isListPath($normalized)) {
                return true;
            }
        }

        return false;
    }

    public function apply(CliConfig $config, string $path, mixed $value): CliConfig
    {
        $normalized = $this->normalizePrefix($path);
        foreach ($this->rules as $rule) {
            $updated = $rule->apply($config, $normalized, $value);
            if ($updated !== null) {
                return $updated;
            }
        }

        throw CliConfigException::unknownPolicyPath($path);
    }

    private function normalizePrefix(string $path): string
    {
        return str_starts_with($path, 'validator.') ? 'validation.'.substr($path, 10) : $path;
    }

    /**
     * @return list<string>
     */
    private function allKnownPaths(): array
    {
        $paths = [];
        foreach ($this->rules as $rule) {
            $paths = [...$paths, ...$rule->knownPaths()];
        }

        return $paths;
    }
}
