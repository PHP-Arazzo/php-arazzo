<?php

declare(strict_types=1);

namespace Alama\Arazzo\Contracts\Composition;

/**
 * Immutable map of protocol-specific policy value objects keyed by class name,
 * carried through {@see ProtocolContext} without coupling the composition root
 * to concrete protocol packages.
 */
final readonly class ProtocolPolicies
{
    /**
     * @param  array<class-string, object>  $policies
     */
    public function __construct(
        private array $policies = [],
    ) {}

    public static function empty(): self
    {
        return new self();
    }

    public function with(object $policy): self
    {
        $policies = $this->policies;
        $policies[$policy::class] = $policy;

        return new self($policies);
    }

    /**
     * @template T of object
     *
     * @param  class-string<T>  $policyClass
     * @return T|null
     */
    public function get(string $policyClass): ?object
    {
        $policy = $this->policies[$policyClass] ?? null;

        return $policy instanceof $policyClass ? $policy : null;
    }

    /**
     * @return list<object>
     */
    public function all(): array
    {
        return array_values($this->policies);
    }
}
