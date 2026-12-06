<?php

declare(strict_types=1);

namespace Alama\Arazzo\Contracts\Interfaces;

use Alama\Arazzo\Contracts\Exceptions\SelectorEvaluationException;
use Alama\Arazzo\Contracts\Spec\Enum\ExpressionType;

/**
 * Plugin contract for evaluating a selector type against a resolved root value.
 *
 * Plugins are keyed by {@see ExpressionType}. The engine is type-agnostic: it
 * looks up the plugin for a selector's type and delegates evaluation to it.
 */
interface SelectorPluginInterface
{
    /**
     * Whether this plugin handles the given expression type.
     */
    public function supports(ExpressionType $type): bool;

    /**
     * Evaluate the selector expression against a resolved root value.
     *
     * @param  mixed  $rootValue  Resolved root (array, object, XML string, DOMNode, …)
     * @param  string  $expression  Selector expression (XPath, JSONPath, JSON Pointer, …)
     * @param  string|null  $version  Version token, may be null; plugin decides the default
     * @param  array<string, string>|null  $namespaces  XML namespace prefix => URI map, for XPath selectors
     */
    public function evaluate(mixed $rootValue, string $expression, ?string $version, ?array $namespaces = null): mixed;

    /**
     * Determine whether the selector expression matches against a resolved root value,
     * preserving nodelist/node-set existence even for falsy matched values.
     *
     * @param  mixed  $rootValue  Resolved root (array, object, XML string, DOMNode, …)
     * @param  string  $expression  Selector expression (XPath, JSONPath, JSON Pointer, …)
     * @param  string|null  $version  Version token, may be null; plugin decides the default
     * @param  array<string, string>|null  $namespaces  XML namespace prefix => URI map, for XPath selectors
     *
     * @throws SelectorEvaluationException on syntax, budget, or unsupported-version errors
     */
    public function matches(mixed $rootValue, string $expression, ?string $version, ?array $namespaces = null): bool;

    /**
     * @return list<string> Supported version tokens, e.g. ['xpath-10']. Empty for unversioned types.
     */
    public function supportedVersions(): array;
}
