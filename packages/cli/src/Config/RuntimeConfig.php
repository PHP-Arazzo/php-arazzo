<?php

declare(strict_types=1);

namespace Alama\Arazzo\Cli\Config;

use Alama\Arazzo\Contracts\Policy\SourcePolicy;
use Alama\Arazzo\Protocol\Http\Policy\HttpPolicy;
use Alama\Arazzo\Runner\Policy\ExecutionPolicy;
use stdClass;

/**
 * Immutable runtime execution, HTTP, AsyncAPI, and per-source policy bundle
 * inside {@see CliConfig}.
 */
final readonly class RuntimeConfig
{
    private const string ASYNC_API_POLICY_CLASS = 'Alama\Arazzo\Protocol\AsyncApi\Policy\AsyncApiPolicy';

    public object $asyncApi;

    /**
     * @param  array<string, SourcePolicy>  $sources  Keyed by `sourceDescriptions[*].name`
     */
    public function __construct(
        public ExecutionPolicy $execution = new ExecutionPolicy(),
        public HttpPolicy $http = new HttpPolicy(),
        ?object $asyncApi = null,
        public array $sources = [],
    ) {
        $this->asyncApi = $asyncApi ?? self::defaultAsyncApiPolicy();
    }

    public static function default(): self
    {
        return new self();
    }

    public function withExecution(ExecutionPolicy $execution): self
    {
        return $this->with(execution: $execution);
    }

    public function withHttp(HttpPolicy $http): self
    {
        return $this->with(http: $http);
    }

    public function withAsyncApi(object $asyncApi): self
    {
        return $this->with(asyncApi: $asyncApi);
    }

    /**
     * @param  array<string, SourcePolicy>  $sources
     */
    public function withSources(array $sources): self
    {
        return $this->with(sources: $sources);
    }

    public function withSource(string $name, SourcePolicy $policy): self
    {
        $sources = $this->sources;
        $sources[$name] = $policy;

        return $this->with(sources: $sources);
    }

    /**
     * @param  array<string, SourcePolicy>|null  $sources
     */
    private function with(
        ?ExecutionPolicy $execution = null,
        ?HttpPolicy $http = null,
        ?object $asyncApi = null,
        ?array $sources = null,
    ): self {
        return new self(
            execution: $execution ?? $this->execution,
            http: $http ?? $this->http,
            asyncApi: $asyncApi ?? $this->asyncApi,
            sources: $sources ?? $this->sources,
        );
    }

    private static function defaultAsyncApiPolicy(): object
    {
        $className = self::ASYNC_API_POLICY_CLASS;
        if (class_exists($className)) {
            return $className::default();
        }

        return new stdClass();
    }
}
