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
final class StepSuccessCriteriaConditionRule implements ValidationRuleInterface
{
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
        return 'step.success_criteria_condition';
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
            $this->checkCriterion($c, "{$field}[{$k}]", "{$basePath}/{$k}/condition", $errors);
        }
    }

    private function checkCriterion(SuccessCriterion $c, string $label, string $path, ErrorCollector $errors): void
    {
        $condition = trim($c->condition);
        if ($condition === '') {
            $errors->error($this->code(), "{$label}.condition must not be empty or whitespace.", $path);

            return;
        }

        $type = $c->type ?? CriterionType::Simple;
        if ($type !== CriterionType::Simple || preg_match('/(==|!=|<=|>=|<|>|\^=)/', $condition) === 1) {
            return;
        }

        $message = preg_match('/[^=!<>^]=([^=]|$)/', $condition) === 1
            ? "{$label}.condition uses invalid assignment operator '='. Use '==' for equality."
            : "{$label}.condition is missing a valid operator (==, !=, <, >, <=, >=, ^=).";
        $errors->error($this->code(), $message, $path);
    }
}
