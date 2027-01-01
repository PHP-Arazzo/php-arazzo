<?php

declare(strict_types=1);

namespace Alama\Arazzo\Cli\Config;

use Alama\Arazzo\ArazzoFactory;
use Alama\Arazzo\Cli\Exceptions\CliConfigException;
use Alama\Arazzo\Protocol\Http\Policy\HttpPolicy;
use Alama\Arazzo\Runner\Policy\ExecutionPolicy;
use Alama\Arazzo\Sources\Policy\FetchPolicy;
use ReflectionClass;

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

    public function __construct(
        private PolicyObjectBinder $objectBinder = new PolicyObjectBinder(),
    ) {}

    /**
     * Eagerly validates installed optional protocol policies (`soap`, `rpc`,
     * `mqtt`) before document loading or network I/O.
     */
    public function validateOptionalPolicies(CliConfig $config): void
    {
        foreach (OptionalProtocolPathRule::PROTOCOL_CLASSES as $protocol => $className) {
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

        foreach (OptionalProtocolPathRule::PROTOCOL_CLASSES as $protocol => $className) {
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
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function orderOverrides(object $policy, array $overrides): array
    {
        $timeoutKeys = ['transfer.timeoutSeconds'];
        $connectKeys = ['transfer.connectTimeout'];

        $timeoutVal = $overrides['transfer.timeoutSeconds'] ?? null;
        $connectVal = $overrides['transfer.connectTimeout'] ?? null;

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
        if (str_contains($key, '.')) {
            [$sub, $leaf] = explode('.', $key, 2);
            $ref = new ReflectionClass($policy);
            $subWither = 'with'.ucfirst($sub);
            if ($ref->hasProperty($sub) && $ref->getProperty($sub)->isPublic() && method_exists($policy, $subWither)) {
                $subObj = $ref->getProperty($sub)->getValue($policy);
                if (is_object($subObj) && $this->objectBinder->supportsWither($subObj, 'with'.ucfirst($leaf))) {
                    $updatedSub = $this->objectBinder->apply($subObj, 'with'.ucfirst($leaf), $value, $protocol.'.'.$key);
                    $updatedRoot = $policy->{$subWither}($updatedSub);

                    return is_object($updatedRoot) ? $updatedRoot : $policy;
                }
            }
        }

        $leaf = str_contains($key, '.') ? explode('.', $key, 2)[1] : $key;
        $method = 'with'.ucfirst($leaf);
        if ($this->objectBinder->supportsWither($policy, $method)) {
            return $this->objectBinder->apply($policy, $method, $value, $protocol.'.'.$key);
        }

        throw CliConfigException::unknownPolicyPath($protocol.'.'.$key);
    }
}
