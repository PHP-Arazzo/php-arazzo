<?php

declare(strict_types=1);

namespace Alama\Arazzo\Document\Plugins\ValidationRule;

use Alama\Arazzo\Contracts\Attributes\AsValidationRulePlugin;
use Alama\Arazzo\Contracts\Interfaces\ValidationRuleInterface;
use Alama\Arazzo\Contracts\Spec\Action\FailureAction;
use Alama\Arazzo\Contracts\Spec\Action\SuccessAction;
use Alama\Arazzo\Contracts\Spec\ArazzoDocument;
use Alama\Arazzo\Contracts\Spec\Enum\CriterionType;
use Alama\Arazzo\Contracts\Spec\Reusable;
use Alama\Arazzo\Contracts\Spec\SuccessCriterion;
use Alama\Arazzo\Contracts\Spec\Workflow;
use Alama\Arazzo\Contracts\Validation\ErrorCollector;
use Alama\Arazzo\Contracts\Validation\SymbolTable;

/**
 * @internal stays out of the advertised contract; not part of the public API surface
 */
#[AsValidationRulePlugin]
final class StepCriteriaTypeContextRule implements ValidationRuleInterface
{
    private const NEEDS_CONTEXT = [
        CriterionType::JsonPath,
        CriterionType::XPath,
        CriterionType::Regex,
    ];

    public function check(ArazzoDocument $doc, SymbolTable $symbols, ErrorCollector $errors): void
    {
        foreach ($doc->workflows as $wi => $w) {
            $this->checkWorkflow($w, (int) $wi, $errors);
        }

        $this->checkActions($doc->components->successActions, '/components/successActions', $errors);
        $this->checkActions($doc->components->failureActions, '/components/failureActions', $errors);
    }

    public function code(): string
    {
        return 'step.criteria_type_context';
    }

    private function checkWorkflow(Workflow $w, int $wi, ErrorCollector $errors): void
    {
        foreach ($w->steps as $si => $s) {
            $stepPath = "/workflows/{$wi}/steps/{$si}";
            $this->checkCriteria($s->io->successCriteria, 'successCriteria', "{$stepPath}/successCriteria", $errors);
            $this->checkActions($s->flow->onSuccess, "{$stepPath}/onSuccess", $errors);
            $this->checkActions($s->flow->onFailure, "{$stepPath}/onFailure", $errors);
        }

        $this->checkActions($w->successActions->all(), "/workflows/{$wi}/successActions", $errors);
        $this->checkActions($w->failureActions->all(), "/workflows/{$wi}/failureActions", $errors);
    }

    /**
     * @param  iterable<int|string, SuccessAction|FailureAction|Reusable>  $actions
     */
    private function checkActions(iterable $actions, string $basePath, ErrorCollector $errors): void
    {
        foreach ($actions as $key => $action) {
            if ($action instanceof SuccessAction || $action instanceof FailureAction) {
                $this->checkCriteria($action->criteria, 'criteria', "{$basePath}/{$key}/criteria", $errors);
            }
        }
    }

    /**
     * @param  iterable<int, SuccessCriterion>  $criteria
     */
    private function checkCriteria(iterable $criteria, string $field, string $basePath, ErrorCollector $errors): void
    {
        foreach ($criteria as $k => $c) {
            if ($c->type !== null && in_array($c->type, self::NEEDS_CONTEXT, true) && !$c->hasContext()) {
                $errors->error(
                    $this->code(),
                    "{$field}[{$k}] type '{$c->type->value}' requires a context expression.",
                    "{$basePath}/{$k}/context",
                );
            }
        }
    }
}
