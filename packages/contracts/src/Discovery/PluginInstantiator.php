<?php

declare(strict_types=1);

namespace Alama\Arazzo\Contracts\Discovery;

use Alama\Arazzo\Contracts\Exceptions\PluginInstantiationException;
use ReflectionClass;
use ReflectionNamedType;
use ReflectionParameter;
use ReflectionUnionType;

/**
 * Instantiates stateless attribute-annotated plugin classes via `static make()`
 * (with type-matched service forwarding), type-matched constructor injection,
 * or zero-arg constructor.
 *
 * @internal stays out of the advertised contract; not part of the public API surface
 */
final class PluginInstantiator
{
    /**
     * @param  class-string  $class
     * @param  class-string  $attributeClass
     * @param  list<object>  $services
     */
    public static function instantiate(string $class, string $attributeClass, array $services = []): object
    {
        $reflection = new ReflectionClass($class);
        if ($reflection->isAbstract() || $reflection->isInterface() || $reflection->isTrait()) {
            throw new PluginInstantiationException(
                "Plugin '{$class}' decorated with #[{$attributeClass}] cannot be auto-instantiated: class is abstract or non-concrete.",
                '',
                'plugin.abstract_class',
            );
        }

        $factoryInstance = self::tryInvokeFactory($reflection, $services);
        if ($factoryInstance !== null) {
            return $factoryInstance;
        }

        $constructor = $reflection->getConstructor();
        if ($constructor === null) {
            return $reflection->newInstance();
        }

        if (!$constructor->isPublic()) {
            throw PluginInstantiationException::nonPublicConstructor($class, $attributeClass);
        }

        $args = self::tryResolveArgs($constructor->getParameters(), $services);
        if ($args === null) {
            throw PluginInstantiationException::missingConstructorArguments($class, $attributeClass);
        }

        return $reflection->newInstanceArgs($args);
    }

    /**
     * @param  ReflectionClass<object>  $reflection
     * @param  list<object>  $services
     */
    private static function tryInvokeFactory(ReflectionClass $reflection, array $services): ?object
    {
        if (!$reflection->hasMethod('make')) {
            return null;
        }

        $factory = $reflection->getMethod('make');
        if (!$factory->isPublic() || !$factory->isStatic()) {
            return null;
        }

        $args = self::tryResolveArgs($factory->getParameters(), $services);
        if ($args === null) {
            return null;
        }

        $instance = $factory->invokeArgs(null, $args);

        return is_object($instance) ? $instance : null;
    }

    /**
     * @param  list<ReflectionParameter>  $parameters
     * @param  list<object>  $services
     * @return list<mixed>|null
     */
    private static function tryResolveArgs(array $parameters, array $services): ?array
    {
        $args = [];
        foreach ($parameters as $param) {
            if ($param->isVariadic()) {
                continue;
            }

            $matched = self::matchService($param, $services);
            if ($matched !== null) {
                $args[] = $matched;

                continue;
            }

            if ($param->isDefaultValueAvailable()) {
                $args[] = $param->getDefaultValue();

                continue;
            }

            return null;
        }

        return $args;
    }

    /**
     * @param  list<object>  $services
     */
    private static function matchService(ReflectionParameter $param, array $services): ?object
    {
        $type = $param->getType();
        if ($type instanceof ReflectionNamedType) {
            return self::matchNamedType($type, $services);
        }

        if ($type instanceof ReflectionUnionType) {
            foreach ($type->getTypes() as $member) {
                if (!$member instanceof ReflectionNamedType) {
                    continue;
                }

                $matched = self::matchNamedType($member, $services);
                if ($matched !== null) {
                    return $matched;
                }
            }
        }

        return null;
    }

    /**
     * @param  list<object>  $services
     */
    private static function matchNamedType(ReflectionNamedType $type, array $services): ?object
    {
        if ($type->isBuiltin()) {
            return null;
        }

        $typeName = $type->getName();
        foreach ($services as $service) {
            if ($service instanceof $typeName) {
                return $service;
            }
        }

        return null;
    }
}
