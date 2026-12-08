<?php

declare(strict_types=1);

namespace Alama\Arazzo\Document\Plugins\ValidationRule;

use Alama\Arazzo\Contracts\Attributes\AsValidationRulePlugin;
use Alama\Arazzo\Contracts\Interfaces\ValidationRuleInterface;
use Alama\Arazzo\Contracts\Spec\Action\RetryAction;
use Alama\Arazzo\Contracts\Spec\ArazzoDocument;
use Alama\Arazzo\Contracts\Spec\Step;
use Alama\Arazzo\Contracts\Spec\Workflow;
use Alama\Arazzo\Contracts\Validation\ErrorCollector;
use Alama\Arazzo\Contracts\Validation\SymbolTable;

/**
 * @internal stays out of the advertised contract; not part of the public API surface
 */
#[AsValidationRulePlugin]
final class ActionRetryLimitsRule implements ValidationRuleInterface
{
    public function check(ArazzoDocument $doc, SymbolTable $symbols, ErrorCollector $errors): void
    {
        foreach ($doc->workflows as $wi => $w) {
            $this->checkWorkflowFailureActions($w, $wi, $errors);
            foreach ($w->steps as $si => $s) {
                $this->checkStepFailureActions($s, $wi, $si, $errors);
            }
        }
    }

    /** @param  list<mixed>  $actions */
    private function checkRetryActions(array $actions, string $base, ErrorCollector $errors): void
    {
        foreach ($actions as $i => $a) {
            if (!$a instanceof RetryAction) {
                continue;
            }
            if ($a->retryAfter !== null && $a->retryAfter < 0) {
                $errors->error($this->code(), 'retryAfter must be >= 0.', "{$base}/{$i}/retryAfter");
            }
            if ($a->retryLimit !== null && $a->retryLimit < 0) {
                $errors->error($this->code(), 'retryLimit must be >= 0.', "{$base}/{$i}/retryLimit");
            }
        }
    }

    private function checkWorkflowFailureActions(Workflow $w, int $wi, ErrorCollector $errors): void
    {
        $this->checkRetryActions($w->failureActions->all(), "/workflows/{$wi}/failureActions", $errors);
    }

    private function checkStepFailureActions(Step $s, int $wi, int $si, ErrorCollector $errors): void
    {
        $this->checkRetryActions($s->flow->onFailure, "/workflows/{$wi}/steps/{$si}/onFailure", $errors);
    }

    public function code(): string
    {
        return 'action.retry_limits';
    }
}
