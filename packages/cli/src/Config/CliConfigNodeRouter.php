<?php

declare(strict_types=1);

namespace Alama\Arazzo\Cli\Config;

use Alama\Arazzo\Cli\Exceptions\CliConfigException;
use Alama\Arazzo\Contracts\Validation\ValidatorPolicy;
use Alama\Arazzo\Protocol\Http\Policy\HttpPolicy;
use Alama\Arazzo\Protocol\Http\Policy\IdempotencyPolicy;
use Alama\Arazzo\Protocol\Http\Policy\NetworkPolicy;
use Alama\Arazzo\Protocol\Http\Policy\RateLimitPolicy;
use Alama\Arazzo\Protocol\Http\Policy\RedirectPolicy;
use Alama\Arazzo\Protocol\Http\Policy\TransferPolicy;
use Alama\Arazzo\Runner\Policy\ExecutionPolicy;
use Alama\Arazzo\Runtime\Policy\RetryPolicy;
use Alama\Arazzo\Sources\Policy\FetchPolicy;

/**
 * Resolves and updates nested immutable policy value objects inside {@see CliConfig}
 * by dot-prefix (keeping typed assertions isolated from binder routing).
 *
 * @internal
 */
final readonly class CliConfigNodeRouter
{
    /** @var list<string> */
    public const array PREFIXES = [
        'validation',
        'decode',
        'yaml',
        'fetch',
        'execution',
        'retry',
        'asyncapi',
        'http',
        'http.network',
        'http.transfer',
        'http.redirect',
        'http.rateLimit',
        'http.idempotency',
    ];

    public function get(CliConfig $config, string $prefix): ?object
    {
        if (str_starts_with($prefix, 'http')) {
            return $this->getHttpTarget($config->runtime->http, $prefix);
        }

        return match ($prefix) {
            'validation' => $config->document->validation,
            'decode' => $config->document->decode,
            'yaml' => $config->document->yaml,
            'fetch' => $config->document->fetch,
            'execution' => $config->runtime->execution,
            'retry' => $config->runtime->execution->retryPolicy ?? RetryPolicy::default(),
            'asyncapi' => $config->runtime->asyncApi,
            default => null,
        };
    }

    public function set(CliConfig $config, string $prefix, object $updated): CliConfig
    {
        if (str_starts_with($prefix, 'http')) {
            return $config->withRuntime(
                $config->runtime->withHttp($this->setHttpTarget($config->runtime->http, $prefix, $updated)),
            );
        }

        if (in_array($prefix, ['validation', 'decode', 'yaml', 'fetch'], true)) {
            return $this->setDocumentTarget($config, $prefix, $updated);
        }

        return $this->setRuntimeTarget($config, $prefix, $updated);
    }

    private function getHttpTarget(HttpPolicy $http, string $prefix): ?object
    {
        return match ($prefix) {
            'http' => $http,
            'http.network' => $http->safety->network,
            'http.transfer' => $http->safety->transfer,
            'http.redirect' => $http->safety->redirects,
            'http.rateLimit' => $http->rateLimit,
            'http.idempotency' => $http->idempotency,
            default => null,
        };
    }

    private function setDocumentTarget(CliConfig $config, string $prefix, object $updated): CliConfig
    {
        $doc = $config->document;

        return match ($prefix) {
            'validation' => $config->withDocument($doc->withValidation($this->expectType($updated, ValidatorPolicy::class))),
            'decode' => $config->withDocument($doc->withDecode($updated)),
            'yaml' => $config->withDocument($doc->withYaml($updated)),
            'fetch' => $config->withDocument($doc->withFetch($this->expectType($updated, FetchPolicy::class))),
            default => throw CliConfigException::unknownPolicyPath($prefix),
        };
    }

    private function setRuntimeTarget(CliConfig $config, string $prefix, object $updated): CliConfig
    {
        $run = $config->runtime;

        return match ($prefix) {
            'execution' => $config->withRuntime($run->withExecution($this->expectType($updated, ExecutionPolicy::class))),
            'retry' => $config->withRuntime($run->withExecution(
                $run->execution->withRetryPolicy($this->expectType($updated, RetryPolicy::class)),
            )),
            'asyncapi' => $config->withRuntime($run->withAsyncApi($updated)),
            default => throw CliConfigException::unknownPolicyPath($prefix),
        };
    }

    private function setHttpTarget(HttpPolicy $http, string $prefix, object $updated): HttpPolicy
    {
        $safety = $http->safety;

        return match ($prefix) {
            'http' => $this->expectType($updated, HttpPolicy::class),
            'http.network' => $http->withSafety($safety->withNetwork($this->expectType($updated, NetworkPolicy::class))),
            'http.transfer' => $http->withSafety($safety->withTransfer($this->expectType($updated, TransferPolicy::class))),
            'http.redirect' => $http->withSafety($safety->withRedirects($this->expectType($updated, RedirectPolicy::class))),
            'http.rateLimit' => $http->withRateLimit($this->expectType($updated, RateLimitPolicy::class)),
            'http.idempotency' => $http->withIdempotency($this->expectType($updated, IdempotencyPolicy::class)),
            default => throw CliConfigException::unknownPolicyPath($prefix),
        };
    }

    /**
     * @template T of object
     *
     * @param  class-string<T>  $className
     * @return T
     */
    private function expectType(object $instance, string $className): object
    {
        assert($instance instanceof $className);

        return $instance;
    }
}
