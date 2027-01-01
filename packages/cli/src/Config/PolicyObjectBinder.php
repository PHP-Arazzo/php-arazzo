<?php

declare(strict_types=1);

namespace Alama\Arazzo\Cli\Config;

use Alama\Arazzo\Cli\Exceptions\CliConfigException;
use Alama\Arazzo\Contracts\Support\Exceptions\ArazzoException;
use InvalidArgumentException;
use ReflectionClass;
use ReflectionMethod;
use ReflectionNamedType;
use ReflectionParameter;
use ReflectionType;
use ReflectionUnionType;

/**
 * Reflection-driven immutable policy mutator applying typed values onto any
 * `with<Field>(...)` policy value object via {@see PolicyValueParser}.
 *
 * @internal
 */
final readonly class PolicyObjectBinder
{
    public function __construct(
        private PolicyValueParser $parser = new PolicyValueParser(),
    ) {}

    public function supportsWither(object $policy, string $method): bool
    {
        if (!method_exists($policy, $method)) {
            return false;
        }

        return $this->inspectParameter(new ReflectionMethod($policy, $method)) !== null;
    }

    public function isListWither(object $policy, string $method): bool
    {
        if (!method_exists($policy, $method)) {
            return false;
        }

        $param = $this->inspectParameter(new ReflectionMethod($policy, $method));

        return $param !== null && $param['list'];
    }

    /**
     * Returns camelCase field names for every supported scalar/list `with*`
     * mutator exposed on `$policy`.
     *
     * @return list<string>
     */
    public function scalarFields(object $policy): array
    {
        $fields = [];
        foreach (new ReflectionClass($policy)->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
            $name = $method->getName();
            if (!str_starts_with($name, 'with') || str_starts_with($name, 'without') || strlen($name) <= 4) {
                continue;
            }
            if ($this->inspectParameter($method) !== null) {
                $fields[] = lcfirst(substr($name, 4));
            }
        }

        return $fields;
    }

    /**
     * @param  array{min?: int, max?: int, positive?: bool}  $bounds
     */
    public function apply(
        object $policy,
        string $method,
        mixed $rawValue,
        string $path,
        array $bounds = [],
    ): object {
        $param = $this->inspectParameter(new ReflectionMethod($policy, $method));
        if ($param === null) {
            throw CliConfigException::unknownPolicyPath($path);
        }

        $args = $this->parseArguments($param, $rawValue, $path, $bounds);

        try {
            $updated = $policy->{$method}(...$args);
        } catch (ArazzoException|InvalidArgumentException $e) {
            throw CliConfigException::invalidValue($path, $e->getMessage());
        }

        return is_object($updated) ? $updated : $policy;
    }

    public function parseFieldValue(object $policy, string $method, mixed $rawValue, string $path): mixed
    {
        $param = $this->inspectParameter(new ReflectionMethod($policy, $method));
        if ($param === null) {
            throw CliConfigException::unknownPolicyPath($path);
        }

        $args = $this->parseArguments($param, $rawValue, $path, []);

        return $param['variadic'] ? $args : $args[0];
    }

    /**
     * @param  array{type: string, nullable: bool, list: bool, variadic: bool}  $param
     * @param  array{min?: int, max?: int, positive?: bool}  $bounds
     * @return list<mixed>
     */
    private function parseArguments(array $param, mixed $rawValue, string $path, array $bounds): array
    {
        if ($param['list']) {
            return $param['variadic']
                ? $this->parser->parseStringList($rawValue, $path)
                : [$this->parser->parseStringList($rawValue, $path)];
        }

        return [$this->parser->parseTyped($param['type'], $rawValue, $path, [
            ...$bounds,
            'nullable' => $param['nullable'],
        ])];
    }

    /**
     * @return array{type: string, nullable: bool, list: bool, variadic: bool}|null
     */
    private function inspectParameter(ReflectionMethod $method): ?array
    {
        $params = $method->getParameters();
        if (count($params) !== 1) {
            return null;
        }

        $param = $params[0];
        $type = $this->resolveScalarType($param);

        if ($type === null) {
            return null;
        }

        return [
            'type' => $type,
            'nullable' => $param->allowsNull(),
            'list' => $type === 'array' || ($param->isVariadic() && $type === 'string'),
            'variadic' => $param->isVariadic(),
        ];
    }

    private function resolveScalarType(ReflectionParameter $param): ?string
    {
        $type = $param->getType();
        if ($type instanceof ReflectionNamedType) {
            return $this->namedBuiltinType($type);
        }

        if ($type instanceof ReflectionUnionType) {
            return $this->unionScalarType($type->getTypes());
        }

        return null;
    }

    private function namedBuiltinType(ReflectionNamedType $type): ?string
    {
        $name = $type->getName();
        if ($type->isBuiltin() && in_array($name, ['bool', 'int', 'float', 'string', 'array'], true)) {
            return $name;
        }

        return null;
    }

    /**
     * @param  array<array-key, ReflectionType>  $types
     */
    private function unionScalarType(array $types): ?string
    {
        foreach ($types as $member) {
            if ($member instanceof ReflectionNamedType && $member->isBuiltin() && $member->getName() === 'string') {
                return 'string';
            }
        }

        return null;
    }
}
