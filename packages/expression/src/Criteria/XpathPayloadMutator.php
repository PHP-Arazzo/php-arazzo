<?php

declare(strict_types=1);

namespace Alama\Arazzo\Expression\Criteria;

use Alama\Arazzo\Contracts\Interfaces\ExpressionInterface;
use DOMAttr;
use DOMDocument;
use DOMElement;
use DOMNameSpaceNode;
use DOMNode;
use DOMNodeList;
use DOMText;
use DOMXPath;

/**
 * Applies XPath payload replacements safely against array-shaped bodies or
 * XML payloads wrapped inside an array without crashing DomXpathEvaluator.
 *
 * @internal stays out of the advertised contract; consumed by PayloadReplacer.
 */
final class XpathPayloadMutator
{
    /**
     * @param  array<array-key, mixed>  $body
     * @param  array{version?: ?string, namespaces?: ?array<string, string>}  $options
     */
    public function replace(
        array &$body,
        string $target,
        mixed $value,
        ExpressionInterface $expression,
        array $options = [],
    ): void {
        if ($body === []) {
            return;
        }

        if ($this->replaceArrayBody($body, $target, $value, $expression, $options)) {
            return;
        }

        $this->replaceWrappedXml($body, $target, $value, $expression, $options);
    }

    /**
     * @param  array<array-key, mixed>  $body
     * @param  array{version?: ?string, namespaces?: ?array<string, string>}  $options
     */
    private function replaceArrayBody(
        array &$body,
        string $target,
        mixed $value,
        ExpressionInterface $expression,
        array $options,
    ): bool {
        $built = (new ArrayDomBuilder())->build($body);
        if ($built === null) {
            return false;
        }

        $query = self::adjustQuery($target, $built['wrapped']);
        $nodes = self::evaluateMatchedNodes($built['doc'], $query, $expression, $options);
        if ($nodes === null) {
            return false;
        }

        $mutated = false;
        foreach ($nodes as $node) {
            if (!$node instanceof DOMNode) {
                continue;
            }

            $nodePath = $node->getNodePath();
            $path = $nodePath !== null ? ($built['pathMap'][$nodePath] ?? null) : null;
            if ($path !== null) {
                self::writeAtPath($body, $path, $value);
                $mutated = true;
            }
        }

        return $mutated;
    }

    /**
     * @param  array<array-key, mixed>  $body
     * @param  array{version?: ?string, namespaces?: ?array<string, string>}  $options
     */
    private function replaceWrappedXml(
        array &$body,
        string $target,
        mixed $value,
        ExpressionInterface $expression,
        array $options,
    ): void {
        if (count($body) !== 1) {
            return;
        }

        $key = array_key_first($body);
        $raw = $body[$key];
        $doc = self::resolveWrappedDocument($raw);
        if ($doc === null) {
            return;
        }

        $nodes = self::evaluateMatchedNodes($doc, $target, $expression, $options);
        if ($nodes === null) {
            return;
        }

        self::mutateDomNodes($nodes, ArrayDomBuilder::scalarText($value));

        if (is_string($raw) && $doc->documentElement !== null) {
            $serialized = $doc->saveXML($doc->documentElement);
            if ($serialized !== false) {
                $body[$key] = $serialized;
            }
        }
    }

    /**
     * @param  array{version?: ?string, namespaces?: ?array<string, string>}  $options
     * @return DOMNodeList<DOMNameSpaceNode|DOMNode>|null
     */
    private static function evaluateMatchedNodes(
        DOMDocument $doc,
        string $query,
        ExpressionInterface $expression,
        array $options,
    ): ?DOMNodeList {
        $version = $options['version'] ?? 'xpath-10';
        $namespaces = $options['namespaces'] ?? null;

        if ($expression->xpath($query, $doc, $version, $namespaces) === null) {
            return null;
        }

        $nodes = self::queryNodes($doc, $query, $namespaces);

        return $nodes !== null && $nodes->length > 0 ? $nodes : null;
    }

    private static function resolveWrappedDocument(mixed $raw): ?DOMDocument
    {
        if ($raw instanceof DOMDocument) {
            return $raw;
        }

        return is_string($raw) ? self::parseXml($raw) : null;
    }

    private static function adjustQuery(string $target, bool $wrapped): string
    {
        if ($wrapped && str_starts_with($target, '/') && !str_starts_with($target, '//')) {
            return '/'.ArrayDomBuilder::SYNTHETIC_ROOT.$target;
        }

        return $target;
    }

    /**
     * @param  array<string, string>|null  $namespaces
     * @return DOMNodeList<DOMNameSpaceNode|DOMNode>|null
     */
    private static function queryNodes(DOMDocument $doc, string $query, ?array $namespaces): ?DOMNodeList
    {
        $xpath = new DOMXPath($doc);
        foreach ($namespaces ?? [] as $prefix => $uri) {
            $xpath->registerNamespace($prefix, $uri);
        }

        $previous = libxml_use_internal_errors(true);
        libxml_clear_errors();
        try {
            $nodes = $xpath->query($query);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }

        return $nodes instanceof DOMNodeList ? $nodes : null;
    }

    /**
     * @param  DOMNodeList<DOMNameSpaceNode|DOMNode>  $nodes
     */
    private static function mutateDomNodes(DOMNodeList $nodes, string $text): void
    {
        foreach ($nodes as $node) {
            if ($node instanceof DOMElement) {
                $node->textContent = $text;
            } elseif ($node instanceof DOMAttr || $node instanceof DOMText) {
                $node->nodeValue = $text;
            }
        }
    }

    private static function parseXml(string $raw): ?DOMDocument
    {
        if (!str_starts_with(ltrim($raw), '<')) {
            return null;
        }

        $doc = new DOMDocument();
        $previous = libxml_use_internal_errors(true);
        libxml_clear_errors();
        try {
            $loaded = $doc->loadXML($raw, LIBXML_NONET);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }

        return $loaded ? $doc : null;
    }

    /**
     * @param  array<array-key, mixed>  $body
     * @param  list<array-key>  $path
     */
    private static function writeAtPath(array &$body, array $path, mixed $value): void
    {
        $lastIndex = count($path) - 1;
        $current = &$body;

        foreach ($path as $i => $segment) {
            if ($i === $lastIndex) {
                $current[$segment] = $value;

                return;
            }

            if (!array_key_exists($segment, $current) || !is_array($current[$segment])) {
                return;
            }

            $current = &$current[$segment];
        }
    }
}
