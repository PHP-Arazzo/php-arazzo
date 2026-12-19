<?php

declare(strict_types=1);

namespace Alama\Arazzo\Contracts\Discovery;

/**
 * Tracks the active PHP namespace and `use` import table while scanning a file,
 * resolving attribute names and concrete class names to canonical FQCNs.
 *
 * @internal stays out of the advertised contract; not part of the public API surface
 */
final class PluginImportMap
{
    private string $namespace = '';

    /** @var array<string, string> lowercase alias => canonical FQN */
    private array $imports = [];

    public function reset(string $namespace): void
    {
        $this->namespace = trim($namespace, '\\');
        $this->imports = [];
    }

    public function addImport(string $fqn, ?string $alias = null): void
    {
        $clean = ltrim($fqn, '\\');
        if ($clean === '') {
            return;
        }

        $key = $alias ?? self::shortName($clean);
        if ($key !== '') {
            $this->imports[strtolower($key)] = $clean;
        }
    }

    public function isPluginAttribute(int $tokenId, string $raw): bool
    {
        $resolved = $this->resolveName($tokenId, $raw);
        $short = self::shortName($resolved);

        return preg_match('/^As[A-Z]/', $short) === 1;
    }

    /**
     * @return class-string
     */
    public function qualifyClass(string $className): string
    {
        $fqcn = $this->namespace !== '' ? $this->namespace.'\\'.$className : $className;

        /** @var class-string $fqcn */
        return $fqcn;
    }

    private function resolveName(int $tokenId, string $raw): string
    {
        if ($tokenId === T_NAME_FULLY_QUALIFIED) {
            return ltrim($raw, '\\');
        }

        if ($tokenId === T_NAME_RELATIVE) {
            $suffix = substr($raw, 10);

            return $this->namespace !== '' ? $this->namespace.'\\'.$suffix : $suffix;
        }

        $parts = explode('\\', $raw, 2);
        $head = strtolower($parts[0]);
        if (isset($this->imports[$head])) {
            return isset($parts[1]) ? $this->imports[$head].'\\'.$parts[1] : $this->imports[$head];
        }

        return $this->namespace !== '' ? $this->namespace.'\\'.$raw : $raw;
    }

    private static function shortName(string $fqn): string
    {
        $pos = strrpos($fqn, '\\');

        return $pos === false ? $fqn : substr($fqn, $pos + 1);
    }
}
