<?php

declare(strict_types=1);

namespace Alama\Arazzo\Cli\Config;

use Alama\Arazzo\Cli\Exceptions\CliConfigException;
use Alama\Arazzo\Contracts\Policy\SourcePolicy;
use Alama\Arazzo\Contracts\Support\Exceptions\ArazzoException;
use Alama\Arazzo\Engine\Exceptions\InvalidRetryPolicyException;
use Alama\Arazzo\Runner\Exceptions\ExecutionError;
use Alama\Arazzo\Runner\Policy\ExecutionPolicy;
use Alama\Arazzo\Runtime\Policy\RetryPolicy;
use InvalidArgumentException;

/**
 * Applies `execution.*`, `retry.*`, `asyncapi.*`, and `sources.*` settings onto
 * {@see RuntimeConfig}.
 *
 * @internal
 */
final readonly class RuntimePolicyBinder
{
    public function __construct(
        private PolicyValueParser $parser = new PolicyValueParser(),
    ) {}

    public function apply(RuntimeConfig $config, string $path, mixed $value): RuntimeConfig
    {
        $parts = explode('.', $path, 2);
        $section = $parts[0];
        $field = $parts[1] ?? '';

        return match ($section) {
            'execution' => $config->withExecution($this->applyExecution($config->execution, $field, $value, $path)),
            'retry' => $config->withExecution($this->applyRetry($config->execution, $field, $value, $path)),
            'asyncapi' => $config->withAsyncApi($this->applyAsyncApi($config->asyncApi, $field, $value, $path)),
            'sources' => $this->applySourceField($config, $field, $value, $path),
            default => throw CliConfigException::unknownPolicyPath($path),
        };
    }

    private function applyExecution(ExecutionPolicy $policy, string $field, mixed $value, string $path): ExecutionPolicy
    {
        try {
            return match ($field) {
                'maxSteps' => $policy->withMaxSteps($this->parser->parseInt($value, $path, 1)),
                'maxWorkflowDepth' => $policy->withMaxWorkflowDepth($this->parser->parseInt($value, $path, 1)),
                'executionTimeout' => $policy->withExecutionTimeout($this->parser->parseNullableFloat($value, $path, true)),
                'preflight' => $policy->withPreflight($this->parser->parseBool($value, $path)),
                'stateTtlSeconds' => $policy->withStateTtlSeconds($this->parser->parseInt($value, $path, 1)),
                'noDeps' => $policy->withNoDeps($this->parser->parseBool($value, $path)),
                default => throw CliConfigException::unknownPolicyPath($path),
            };
        } catch (ExecutionError $e) {
            throw CliConfigException::invalidValue($path, $e->getMessage());
        }
    }

    private function applyRetry(ExecutionPolicy $execution, string $field, mixed $value, string $path): ExecutionPolicy
    {
        $retry = $execution->retryPolicy ?? RetryPolicy::default();

        try {
            $updated = match ($field) {
                'maxAttempts', 'maxRetries' => $retry->withMaxAttempts($this->parser->parseInt($value, $path, 1)),
                'backoffMultiplier' => $retry->withBackoffMultiplier($this->parser->parseFloat($value, $path, true)),
                default => throw CliConfigException::unknownPolicyPath($path),
            };
        } catch (InvalidRetryPolicyException $e) {
            throw CliConfigException::invalidValue($path, $e->getMessage());
        }

        return $execution->withRetryPolicy($updated);
    }

    private function applyAsyncApi(object $policy, string $field, mixed $value, string $path): object
    {
        [$method, $parsed] = match ($field) {
            'defaultReceiveTimeoutMs', 'receiveTimeoutMs' => [
                'withDefaultReceiveTimeoutMs',
                $this->parser->parseInt($value, $path, 1),
            ],
            'allowBlockingReceive', 'allowBlocking' => [
                'withAllowBlockingReceive',
                $this->parser->parseBool($value, $path),
            ],
            default => throw CliConfigException::unknownPolicyPath($path),
        };

        if (!method_exists($policy, $method)) {
            return $policy;
        }

        try {
            $updated = $policy->{$method}($parsed);
        } catch (ArazzoException|InvalidArgumentException $e) {
            throw CliConfigException::invalidValue($path, $e->getMessage());
        }

        return is_object($updated) ? $updated : $policy;
    }

    private function applySourceField(RuntimeConfig $config, string $field, mixed $value, string $path): RuntimeConfig
    {
        $parts = explode('.', $field, 2);
        $sourceName = $parts[0];
        $subPath = $parts[1] ?? '';

        if ($sourceName === '' || $subPath === '') {
            throw CliConfigException::unknownPolicyPath($path);
        }

        $source = $config->sources[$sourceName] ?? SourcePolicy::default();

        if (str_starts_with($subPath, 'headers.')) {
            $header = substr($subPath, strlen('headers.'));
            if ($header === '') {
                throw CliConfigException::unknownPolicyPath($path);
            }

            return $config->withSource($sourceName, $source->withHeader($header, $this->parser->parseString($value, $path)));
        }

        $updated = match ($subPath) {
            'server' => $source->withServer($this->parseNullableString($value, $path)),
            'timeout', 'timeoutSeconds' => $source->withTimeoutSeconds($this->parser->parseNullableFloat($value, $path, true)),
            'strictValidation' => $source->withStrictValidation($this->parseNullableBool($value, $path)),
            default => throw CliConfigException::unknownPolicyPath($path),
        };

        return $config->withSource($sourceName, $updated);
    }

    private function parseNullableString(mixed $value, string $path): ?string
    {
        if ($value === null || (is_string($value) && strtolower(trim($value)) === 'null')) {
            return null;
        }

        return $this->parser->parseString($value, $path);
    }

    private function parseNullableBool(mixed $value, string $path): ?bool
    {
        if ($value === null || (is_string($value) && strtolower(trim($value)) === 'null')) {
            return null;
        }

        return $this->parser->parseBool($value, $path);
    }
}
