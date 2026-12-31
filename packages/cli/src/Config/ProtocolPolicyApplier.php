<?php

declare(strict_types=1);

namespace Alama\Arazzo\Cli\Config;

use Alama\Arazzo\ArazzoFactory;
use Alama\Arazzo\Cli\Exceptions\CliConfigException;
use Alama\Arazzo\Contracts\Support\Exceptions\ArazzoException;
use Alama\Arazzo\Protocol\Http\Policy\HttpPolicy;
use Alama\Arazzo\Runner\Policy\ExecutionPolicy;
use Alama\Arazzo\Sources\Policy\FetchPolicy;
use InvalidArgumentException;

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
        'transfer.defaultQos' => ['withDefaultQos'],
        'transfer.keepAliveSeconds' => ['withKeepAliveSeconds'],
        'transfer.verifyPeer' => ['withVerifyPeer'],
    ];

    /**
     * Eagerly validates installed optional protocol policies (`soap`, `rpc`,
     * `mqtt`) before document loading or network I/O.
     */
    public function validateOptionalPolicies(CliConfig $config): void
    {
        foreach (self::OPTIONAL_POLICY_CLASSES as $protocol => $className) {
            $overrides = $config->protocol->forProtocol($protocol);
            if ($overrides === [] || !class_exists($className)) {
                continue;
            }

            $this->buildOptionalPolicy($protocol, $className, $overrides);
        }
    }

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

            $policy = $this->buildOptionalPolicy($protocol, $className, $overrides);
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
    private function buildOptionalPolicy(string $protocol, string $className, array $overrides): ?object
    {
        if (!method_exists($className, 'default')) {
            return null;
        }

        $policy = $className::default();
        if (!is_object($policy)) {
            return null;
        }

        foreach ($this->orderOverrides($policy, $overrides) as $key => $value) {
            $policy = $this->applyOverrideMethod($protocol, $policy, $key, $value);
        }

        return $policy;
    }

    /**
     * Orders coupled `connectTimeout` and `timeout` / `timeoutSeconds` overrides
     * so valid pairs never fail an intermediate `timeout >= connectTimeout` check.
     *
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function orderOverrides(object $policy, array $overrides): array
    {
        $timeoutKeys = ['network.timeoutSeconds', 'transfer.timeout', 'transfer.timeoutSeconds'];
        $connectKeys = ['network.connectTimeout', 'network.connectTimeoutSeconds', 'transfer.connectTimeout', 'transfer.connectTimeoutSeconds'];

        $timeoutVal = $this->firstPresentValue($overrides, $timeoutKeys);
        $connectVal = $this->firstPresentValue($overrides, $connectKeys);

        if ($connectVal === null || (!is_int($timeoutVal) && !is_float($timeoutVal))) {
            return $overrides;
        }

        $currentConnect = property_exists($policy, 'connectTimeout') && is_float($policy->connectTimeout)
            ? $policy->connectTimeout
            : 10.0;
        $timeoutFirst = (float) $timeoutVal >= $currentConnect;

        return $this->resequence(
            $overrides,
            $timeoutFirst ? $timeoutKeys : $connectKeys,
            $timeoutFirst ? $connectKeys : $timeoutKeys,
        );
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @param  list<string>  $keys
     */
    private function firstPresentValue(array $overrides, array $keys): mixed
    {
        foreach ($keys as $key) {
            if (array_key_exists($key, $overrides)) {
                return $overrides[$key];
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @param  list<string>  $firstKeys
     * @param  list<string>  $secondKeys
     * @return array<string, mixed>
     */
    private function resequence(array $overrides, array $firstKeys, array $secondKeys): array
    {
        $ordered = [];
        foreach ($overrides as $key => $value) {
            if (!in_array($key, $firstKeys, true) && !in_array($key, $secondKeys, true)) {
                $ordered[$key] = $value;
            }
        }
        foreach ([...$firstKeys, ...$secondKeys] as $key) {
            if (array_key_exists($key, $overrides)) {
                $ordered[$key] = $overrides[$key];
            }
        }

        return $ordered;
    }

    private function applyOverrideMethod(string $protocol, object $policy, string $key, mixed $value): object
    {
        $candidates = self::OVERRIDE_METHOD_MAP[$key] ?? [];
        foreach ($candidates as $method) {
            if (!method_exists($policy, $method)) {
                continue;
            }

            try {
                $updated = $policy->{$method}($value);
            } catch (InvalidArgumentException|ArazzoException $e) {
                throw CliConfigException::invalidValue($protocol.'.'.$key, $e->getMessage());
            }

            if (is_object($updated)) {
                return $updated;
            }
        }

        return $policy;
    }
}
