<?php

declare(strict_types=1);

namespace Alama\Arazzo\Expression\Interfaces;

use Alama\Arazzo\Expression\Exceptions\SelectorEvaluationException;

/**
 * Capability seam for selector plugins that evaluate criterion match existence
 * without losing nodelist/node-set metadata to single-value unwrapping.
 *
 * @internal stays out of the advertised contract; consumed by criterion evaluators.
 */
interface SelectorMatchPluginInterface
{
    /**
     * Determine whether the selector expression matches against a resolved root value.
     *
     * @param  mixed  $rootValue  Resolved root (array, object, XML string, DOMNode, …)
     * @param  string  $expression  Selector expression (JSONPath, XPath, …)
     * @param  string|null  $version  Version token, may be null; plugin decides the default
     * @param  array<string, string>|null  $namespaces  XML namespace prefix => URI map, for XPath selectors
     *
     * @throws SelectorEvaluationException on syntax, budget, or unsupported-version errors
     */
    public function matches(mixed $rootValue, string $expression, ?string $version, ?array $namespaces = null): bool;
}
