<?php

declare(strict_types=1);

namespace Alama\Arazzo\Cli\Config;

use Alama\Arazzo\Cli\Exceptions\CliConfigException;
use Alama\Arazzo\Contracts\Policy\Credential;
use Alama\Arazzo\Contracts\Policy\SourcePolicy;

/**
 * Maps declarative `sources.<name>` configuration sections into immutable
 * {@see SourcePolicy} value objects.
 *
 * @internal
 */
final readonly class SourceConfigMapper
{
    public function __construct(
        private PolicyValueParser $parser = new PolicyValueParser(),
    ) {}

    /**
     * @param  array<array-key, mixed>  $sourcesData
     * @param  array<string, SourcePolicy>  $existing
     * @return array<string, SourcePolicy>
     */
    public function mapAll(array $sourcesData, array $existing = []): array
    {
        $result = $existing;
        foreach ($sourcesData as $name => $raw) {
            if (!is_string($name) || trim($name) === '') {
                throw CliConfigException::invalidValue('sources', 'source name keys must be non-empty strings');
            }
            if (!is_array($raw)) {
                throw CliConfigException::invalidValue("sources.{$name}", 'must be an object/associative array');
            }

            $result[$name] = $this->mapSource($name, $raw, $result[$name] ?? SourcePolicy::default());
        }

        return $result;
    }

    /**
     * @param  array<array-key, mixed>  $data
     */
    private function mapSource(string $name, array $data, SourcePolicy $policy): SourcePolicy
    {
        $prefix = "sources.{$name}";
        foreach ($data as $key => $value) {
            $path = "{$prefix}.{$key}";
            $policy = match ((string) $key) {
                'server' => $policy->withServer($value === null ? null : $this->parser->parseString($value, $path)),
                'serverVariables' => $policy->withServerVariables($this->parseStringMap($value, $path)),
                'headers' => $policy->withHeaders($this->parseStringMap($value, $path)),
                'timeout', 'timeoutSeconds' => $policy->withTimeoutSeconds($this->parser->parseNullableFloat($value, $path, true)),
                'strictValidation' => $policy->withStrictValidation($value === null ? null : $this->parser->parseBool($value, $path)),
                'credentials' => $this->applyCredentials($policy, $value, $path),
                'extensions' => $this->applyExtensions($policy, $value, $path),
                default => throw CliConfigException::unknownPolicyPath($path),
            };
        }

        return $policy;
    }

    private function applyCredentials(SourcePolicy $policy, mixed $credentials, string $path): SourcePolicy
    {
        if (!is_array($credentials)) {
            throw CliConfigException::invalidValue($path, 'expected a map of scheme name to credential');
        }

        foreach ($credentials as $scheme => $spec) {
            if (!is_string($scheme) || trim($scheme) === '' || !is_array($spec)) {
                throw CliConfigException::invalidValue($path, 'each credential entry must be keyed by scheme name');
            }

            $policy = $policy->withCredential($scheme, $this->buildCredential($spec, "{$path}.{$scheme}"));
        }

        return $policy;
    }

    /**
     * @param  array<array-key, mixed>  $spec
     */
    private function buildCredential(array $spec, string $path): Credential
    {
        $type = strtolower(trim($this->parser->parseString($spec['type'] ?? null, "{$path}.type")));

        return match ($type) {
            'apikey' => Credential::apiKey($this->requireString($spec, ['value', 'apiKey', 'key'], $path)),
            'bearer' => Credential::bearer($this->requireString($spec, ['token', 'value'], $path)),
            'basic' => Credential::basic(
                $this->requireString($spec, ['username'], $path),
                $this->requireString($spec, ['password'], $path),
            ),
            'oauth2' => Credential::oauth2(
                $this->requireString($spec, ['accessToken', 'token', 'value'], $path),
                isset($spec['tokenType']) ? $this->parser->parseString($spec['tokenType'], "{$path}.tokenType") : 'Bearer',
            ),
            default => throw CliConfigException::invalidValue("{$path}.type", "unsupported credential type '{$type}'"),
        };
    }

    /**
     * @param  array<array-key, mixed>  $spec
     * @param  list<string>  $candidates
     */
    private function requireString(array $spec, array $candidates, string $path): string
    {
        foreach ($candidates as $key) {
            if (array_key_exists($key, $spec) && is_string($spec[$key])) {
                return $spec[$key];
            }
        }

        throw CliConfigException::invalidValue($path, sprintf('missing string field (%s)', implode('|', $candidates)));
    }

    private function applyExtensions(SourcePolicy $policy, mixed $extensions, string $path): SourcePolicy
    {
        if (!is_array($extensions)) {
            throw CliConfigException::invalidValue($path, 'expected an associative array');
        }

        foreach ($extensions as $key => $value) {
            if (!is_string($key) || $key === '') {
                throw CliConfigException::invalidValue($path, 'extension keys must be non-empty strings');
            }
            $policy = $policy->withExtension($key, $value);
        }

        return $policy;
    }

    /**
     * @return array<string, string>
     */
    private function parseStringMap(mixed $value, string $path): array
    {
        if (!is_array($value)) {
            throw CliConfigException::invalidValue($path, 'expected a string key/value map');
        }

        $map = [];
        foreach ($value as $k => $v) {
            if (!is_string($k) || !is_string($v)) {
                throw CliConfigException::invalidValue($path, 'expected string keys and string values');
            }
            $map[$k] = $v;
        }

        return $map;
    }
}
