<?php

declare(strict_types=1);

namespace Alama\Arazzo\Expression\Plugins\Criterion;

use Alama\Arazzo\Contracts\Attributes\AsCriterionPlugin;
use Alama\Arazzo\Contracts\Interfaces\CriterionEvaluatorPluginInterface;
use Alama\Arazzo\Contracts\Interfaces\ExpressionInterface;
use Alama\Arazzo\Contracts\Spec\Enum\CriterionType;
use Alama\Arazzo\Contracts\Spec\Enum\ExpressionType;
use Alama\Arazzo\Contracts\Spec\Interfaces\WorkflowContextInterface;
use Alama\Arazzo\Contracts\Spec\Step;
use Alama\Arazzo\Contracts\Spec\SuccessCriterion;
use Alama\Arazzo\Expression\Internal\SelectorMatcher;

#[AsCriterionPlugin(CriterionType::JsonPath)]
final readonly class JsonPathCriterionPlugin implements CriterionEvaluatorPluginInterface
{
    private SelectorMatcher $matcher;

    public function __construct(
        ExpressionInterface $expression,
        ?SelectorMatcher $matcher = null,
    ) {
        $this->matcher = $matcher ?? new SelectorMatcher($expression);
    }

    public function name(): string
    {
        return 'jsonpath-criterion';
    }

    public function priority(): int
    {
        return 0;
    }

    public function supports(CriterionType|SuccessCriterion $criterion): bool
    {
        if ($criterion instanceof CriterionType) {
            return $criterion === CriterionType::JsonPath;
        }

        return $criterion->type === CriterionType::JsonPath;
    }

    public function evaluate(SuccessCriterion $criterion, mixed $context, Step $step, WorkflowContextInterface $workflowContext): bool
    {
        return $this->matcher->matches(
            ExpressionType::JsonPath,
            $criterion->condition,
            $context,
            $criterion->version,
        );
    }
}
