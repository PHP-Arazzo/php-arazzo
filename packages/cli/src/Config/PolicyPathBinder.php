<?php

declare(strict_types=1);

namespace Alama\Arazzo\Cli\Config;

use Alama\Arazzo\Cli\Exceptions\CliConfigException;

/**
 * Validates and applies `<section>.<field>=<value>` dot-path overrides and
 * `ARAZZO_POLICY_*` environment variables onto {@see CliConfig}.
 *
 * @internal
 */
final readonly class PolicyPathBinder
{
    /** @var list<string> */
    private const array CANONICAL_PATHS = [
        'validation.strict',
        'validation.conformance',
        'validation.disabled',
        'decode.maxBytes',
        'decode.maxDepth',
        'decode.maxNodes',
        'yaml.maxAliases',
        'yaml.allowCustomTags',
        'yaml.allowObjectDeserialization',
        'fetch.maxBytes',
        'fetch.timeoutSeconds',
        'fetch.timeout',
        'fetch.connectTimeout',
        'fetch.maxRedirects',
        'fetch.blockPrivateNetworks',
        'fetch.allowAbsolute',
        'fetch.allowAbsoluteLocalPaths',
        'fetch.allowedBaseDirs',
        'fetch.allowedSchemes',
        'fetch.allowedHosts',
        'fetch.deniedHosts',
        'fetch.strictReachability',
        'execution.maxSteps',
        'execution.maxWorkflowDepth',
        'execution.executionTimeout',
        'execution.preflight',
        'execution.stateTtlSeconds',
        'execution.noDeps',
        'retry.maxAttempts',
        'retry.maxRetries',
        'retry.backoffMultiplier',
        'http.strictValidation',
        'http.idempotency.enabled',
        'http.idempotency.headerName',
        'http.network.blockPrivateNetworks',
        'http.network.blockLinkLocal',
        'http.network.blockUnresolvable',
        'http.network.allowedSchemes',
        'http.network.allowedHosts',
        'http.network.deniedHosts',
        'http.transfer.maxResponseBytes',
        'http.transfer.connectTimeout',
        'http.transfer.timeout',
        'http.transfer.totalTimeout',
        'http.transfer.allowUnsafeClient',
        'http.redirect.maxRedirects',
        'http.redirect.allowDowngrade',
        'http.rateLimit.requestsPerSecond',
        'http.rateLimit.burst',
        'http.rateLimit.maxConcurrency',
        'http.rateLimit.maxConcurrent',
        'http.rateLimit.scope',
        'http.rateLimit.failFast',
        'asyncapi.defaultReceiveTimeoutMs',
        'asyncapi.receiveTimeoutMs',
        'asyncapi.allowBlockingReceive',
        'asyncapi.allowBlocking',
        'soap.network.blockPrivateNetworks',
        'soap.network.blockLinkLocal',
        'soap.network.blockUnresolvable',
        'soap.network.allowedSchemes',
        'soap.network.allowedHosts',
        'soap.network.deniedHosts',
        'soap.network.maxBytes',
        'soap.network.connectTimeoutSeconds',
        'soap.network.connectTimeout',
        'soap.network.timeoutSeconds',
        'soap.transfer.maxResponseBytes',
        'soap.transfer.maxBytes',
        'soap.transfer.connectTimeout',
        'soap.transfer.connectTimeoutSeconds',
        'soap.transfer.timeout',
        'soap.transfer.timeoutSeconds',
        'soap.transfer.allowUnsafeClient',
        'rpc.network.blockPrivateNetworks',
        'rpc.network.blockLinkLocal',
        'rpc.network.blockUnresolvable',
        'rpc.network.allowedSchemes',
        'rpc.network.allowedHosts',
        'rpc.network.deniedHosts',
        'rpc.network.maxBytes',
        'rpc.network.connectTimeoutSeconds',
        'rpc.network.connectTimeout',
        'rpc.network.timeoutSeconds',
        'rpc.transfer.maxResponseBytes',
        'rpc.transfer.maxBytes',
        'rpc.transfer.connectTimeout',
        'rpc.transfer.connectTimeoutSeconds',
        'rpc.transfer.timeout',
        'rpc.transfer.timeoutSeconds',
        'rpc.transfer.allowUnsafeClient',
        'mqtt.network.blockPrivateNetworks',
        'mqtt.network.blockLinkLocal',
        'mqtt.network.blockUnresolvable',
        'mqtt.network.allowedSchemes',
        'mqtt.network.allowedHosts',
        'mqtt.network.deniedHosts',
        'mqtt.network.maxBytes',
        'mqtt.network.connectTimeoutSeconds',
        'mqtt.network.connectTimeout',
        'mqtt.network.timeoutSeconds',
        'mqtt.transfer.maxResponseBytes',
        'mqtt.transfer.maxBytes',
        'mqtt.transfer.connectTimeout',
        'mqtt.transfer.connectTimeoutSeconds',
        'mqtt.transfer.timeout',
        'mqtt.transfer.timeoutSeconds',
        'mqtt.transfer.allowUnsafeClient',
    ];

    public function __construct(
        private DocumentPolicyBinder $documentBinder = new DocumentPolicyBinder(),
        private HttpPolicyBinder $httpBinder = new HttpPolicyBinder(),
        private RuntimePolicyBinder $runtimeBinder = new RuntimePolicyBinder(),
        private ProtocolPolicyBinder $protocolBinder = new ProtocolPolicyBinder(),
    ) {}

    /**
     * @param  list<string>  $specs
     */
    public function applyOverrides(CliConfig $config, array $specs): CliConfig
    {
        foreach ($specs as $spec) {
            [$path, $value] = $this->parseSpec($spec);
            $config = $this->apply($config, $path, $value);
        }

        return $config;
    }

    public function applyEnvOverrides(CliConfig $config): CliConfig
    {
        $envMap = array_merge(getenv(), $_ENV);
        $pathLookup = $this->buildEnvPathLookup();

        foreach ($envMap as $key => $value) {
            if (!is_string($key) || !str_starts_with($key, 'ARAZZO_POLICY_')) {
                continue;
            }

            $suffix = substr($key, strlen('ARAZZO_POLICY_'));
            $normalized = strtolower(str_replace('_', '', $suffix));
            $canonicalPath = $pathLookup[$normalized] ?? null;

            if ($canonicalPath === null) {
                throw CliConfigException::unknownPolicyPath($key);
            }

            $config = $this->apply($config, $canonicalPath, $value);
        }

        return $config;
    }

    public function apply(CliConfig $config, string $path, mixed $value): CliConfig
    {
        $section = explode('.', $path, 2)[0];

        return match ($section) {
            'validation', 'validator', 'decode', 'yaml', 'fetch' => $config->withDocument(
                $this->documentBinder->apply($config->document, $path, $value),
            ),
            'http' => $config->withRuntime(
                $config->runtime->withHttp($this->httpBinder->apply($config->runtime->http, $path, $value)),
            ),
            'execution', 'retry', 'asyncapi', 'sources' => $config->withRuntime(
                $this->runtimeBinder->apply($config->runtime, $path, $value),
            ),
            'soap', 'rpc', 'mqtt' => $config->withProtocol(
                $this->protocolBinder->apply($config->protocol, $path, $value),
            ),
            default => throw CliConfigException::unknownPolicyPath($path),
        };
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function parseSpec(string $spec): array
    {
        $pos = strpos($spec, '=');
        if ($pos === false) {
            throw CliConfigException::invalidPolicySyntax($spec);
        }

        $path = trim(substr($spec, 0, $pos));
        $value = substr($spec, $pos + 1);

        if ($path === '' || !str_contains($path, '.')) {
            throw CliConfigException::invalidPolicySyntax($spec);
        }

        return [$path, $value];
    }

    /**
     * @return array<string, string>
     */
    private function buildEnvPathLookup(): array
    {
        $lookup = [];
        foreach (self::CANONICAL_PATHS as $path) {
            $normalized = strtolower(str_replace(['.', '_'], '', $path));
            $lookup[$normalized] = $path;
        }

        return $lookup;
    }
}
