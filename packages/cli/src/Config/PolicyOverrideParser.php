<?php

declare(strict_types=1);

namespace Alama\Arazzo\Cli\Config;

use Alama\Arazzo\Cli\Exceptions\CliConfigException;

/**
 * Parses CLI `--policy key=value` specs, maps `ARAZZO_POLICY_*` environment
 * variables to canonical dot-paths, and orders coupled HTTP transfer timeout pairs.
 *
 * @internal
 */
final readonly class PolicyOverrideParser
{
    /**
     * @param  list<string>  $specs
     * @return list<array{0: string, 1: string}>
     */
    public function parseSpecs(array $specs): array
    {
        $pairs = [];
        foreach ($specs as $spec) {
            $pos = strpos($spec, '=');
            if ($pos === false) {
                throw CliConfigException::invalidPolicySyntax($spec);
            }

            $path = trim(substr($spec, 0, $pos));
            $value = substr($spec, $pos + 1);

            if ($path === '' || !str_contains($path, '.')) {
                throw CliConfigException::invalidPolicySyntax($spec);
            }

            $pairs[] = [$path, $value];
        }

        return $pairs;
    }

    /**
     * @param  list<string>  $knownPaths
     * @return list<array{0: string, 1: string}>
     */
    public function collectEnvPairs(array $knownPaths): array
    {
        $lookup = [];
        foreach ($knownPaths as $path) {
            $lookup[strtolower(str_replace(['.', '_'], '', $path))] = $path;
        }

        $pairs = [];
        foreach (array_merge(getenv(), $_ENV) as $key => $value) {
            if (!is_string($key) || !str_starts_with($key, 'ARAZZO_POLICY_') || !is_string($value)) {
                continue;
            }

            $normalized = strtolower(str_replace('_', '', substr($key, strlen('ARAZZO_POLICY_'))));
            $canonicalPath = $lookup[$normalized] ?? null;

            if ($canonicalPath === null) {
                throw CliConfigException::unknownPolicyPath($key);
            }

            $pairs[] = [$canonicalPath, $value];
        }

        return $pairs;
    }

    /**
     * @param  list<array{0: string, 1: mixed}>  $pairs
     * @return list<array{0: string, 1: mixed}>
     */
    public function orderHttpTransferPairs(float $currentConnect, array $pairs): array
    {
        $timeoutPair = $this->lastMatchingPair($pairs, ['http.transfer.timeout', 'http.transfer.totalTimeout']);
        $connectPair = $this->lastMatchingPair($pairs, ['http.transfer.connectTimeout']);

        if ($timeoutPair === null || $connectPair === null || !is_numeric($timeoutPair[1])) {
            return $pairs;
        }

        $timeoutFirst = (float) $timeoutPair[1] >= $currentConnect;
        $others = array_values(array_filter(
            $pairs,
            static fn (array $pair): bool => !in_array($pair[0], ['http.transfer.timeout', 'http.transfer.totalTimeout', 'http.transfer.connectTimeout'], true),
        ));
        $coupled = $timeoutFirst ? [$timeoutPair, $connectPair] : [$connectPair, $timeoutPair];

        return [...$others, ...$coupled];
    }

    /**
     * @param  list<array{0: string, 1: mixed}>  $pairs
     * @param  list<string>  $targets
     * @return array{0: string, 1: mixed}|null
     */
    private function lastMatchingPair(array $pairs, array $targets): ?array
    {
        $found = null;
        foreach ($pairs as $pair) {
            if (in_array($pair[0], $targets, true)) {
                $found = $pair;
            }
        }

        return $found;
    }
}
