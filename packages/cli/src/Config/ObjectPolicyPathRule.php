<?php

declare(strict_types=1);

namespace Alama\Arazzo\Cli\Config;

use Alama\Arazzo\Cli\Exceptions\CliConfigException;
use stdClass;

/**
 * Reflects scalar/list `with<Field>` mutators directly off registered
 * {@see CliConfigNodeRouter} policy value objects (no static field tables).
 *
 * @internal
 */
final readonly class ObjectPolicyPathRule implements PolicyPathRule
{
    public function __construct(
        private CliConfigNodeRouter $router = new CliConfigNodeRouter(),
        private PolicyObjectBinder $objectBinder = new PolicyObjectBinder(),
    ) {}

    public function apply(CliConfig $config, string $path, mixed $value): ?CliConfig
    {
        $parsed = $this->splitPrefixAndField($path);
        if ($parsed === null) {
            return null;
        }

        [$prefix, $field] = $parsed;
        $target = $this->router->get($config, $prefix);
        if ($target === null) {
            return null;
        }

        if ($target instanceof stdClass) {
            return null;
        }

        $method = 'with'.ucfirst($field);
        if (!$this->objectBinder->supportsWither($target, $method)) {
            throw CliConfigException::unknownPolicyPath($path);
        }

        $updated = $this->objectBinder->apply($target, $method, $value, $path);

        return $this->router->set($config, $prefix, $updated);
    }

    public function isListPath(string $path): bool
    {
        $parsed = $this->splitPrefixAndField($path);
        if ($parsed === null) {
            return false;
        }

        [$prefix, $field] = $parsed;
        $target = $this->router->get(CliConfig::default(), $prefix);

        return $target !== null && $this->objectBinder->isListWither($target, 'with'.ucfirst($field));
    }

    public function knownPaths(): array
    {
        $default = CliConfig::default();
        $paths = [];

        foreach (CliConfigNodeRouter::PREFIXES as $prefix) {
            $target = $this->router->get($default, $prefix);
            if ($target === null || $target instanceof stdClass) {
                continue;
            }
            foreach ($this->objectBinder->scalarFields($target) as $field) {
                $paths[] = $prefix.'.'.$field;
            }
        }

        return $paths;
    }

    /**
     * @return array{0: string, 1: string}|null
     */
    private function splitPrefixAndField(string $path): ?array
    {
        $split = strrpos($path, '.');
        if ($split === false) {
            return null;
        }

        $prefix = substr($path, 0, $split);
        if (!in_array($prefix, CliConfigNodeRouter::PREFIXES, true)) {
            return null;
        }

        return [$prefix, substr($path, $split + 1)];
    }
}
