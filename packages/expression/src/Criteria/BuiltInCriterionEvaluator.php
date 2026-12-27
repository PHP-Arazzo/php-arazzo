<?php

declare(strict_types=1);

namespace Alama\Arazzo\Expression\Criteria;

use Alama\Arazzo\Contracts\Data\EvaluationContext;
use Alama\Arazzo\Contracts\Interfaces\ExpressionInterface;
use Alama\Arazzo\Contracts\Spec\Enum\CriterionType;
use Alama\Arazzo\Contracts\Spec\Enum\ExpressionType;
use Alama\Arazzo\Contracts\Spec\SuccessCriterion;
use Alama\Arazzo\Contracts\Support\Regex\RegexBudgetGuard;
use Alama\Arazzo\Expression\Criteria\Condition\ConditionEvaluator;
use Alama\Arazzo\Expression\Criteria\Exceptions\CriterionEvaluationException;
use Alama\Arazzo\Expression\Internal\ScalarStringifier;
use Alama\Arazzo\Expression\Internal\SelectorMatcher;

/**
 * Evaluates the built-in criterion types against a root the caller has already
 * resolved.
 *
 * Selector, regex, and condition failures propagate so
 * {@see CriteriaEvaluator} can classify them into a
 * {@see CriterionResult}.
 *
 * Selector evaluation (JSONPath, XPath, JSON Pointer) is delegated through
 * {@see ExpressionInterface}. The engine is type-agnostic; new expression
 * types can be added via `#[AsSelectorPlugin]` implementations.
 *
 * @internal stays out of the advertised contract; not part of the public API surface
 */
final readonly class BuiltInCriterionEvaluator
{
    private SelectorMatcher $matcher;

    private RegexBudgetGuard $regexGuard;

    public function __construct(
        ExpressionInterface $expression,
        private ConditionEvaluator $conditionEvaluator,
        ?SelectorMatcher $matcher = null,
        ?RegexBudgetGuard $regexGuard = null,
    ) {
        $this->matcher = $matcher ?? new SelectorMatcher($expression);
        $this->regexGuard = $regexGuard ?? new RegexBudgetGuard();
    }

    public function evaluate(
        SuccessCriterion $criterion,
        CriterionType $type,
        mixed $root,
        EvaluationContext $context,
    ): bool {
        return match ($type) {
            CriterionType::Simple => $this->conditionEvaluator->evaluate($criterion->condition, $context),
            CriterionType::Regex => $this->evaluateRegex($criterion, $root),
            CriterionType::JsonPath => $this->evaluateJsonPath($criterion, $root),
            CriterionType::XPath => $this->evaluateXPath($criterion, $root),
        };
    }

    private function evaluateRegex(SuccessCriterion $criterion, mixed $root): bool
    {
        $matched = $this->regexGuard->matchPattern($criterion->condition, self::stringify($root));

        if ($matched === false) {
            throw CriterionEvaluationException::invalidRegex($criterion->condition);
        }

        return $matched === 1;
    }

    private function evaluateJsonPath(SuccessCriterion $criterion, mixed $root): bool
    {
        return $this->matcher->matches(
            ExpressionType::JsonPath,
            $criterion->condition,
            $root,
            $criterion->version,
        );
    }

    private function evaluateXPath(SuccessCriterion $criterion, mixed $root): bool
    {
        // The Arazzo default is xpath-31, which this engine implements via
        // Xpath31Evaluator (backed by DOMXPath for the XPath 1.0 subset).
        // A versionless criterion therefore runs as xpath-10; explicit
        // xpath-31 declarations are accepted; xpath-20/xpath-30 are refused
        // at validation time rather than failing here.
        $version = $criterion->version ?? 'xpath-10';

        return $this->matcher->matches(
            ExpressionType::XPath,
            $criterion->condition,
            $root,
            $version,
        );
    }

    private static function stringify(mixed $value): string
    {
        if (is_string($value)) {
            return $value;
        }

        if (is_scalar($value)) {
            return ScalarStringifier::stringify($value);
        }

        if (is_array($value) && !array_is_list($value)) {
            // Non-list arrays stringify as JSON for regex matching convenience.
            $encoded = json_encode($value);

            return $encoded === false ? '' : $encoded;
        }

        if (is_array($value)) {
            return implode(',', array_map(self::stringify(...), $value));
        }

        return '';
    }
}
