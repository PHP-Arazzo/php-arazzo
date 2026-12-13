<?php

declare(strict_types=1);

namespace Alama\Arazzo\Expression\Criteria;

use Alama\Arazzo\Contracts\Data\EvaluationContext;
use Alama\Arazzo\Contracts\Interfaces\ExpressionInterface;
use Alama\Arazzo\Contracts\Spec\PayloadReplacement;
use Alama\Arazzo\Contracts\Spec\Step;
use Alama\Arazzo\Contracts\State\WorkflowContext;

/**
 * Applies a step's payload replacements to an array-shaped body.
 *
 * Two target forms (Arazzo 1.1 Payload Replacement Object):
 * - Selector targets declared via targetSelectorType (jsonpath/xpath) locate
 *   node(s) in the current body which are then overwritten with the value.
 * - JSON Pointer targets ("" or "/a/b", RFC 6901) write into the body directly.
 *
 * Shared by every protocol executor so replacement semantics stay identical
 * across HTTP, AsyncAPI and sub-workflow steps.
 *
 * @internal stays out of the advertised contract; not part of the public API surface
 */
final class PayloadReplacer
{
    /**
     * @param  array<array-key, mixed>  $body
     * @param  callable(PayloadReplacement): mixed|null  $resolveValue  invoked for each replacement (Expression evaluation etc.)
     * @return array<array-key, mixed>
     */
    public static function apply(
        ExpressionInterface $expression,
        Step $step,
        array $body,
        ?callable $resolveValue = null,
        ?WorkflowContext $context = null,
    ): array {
        $requestBody = $step->io->requestBody;
        if ($requestBody === null || $requestBody->replacements === []) {
            return $body;
        }

        foreach ($requestBody->replacements as $replacement) {
            $value = self::resolveValue($expression, $step, $replacement, $resolveValue, $context);

            if (self::isSelectorTarget($replacement)) {
                self::applySelectorTarget($body, $replacement, $value, $expression);

                continue;
            }

            if ($replacement->target === '' || str_starts_with($replacement->target, '/')) {
                self::setAtPointer($body, $replacement->target, $value);
            }
        }

        return $body;
    }

    /**
     * @param  callable(PayloadReplacement): mixed|null  $resolveValue
     */
    private static function resolveValue(
        ExpressionInterface $expression,
        Step $step,
        PayloadReplacement $replacement,
        ?callable $resolveValue,
        ?WorkflowContext $context,
    ): mixed {
        if ($resolveValue !== null) {
            return $resolveValue($replacement);
        }

        if ($context !== null) {
            return $expression->resolveValue($replacement->value, new EvaluationContext($context, $step));
        }

        return $replacement->value;
    }

    private static function isSelectorTarget(PayloadReplacement $replacement): bool
    {
        $type = self::selectorType($replacement);

        return $type === 'jsonpath' || $type === 'xpath';
    }

    /**
     * @return 'jsonpointer'|'jsonpath'|'xpath'|null
     */
    private static function selectorType(PayloadReplacement $replacement): ?string
    {
        $type = $replacement->selectorType();

        return $type !== null && in_array($type, ['jsonpointer', 'jsonpath', 'xpath'], true) ? $type : null;
    }

    /**
     * @return array{version?: ?string, namespaces?: ?array<string, string>}
     */
    private static function xpathOptions(PayloadReplacement $replacement): array
    {
        if (!is_array($replacement->targetSelectorType)) {
            return [];
        }

        $options = [];
        $version = $replacement->targetSelectorType['version'] ?? null;
        if (is_string($version) && $version !== '') {
            $options['version'] = $version;
        }

        $namespaces = $replacement->targetSelectorType['namespaces'] ?? null;
        if (is_array($namespaces)) {
            /** @var array<string, string> $filtered */
            $filtered = array_filter($namespaces, static fn (mixed $v, mixed $k): bool => is_string($k) && is_string($v), ARRAY_FILTER_USE_BOTH);
            $options['namespaces'] = $filtered;
        }

        return $options;
    }

    /**
     * @param  array<array-key, mixed>  $body
     */
    private static function applySelectorTarget(
        array &$body,
        PayloadReplacement $replacement,
        mixed $value,
        ExpressionInterface $expression,
    ): void {
        if (self::selectorType($replacement) === 'xpath') {
            (new XpathPayloadMutator())->replace(
                $body,
                $replacement->target,
                $value,
                $expression,
                self::xpathOptions($replacement),
            );

            return;
        }

        (new JsonPathMutator())->replace($body, $replacement->target, $value);
    }

    /**
     * Applies an RFC 6901 JSON Pointer write:
     * - "" replaces the root array when the resolved value is an array.
     * - Leading "/" is stripped via substr($target, 1) so "//a" addresses ['']['a'].
     * - Final "-" appends to list arrays and sets the literal "-" key on objects.
     *
     * @param  array<array-key, mixed>  $body
     */
    private static function setAtPointer(array &$body, string $target, mixed $value): void
    {
        if ($target === '') {
            if (is_array($value)) {
                $body = $value;
            }

            return;
        }

        $segments = explode('/', substr($target, 1));
        $lastIndex = count($segments) - 1;
        $current = &$body;

        foreach ($segments as $i => $segment) {
            $segment = str_replace(['~1', '~0'], ['/', '~'], $segment);

            if ($i === $lastIndex) {
                self::assignPointerLeaf($current, $segment, $value);

                return;
            }

            $current = &self::descendPointerSegment($current, $segment);
        }
    }

    /**
     * @param  array<array-key, mixed>  $current
     */
    private static function assignPointerLeaf(array &$current, string $segment, mixed $value): void
    {
        if ($segment === '-' && array_is_list($current)) {
            $current[] = $value;

            return;
        }

        $current[$segment] = $value;
    }

    /**
     * @param  array<array-key, mixed>  $current
     * @return array<array-key, mixed>
     */
    private static function &descendPointerSegment(array &$current, string $segment): array
    {
        if ($segment === '-' && array_is_list($current)) {
            $current[] = [];
            $last = array_key_last($current);
            /** @var array<array-key, mixed> $child */
            $child = &$current[$last];

            return $child;
        }

        if (!isset($current[$segment]) || !is_array($current[$segment])) {
            $current[$segment] = [];
        }

        return $current[$segment];
    }
}
