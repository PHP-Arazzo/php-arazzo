<?php

declare(strict_types=1);

namespace Alama\Arazzo\Contracts\Exceptions;

use Alama\Arazzo\Contracts\Support\Exceptions\ArazzoException;

final class SelectorEvaluationException extends ArazzoException
{
    /** @param list<string> $supported */
    public static function unsupportedXpathVersion(string $requested, array $supported, string $location = '/'): self
    {
        $list = implode(', ', $supported);

        return new self(
            "Requested XPath version '{$requested}' not supported by bound XpathEvaluator (supports: {$list}). Bind a custom XpathEvaluator to enable it.",
            $location,
            'selector.unsupported_xpath_version',
        );
    }

    /** @param list<string> $supported */
    public static function unsupportedJsonPathVersion(string $requested, array $supported, string $location = '/'): self
    {
        $list = implode(', ', $supported);

        return new self(
            "Requested JSONPath version '{$requested}' not supported by JSONPath evaluator (supports: {$list}).",
            $location,
            'selector.unsupported_jsonpath_version',
        );
    }

    public static function xpathRequiresXml(string $pointer): self
    {
        return new self(
            'XPath selector requires XML string or DOMNode input; got non-XML value.',
            $pointer,
            'selector.xpath_requires_xml',
        );
    }

    public static function invalidXpath(string $selector, string $reason = '', string $location = '/'): self
    {
        $suffix = $reason !== '' ? ": {$reason}" : '';

        return new self(
            "Invalid XPath expression '{$selector}'{$suffix}",
            $location,
            'selector.invalid_xpath',
        );
    }

    public static function jsonPathBudgetExceeded(string $limitName, string $location = '/'): self
    {
        return new self(
            "JSONPath evaluation exceeded budget '{$limitName}'. Evaluation stopped to prevent unbounded cost.",
            $location,
            'expression.jsonpath_budget',
        );
    }

    public static function xpathBudgetExceeded(string $limitName, string $location = '/'): self
    {
        return new self(
            "XPath evaluation exceeded budget '{$limitName}'. Evaluation stopped to prevent unbounded cost.",
            $location,
            'expression.xpath_budget',
        );
    }

    public static function xpathDoctypeForbidden(string $location = '/'): self
    {
        return new self(
            'XML payload contains forbidden DOCTYPE or ENTITY declaration.',
            $location,
            'selector.xpath_doctype_forbidden',
        );
    }

    public static function noPluginRegistered(string $type, string $location = ''): self
    {
        return new self(
            "No selector plugin registered for type '{$type}'.",
            $location,
            'selector.no_plugin',
        );
    }

    public static function atLocation(self $previous, string $location): self
    {
        return new self($previous->getMessage(), $location, $previous->codeId, $previous);
    }
}
