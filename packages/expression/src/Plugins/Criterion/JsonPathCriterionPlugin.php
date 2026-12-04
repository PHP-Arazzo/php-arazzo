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

#[AsCriterionPlugin(CriterionType::JsonPath)]
final readonly class JsonPathCriterionPlugin implements CriterionEvaluatorPluginInterface
{
    public function __construct(
        private ExpressionInterface $expression,
    ) {}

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
        // Delegate through the raw selector seam so version validation runs
        // consistently (failing fast even on non-array/object roots), while
        // valid versions over scalar roots return null -> false.
        $result = $this->expression->evaluateRawSelector(
            ExpressionType::JsonPath,
            $criterion->condition,
            $context,
            $criterion->version,
        );

        // Truthiness: non-empty array or non-false/non-null scalar
        if (is_array($result)) {
            return $result !== [];
        }

        return (bool) $result;
    }
}
