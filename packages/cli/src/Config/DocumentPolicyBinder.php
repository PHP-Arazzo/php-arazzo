<?php

declare(strict_types=1);

namespace Alama\Arazzo\Cli\Config;

use Alama\Arazzo\Cli\Exceptions\CliConfigException;
use Alama\Arazzo\Contracts\Validation\Severity;
use Alama\Arazzo\Contracts\Validation\ValidatorPolicy;
use Alama\Arazzo\Sources\Exceptions\InvalidFetchPolicyException;
use Alama\Arazzo\Sources\Policy\FetchPolicy;

/**
 * Applies `validation.*`, `decode.*`, `yaml.*`, and `fetch.*` settings onto
 * {@see DocumentConfig}.
 *
 * @internal
 */
final readonly class DocumentPolicyBinder
{
    public function __construct(
        private PolicyValueParser $parser = new PolicyValueParser(),
    ) {}

    public function apply(DocumentConfig $config, string $path, mixed $value): DocumentConfig
    {
        $parts = explode('.', $path, 2);
        $section = $parts[0];
        $field = $parts[1] ?? '';

        return match ($section) {
            'validation', 'validator' => $config->withValidation($this->applyValidation($config->validation, $field, $value, $path)),
            'decode' => $config->withDecode($this->applyDecode($config->decode, $field, $value, $path)),
            'yaml' => $config->withYaml($this->applyYaml($config->yaml, $field, $value, $path)),
            'fetch' => $config->withFetch($this->applyFetch($config->fetch, $field, $value, $path)),
            default => throw CliConfigException::unknownPolicyPath($path),
        };
    }

    private function applyValidation(ValidatorPolicy $policy, string $field, mixed $value, string $path): ValidatorPolicy
    {
        if (str_starts_with($field, 'severity.')) {
            $ruleCode = substr($field, strlen('severity.'));
            if ($ruleCode === '') {
                throw CliConfigException::unknownPolicyPath($path);
            }

            return $policy->withSeverity($ruleCode, $this->parseSeverity($value, $path));
        }

        return match ($field) {
            'strict' => $policy->withStrict($this->parser->parseBool($value, $path)),
            'conformance' => $policy->withConformance($this->parser->parseBool($value, $path)),
            'disabled' => $policy->withDisabled(...$this->parser->parseStringList($value, $path)),
            'enabled' => $policy->withEnabled(...$this->parser->parseStringList($value, $path)),
            default => throw CliConfigException::unknownPolicyPath($path),
        };
    }

    private function parseSeverity(mixed $value, string $path): Severity
    {
        $raw = strtolower(trim($this->parser->parseString($value, $path)));

        return match ($raw) {
            'warn', 'warning' => Severity::Warning,
            'err', 'error' => Severity::Error,
            default => throw CliConfigException::invalidValue($path, "expected 'warn', 'warning', 'err', or 'error'"),
        };
    }

    private function applyDecode(object $policy, string $field, mixed $value, string $path): object
    {
        $method = match ($field) {
            'maxBytes' => 'withMaxBytes',
            'maxDepth' => 'withMaxDepth',
            'maxNodes' => 'withMaxNodes',
            default => throw CliConfigException::unknownPolicyPath($path),
        };

        $parsed = $this->parser->parseInt($value, $path, 1);

        return $this->invokeWither($policy, $method, $parsed);
    }

    private function applyYaml(object $policy, string $field, mixed $value, string $path): object
    {
        [$method, $parsed] = match ($field) {
            'maxAliases' => ['withMaxAliases', $this->parser->parseInt($value, $path, 0)],
            'allowCustomTags' => ['withAllowCustomTags', $this->parser->parseBool($value, $path)],
            'allowObjectDeserialization' => ['withAllowObjectDeserialization', $this->parser->parseBool($value, $path)],
            default => throw CliConfigException::unknownPolicyPath($path),
        };

        return $this->invokeWither($policy, $method, $parsed);
    }

    private function invokeWither(object $policy, string $method, mixed $value): object
    {
        if (!method_exists($policy, $method)) {
            return $policy;
        }

        $updated = $policy->{$method}($value);

        return is_object($updated) ? $updated : $policy;
    }

    private function applyFetch(FetchPolicy $policy, string $field, mixed $value, string $path): FetchPolicy
    {
        try {
            return match ($field) {
                'maxBytes' => $policy->withMaxBytes($this->parser->parseInt($value, $path, 1)),
                'timeoutSeconds', 'timeout' => $policy->withTimeout($this->parser->parseFloat($value, $path, true)),
                'connectTimeout' => $policy->withConnectTimeout($this->parser->parseFloat($value, $path, true)),
                'maxRedirects' => $policy->withMaxRedirects($this->parser->parseInt($value, $path, 0)),
                'blockPrivateNetworks' => $policy->withBlockPrivateNetworks($this->parser->parseBool($value, $path)),
                'allowAbsolute', 'allowAbsoluteLocalPaths' => $policy->withAllowAbsoluteLocalPaths($this->parser->parseBool($value, $path)),
                'allowedBaseDirs' => $policy->withAllowedBaseDirs($this->parser->parseStringList($value, $path)),
                'allowedSchemes' => $policy->withAllowedSchemes($this->parser->parseStringList($value, $path)),
                'allowedHosts' => $policy->withAllowedHosts($this->parser->parseStringList($value, $path)),
                'deniedHosts' => $policy->withDeniedHosts($this->parser->parseStringList($value, $path)),
                'strictReachability' => $policy->withStrictReachability($this->parser->parseBool($value, $path)),
                default => throw CliConfigException::unknownPolicyPath($path),
            };
        } catch (InvalidFetchPolicyException $e) {
            throw CliConfigException::invalidValue($path, $e->getMessage());
        }
    }
}
