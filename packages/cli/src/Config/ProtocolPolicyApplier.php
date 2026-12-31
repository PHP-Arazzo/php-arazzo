<?php

declare(strict_types=1);

namespace Alama\Arazzo\Cli\Config;

use Alama\Arazzo\ArazzoFactory;
use Alama\Arazzo\Protocol\Http\Policy\HttpPolicy;
use Alama\Arazzo\Runner\Policy\ExecutionPolicy;
use Alama\Arazzo\Sources\Policy\FetchPolicy;

/**
 * Applies a resolved {@see CliConfig} onto {@see ArazzoFactory}, including
 * dynamic `class_exists(...)` wiring for `AsyncApiPolicy` and optional protocol
 * policy packages (`SoapPolicy`, `RpcOutboundSafetyPolicy`, `MqttPolicy`).
 *
 * @internal
 */
final readonly class ProtocolPolicyApplier
{
    private const string ASYNC_API_POLICY_CLASS = 'Alama\Arazzo\Protocol\AsyncApi\Policy\AsyncApiPolicy';

    /** @var array<string, string> */
    private const array OPTIONAL_POLICY_CLASSES = [
        'soap' => 'Alama\Arazzo\Protocol\Soap\Policy\SoapPolicy',
        'rpc' => 'Alama\Arazzo\Protocol\Rpc\Policy\RpcOutboundSafetyPolicy',
        'mqtt' => 'Alama\Arazzo\Protocol\Mqtt\Policy\MqttPolicy',
    ];

    /** @var array<string, list<string>> */
    private const array OVERRIDE_METHOD_MAP = [
        'network.blockPrivateNetworks' => ['withBlockPrivateNetworks'],
        'network.blockLinkLocal' => ['withBlockLinkLocal'],
        'network.blockUnresolvable' => ['withBlockUnresolvable'],
        'network.allowedSchemes' => ['withAllowedSchemes'],
        'network.allowedHosts' => ['withAllowedHosts'],
        'network.deniedHosts' => ['withDeniedHosts'],
        'network.maxBytes' => ['withMaxBytes', 'withMaxResponseBytes', 'withMaxPayloadBytes'],
        'network.connectTimeoutSeconds' => ['withConnectTimeout', 'withConnectTimeoutSeconds'],
        'network.connectTimeout' => ['withConnectTimeout', 'withConnectTimeoutSeconds'],
        'network.timeoutSeconds' => ['withTimeoutSeconds', 'withTimeout'],
        'transfer.maxResponseBytes' => ['withMaxResponseBytes', 'withMaxBytes'],
        'transfer.maxBytes' => ['withMaxResponseBytes', 'withMaxBytes'],
        'transfer.connectTimeout' => ['withConnectTimeout', 'withConnectTimeoutSeconds'],
        'transfer.connectTimeoutSeconds' => ['withConnectTimeout', 'withConnectTimeoutSeconds'],
        'transfer.timeout' => ['withTimeoutSeconds', 'withTotalTimeout', 'withTimeout'],
        'transfer.timeoutSeconds' => ['withTimeoutSeconds', 'withTotalTimeout', 'withTimeout'],
        'transfer.allowUnsafeClient' => ['withAllowUnsafeClient'],
    ];

    public function applyToFactory(CliConfig $config, ArazzoFactory $factory): ArazzoFactory
    {
        if ($config->runtime->http != HttpPolicy::default()) {
            $factory = $factory->withProtocolPolicy($config->runtime->http);
        }

        if ($this->isCustomAsyncApiPolicy($config->runtime->asyncApi)) {
            $factory = $factory->withProtocolPolicy($config->runtime->asyncApi);
        }

        foreach (self::OPTIONAL_POLICY_CLASSES as $protocol => $className) {
            $overrides = $config->protocol->forProtocol($protocol);
            if ($overrides === [] || !class_exists($className)) {
                continue;
            }

            $policy = $this->buildOptionalPolicy($className, $overrides);
            if ($policy !== null) {
                $factory = $factory->withProtocolPolicy($policy);
            }
        }

        if ($config->document->fetch != FetchPolicy::default()) {
            $factory = $factory->withSources($factory->sources()->withPolicy($config->document->fetch));
        }

        return $factory;
    }

    public function buildExecutionPolicy(CliConfig $config, bool $noDepsFlag = false): ExecutionPolicy
    {
        $policy = $config->runtime->execution;

        foreach ($config->runtime->sources as $sourceName => $sourcePolicy) {
            $policy = $policy->withSourcePolicy($sourceName, $sourcePolicy);
        }

        if ($noDepsFlag) {
            $policy = $policy->withNoDeps(true);
        }

        return $policy;
    }

    private function isCustomAsyncApiPolicy(object $policy): bool
    {
        $className = self::ASYNC_API_POLICY_CLASS;
        if (!class_exists($className) || !$policy instanceof $className) {
            return false;
        }

        return $policy != $className::default();
    }

    /**
     * @param  class-string  $className
     * @param  array<string, mixed>  $overrides
     */
    private function buildOptionalPolicy(string $className, array $overrides): ?object
    {
        if (!method_exists($className, 'default')) {
            return null;
        }

        $policy = $className::default();
        if (!is_object($policy)) {
            return null;
        }

        foreach ($overrides as $key => $value) {
            $policy = $this->applyOverrideMethod($policy, $key, $value);
        }

        return $policy;
    }

    private function applyOverrideMethod(object $policy, string $key, mixed $value): object
    {
        $candidates = self::OVERRIDE_METHOD_MAP[$key] ?? [];
        foreach ($candidates as $method) {
            if (!method_exists($policy, $method)) {
                continue;
            }

            $updated = $policy->{$method}($value);
            if (is_object($updated)) {
                return $updated;
            }
        }

        return $policy;
    }
}
