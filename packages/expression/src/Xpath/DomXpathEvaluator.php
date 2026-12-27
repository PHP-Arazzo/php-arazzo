<?php

declare(strict_types=1);

namespace Alama\Arazzo\Expression\Xpath;

use Alama\Arazzo\Contracts\Exceptions\SelectorEvaluationException;
use Alama\Arazzo\Expression\Data\XpathBudget;
use Alama\Arazzo\Expression\Internal\SelectorMatcher;
use DOMDocument;
use DOMNode;
use DOMNodeList;
use DOMXPath;

/**
 * @internal stays out of the advertised contract; consumed by the Expression facade.
 */
final class DomXpathEvaluator implements XpathEvaluator, XpathMatchEvaluator
{
    public function __construct(
        private readonly XpathBudget $budget = new XpathBudget(),
    ) {}

    public function query(mixed $rootValue, string $selector, string $version, ?array $namespaces = null): mixed
    {
        $result = $this->evaluateRaw($rootValue, $selector, $version, $namespaces);

        if ($result instanceof DOMNodeList) {
            return $this->extractNodeList($result);
        }

        return $result;
    }

    /**
     * Evaluate the XPath expression using XPath boolean() semantics across all
     * four XPath 1.0 result types (node-set, boolean, number, string).
     *
     * @param  array<string, string>|null  $namespaces
     */
    public function matches(mixed $rootValue, string $selector, string $version, ?array $namespaces = null): bool
    {
        $result = $this->evaluateRaw($rootValue, $selector, $version, $namespaces);

        return self::toXpathBoolean($result);
    }

    public function supportedVersions(): array
    {
        return ['xpath-10'];
    }

    /**
     * @param  array<string, string>|null  $namespaces
     */
    private function evaluateRaw(mixed $rootValue, string $selector, string $version, ?array $namespaces = null): mixed
    {
        if (!in_array($version, $this->supportedVersions(), true)) {
            throw SelectorEvaluationException::unsupportedXpathVersion($version, $this->supportedVersions());
        }

        if (strlen($selector) > $this->budget->maxXpathLength) {
            throw SelectorEvaluationException::xpathBudgetExceeded('xpathLength');
        }

        [$doc, $contextNode] = $this->coerceDocument($rootValue);
        $xp = new DOMXPath($doc);

        foreach ($namespaces ?? [] as $prefix => $uri) {
            $xp->registerNamespace($prefix, $uri);
        }

        $result = $this->evaluateExpression($xp, $selector, $contextNode);
        if ($result instanceof DOMNodeList && $result->length > $this->budget->maxResultNodes) {
            throw SelectorEvaluationException::xpathBudgetExceeded('resultNodes');
        }

        return $result;
    }

    private static function toXpathBoolean(mixed $result): bool
    {
        if ($result instanceof DOMNodeList) {
            return $result->length > 0;
        }

        return SelectorMatcher::evaluateFallback($result);
    }

    /**
     * @return array{0: DOMDocument, 1: DOMNode|null}
     */
    private function coerceDocument(mixed $rootValue): array
    {
        if ($rootValue instanceof DOMDocument) {
            self::assertNoDoctype($rootValue);

            return [$rootValue, null];
        }

        if ($rootValue instanceof DOMNode) {
            if ($rootValue->ownerDocument === null) {
                throw SelectorEvaluationException::xpathRequiresXml('/');
            }

            self::assertNoDoctype($rootValue->ownerDocument);

            return [$rootValue->ownerDocument, $rootValue];
        }

        if (!is_string($rootValue) || trim($rootValue) === '') {
            throw SelectorEvaluationException::xpathRequiresXml('/');
        }

        return [$this->parseXml($rootValue), null];
    }

    private function parseXml(string $xml): DOMDocument
    {
        if (strlen($xml) > $this->budget->maxXmlBytes) {
            throw SelectorEvaluationException::xpathBudgetExceeded('xmlBytes');
        }

        self::rejectDoctypeDeclarations($xml);

        $doc = new DOMDocument();
        $doc->substituteEntities = false;
        $doc->resolveExternals = false;
        $previous = libxml_use_internal_errors(true);
        libxml_clear_errors();

        try {
            if (!$doc->loadXML($xml, LIBXML_NONET)) {
                throw SelectorEvaluationException::xpathRequiresXml('/');
            }
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }

        self::assertNoDoctype($doc);

        return $doc;
    }

    private static function rejectDoctypeDeclarations(string $xml): void
    {
        $candidate = str_contains($xml, "\0") ? str_replace("\0", '', $xml) : $xml;

        if (preg_match('/<!\s*(?:DOCTYPE|ENTITY)\b/i', $candidate) === 1) {
            throw SelectorEvaluationException::xpathDoctypeForbidden();
        }
    }

    private static function assertNoDoctype(DOMDocument $doc): void
    {
        if ($doc->doctype !== null) {
            throw SelectorEvaluationException::xpathDoctypeForbidden();
        }
    }

    private function evaluateExpression(DOMXPath $xp, string $selector, ?DOMNode $contextNode): mixed
    {
        $warning = null;
        $prevLibxml = libxml_use_internal_errors(true);
        libxml_clear_errors();

        set_error_handler(static function (int $errno, string $message) use (&$warning): bool {
            if ($errno !== 0) {
                $warning ??= $message;
            }

            return true;
        });

        try {
            $result = $xp->evaluate($selector, $contextNode);
            $errors = libxml_get_errors();
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($prevLibxml);
            restore_error_handler();
        }

        if ($result === false && ($warning !== null || $errors !== [])) {
            $reason = $errors !== [] ? trim($errors[0]->message) : trim((string) $warning);
            throw SelectorEvaluationException::invalidXpath($selector, $reason);
        }

        return $result;
    }

    /**
     * @param  DOMNodeList<DOMNode>  $list
     * @return string|list<string|null>|null
     */
    private function extractNodeList(DOMNodeList $list): string|array|null
    {
        if ($list->length === 0) {
            return null;
        }

        if ($list->length === 1) {
            return $list->item(0)?->nodeValue;
        }

        $out = [];
        foreach ($list as $node) {
            $out[] = $node->nodeValue;
        }

        return $out;
    }
}
