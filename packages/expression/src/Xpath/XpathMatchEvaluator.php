<?php

declare(strict_types=1);

namespace Alama\Arazzo\Expression\Xpath;

use Alama\Arazzo\Expression\Exceptions\SelectorEvaluationException;

/**
 * Capability seam for XPath evaluators that support full XPath boolean()
 * match evaluation without losing node-set metadata to single-node unwrapping.
 *
 * @internal stays out of the advertised contract; consumed by XpathSelectorPlugin.
 */
interface XpathMatchEvaluator
{
    /**
     * Evaluate the XPath selector using XPath boolean() match semantics.
     *
     * @param  mixed  $rootValue  XML string or \DOMNode.
     * @param  string  $selector  XPath expression.
     * @param  string  $version  Requested version token e.g. 'xpath-10' or 'xpath-31'.
     * @param  array<string, string>|null  $namespaces  XML namespace prefix => URI map.
     *
     * @throws SelectorEvaluationException on syntax, root-type, or unsupported-version errors
     */
    public function matches(mixed $rootValue, string $selector, string $version, ?array $namespaces = null): bool;
}
