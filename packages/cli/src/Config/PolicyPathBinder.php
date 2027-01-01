<?php

declare(strict_types=1);

namespace Alama\Arazzo\Cli\Config;

use Alama\Arazzo\Cli\Exceptions\CliConfigException;
use Alama\Arazzo\Contracts\Policy\SourcePolicy;
use Alama\Arazzo\Protocol\Http\Exceptions\InvalidHttpPolicyException;
use stdClass;

/**
 * Unified dot-path & `ARAZZO_POLICY_*` binder over {@see CliConfig}.
 *
 * Delegates standard scalar/list mutations generically through
 * {@see PolicyObjectBinder}, eliminating per-policy binder classes.
 *
 * @internal
 */
final readonly class PolicyPathBinder
{
    /** @var array<string, string> */
    private const array FIELD_ALIASES = [
        'fetch.timeoutSeconds' => 'timeout',
        'fetch.allowAbsolute' => 'allowAbsoluteLocalPaths',
        'retry.maxRetries' => 'maxAttempts',
        'http.transfer.timeout' => 'totalTimeout',
        'http.rateLimit.maxConcurrency' => 'maxConcurrent',
        'asyncapi.receiveTimeoutMs' => 'defaultReceiveTimeoutMs',
        'asyncapi.allowBlocking' => 'allowBlockingReceive',
    ];

    /** @var array<string, array{min?: int, max?: int, positive?: bool}> */
    private const array FIELD_BOUNDS = [
        'decode.maxBytes' => ['min' => 1],
        'decode.maxDepth' => ['min' => 1],
        'decode.maxNodes' => ['min' => 1],
        'yaml.maxAliases' => ['min' => 0],
        'execution.maxSteps' => ['min' => 1],
        'execution.maxWorkflowDepth' => ['min' => 1],
        'execution.stateTtlSeconds' => ['min' => 1],
        'execution.executionTimeout' => ['positive' => true],
        'fetch.maxBytes' => ['min' => 1],
        'fetch.timeout' => ['positive' => true],
        'fetch.connectTimeout' => ['positive' => true],
        'fetch.maxRedirects' => ['min' => 0],
        'retry.maxAttempts' => ['min' => 1],
        'retry.backoffMultiplier' => ['positive' => true],
        'http.transfer.maxResponseBytes' => ['min' => 1],
        'http.transfer.connectTimeout' => ['positive' => true],
        'http.transfer.totalTimeout' => ['positive' => true],
        'http.redirect.maxRedirects' => ['min' => 0],
        'http.rateLimit.maxConcurrent' => ['min' => 1],
        'asyncapi.defaultReceiveTimeoutMs' => ['min' => 1],
        'sources.*.timeoutSeconds' => ['positive' => true],
    ];

    /** @var array<string, array{type: string, min?: int}> Fallback spec when optional decode/yaml/asyncapi packages are absent */
    private const array FALLBACK_FIELDS = [
        'decode.maxBytes' => ['type' => 'int', 'min' => 1],
        'decode.maxDepth' => ['type' => 'int', 'min' => 1],
        'decode.maxNodes' => ['type' => 'int', 'min' => 1],
        'yaml.maxAliases' => ['type' => 'int', 'min' => 0],
        'yaml.allowCustomTags' => ['type' => 'bool'],
        'yaml.allowObjectDeserialization' => ['type' => 'bool'],
        'asyncapi.defaultReceiveTimeoutMs' => ['type' => 'int', 'min' => 1],
        'asyncapi.allowBlockingReceive' => ['type' => 'bool'],
    ];

    public function __construct(
        private PolicyValueParser $parser = new PolicyValueParser(),
        private PolicyObjectBinder $objectBinder = new PolicyObjectBinder(),
        private CliConfigNodeRouter $router = new CliConfigNodeRouter(),
        private PolicyOverrideParser $overrideParser = new PolicyOverrideParser(),
    ) {}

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
     * timeout keys so valid `(connectTimeout, timeout)` pairs never trigger an
     * intermediate invariant failure regardless of input order.
     *
     * @param  list<array{0: string, 1: mixed}>  $pairs
     */
    public function applyBatch(CliConfig $config, array $pairs): CliConfig
    {
        $ordered = $this->overrideParser->orderHttpTransferPairs(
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
        $normalized = str_starts_with($path, 'validator.') ? 'validation.'.substr($path, 10) : $path;
        $parts = explode('.', $normalized, 2);

        if (in_array($parts[0], ['soap', 'rpc', 'mqtt'], true)) {
            $spec = ProtocolFieldCatalog::fieldSpec($parts[0], $parts[1] ?? '');

            return $spec !== null && $spec['type'] === 'list';
        }

        $split = strrpos($normalized, '.');
        if ($split === false) {
            return false;
        }

        $target = $this->router->get(CliConfig::default(), substr($normalized, 0, $split));
        $field = self::FIELD_ALIASES[$normalized] ?? substr($normalized, $split + 1);

        return $target !== null && $this->objectBinder->isListWither($target, 'with'.ucfirst($field));
    }

    public function apply(CliConfig $config, string $path, mixed $value): CliConfig
    {
        $normalized = str_starts_with($path, 'validator.') ? 'validation.'.substr($path, 10) : $path;
        $section = explode('.', $normalized, 2)[0];

        if ($section === 'sources') {
            return $this->applySourcePath($config, substr($normalized, 8), $value, $path);
        }

        if (in_array($section, ['soap', 'rpc', 'mqtt'], true)) {
            return $this->applyProtocolPath($config, $section, substr($normalized, strlen($section) + 1), $value, $path);
        }

        if (str_starts_with($normalized, 'validation.severity.')) {
            return $this->applySeverity($config, substr($normalized, strlen('validation.severity.')), $value, $path);
        }

        if ($normalized === 'http.rateLimit.requestsPerSecond' || $normalized === 'http.rateLimit.burst') {
            return $this->applyRateLimitKnob($config, substr($normalized, strlen('http.rateLimit.')), $value, $path);
        }

        return $this->applyTargetPath($config, $normalized, $value, $path);
    }

    private function applyTargetPath(CliConfig $config, string $normalized, mixed $value, string $rawPath): CliConfig
    {
        $split = strrpos($normalized, '.');
        $prefix = $split === false ? '' : substr($normalized, 0, $split);
        $field = self::FIELD_ALIASES[$normalized] ?? ($split === false ? '' : substr($normalized, $split + 1));
        $target = $split === false ? null : $this->router->get($config, $prefix);

        if ($target === null) {
            throw CliConfigException::unknownPolicyPath($rawPath);
        }

        $canonical = $prefix.'.'.$field;
        if ($target instanceof stdClass) {
            $fallback = self::FALLBACK_FIELDS[$canonical] ?? throw CliConfigException::unknownPolicyPath($rawPath);
            $this->parser->parseTyped($fallback['type'], $value, $rawPath, $fallback);

            return $config;
        }

        $method = 'with'.ucfirst($field);
        if (!$this->objectBinder->supportsWither($target, $method)) {
            throw CliConfigException::unknownPolicyPath($rawPath);
        }

        $updated = $this->objectBinder->apply($target, $method, $value, $rawPath, self::FIELD_BOUNDS[$canonical] ?? []);

        return $this->router->set($config, $prefix, $updated);
    }

    private function applySeverity(CliConfig $config, string $ruleCode, mixed $value, string $path): CliConfig
    {
        if ($ruleCode === '') {
            throw CliConfigException::unknownPolicyPath($path);
        }

        $severity = $this->parser->parseSeverity($value, $path);

        return $config->withDocument(
            $config->document->withValidation($config->document->validation->withSeverity($ruleCode, $severity)),
        );
    }

    private function applyRateLimitKnob(CliConfig $config, string $field, mixed $value, string $path): CliConfig
    {
        $rateLimit = $config->runtime->http->rateLimit;

        try {
            $updated = $field === 'requestsPerSecond'
                ? $rateLimit->withRateLimit($this->parser->parseNullableFloat($value, $path, true), $rateLimit->burst)
                : $rateLimit->withRateLimit($rateLimit->requestsPerSecond, $this->parser->parseInt($value, $path, 1));
        } catch (InvalidHttpPolicyException $e) {
            throw CliConfigException::invalidValue($path, $e->getMessage());
        }

        return $this->router->set($config, 'http.rateLimit', $updated);
    }

    private function applySourcePath(CliConfig $config, string $rest, mixed $value, string $path): CliConfig
    {
        $parts = explode('.', $rest, 2);
        $sourceName = $parts[0];
        $subPath = $parts[1] ?? '';

        if ($sourceName === '' || $subPath === '') {
            throw CliConfigException::unknownPolicyPath($path);
        }

        $source = $config->runtime->sources[$sourceName] ?? SourcePolicy::default();

        if (str_starts_with($subPath, 'headers.')) {
            $header = substr($subPath, strlen('headers.'));
            if ($header === '') {
                throw CliConfigException::unknownPolicyPath($path);
            }

            return $config->withRuntime($config->runtime->withSource(
                $sourceName,
                $source->withHeader($header, $this->parser->parseString($value, $path)),
            ));
        }

        $field = $subPath === 'timeout' ? 'timeoutSeconds' : $subPath;
        $method = 'with'.ucfirst($field);
        if (!$this->objectBinder->supportsWither($source, $method)) {
            throw CliConfigException::unknownPolicyPath($path);
        }

        $updated = $this->objectBinder->apply($source, $method, $value, $path, self::FIELD_BOUNDS['sources.*.'.$field] ?? []);
        assert($updated instanceof SourcePolicy);

        return $config->withRuntime($config->runtime->withSource($sourceName, $updated));
    }

    private function applyProtocolPath(CliConfig $config, string $protocol, string $field, mixed $value, string $path): CliConfig
    {
        $spec = ProtocolFieldCatalog::fieldSpec($protocol, $field) ?? throw CliConfigException::unknownPolicyPath($path);
        $parsed = $this->parser->parseTyped($spec['type'], $value, $path, $spec);

        return $config->withProtocol($config->protocol->withOverride($protocol, $field, $parsed));
    }

    /**
     * @return list<string>
     */
    private function allKnownPaths(): array
    {
        $default = CliConfig::default();
        $paths = [
            ...array_keys(self::FIELD_ALIASES),
            ...array_keys(self::FALLBACK_FIELDS),
            'http.rateLimit.requestsPerSecond',
            'http.rateLimit.burst',
            ...ProtocolFieldCatalog::allPaths(),
        ];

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
}
