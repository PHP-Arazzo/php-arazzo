<?php

declare(strict_types=1);

namespace Alama\Arazzo\Runner\Preflight;

use Alama\Arazzo\Contracts\Spec\Action\FailureGotoAction;
use Alama\Arazzo\Contracts\Spec\Action\RetryAction;
use Alama\Arazzo\Contracts\Spec\Action\SubWorkflowFailureAction;
use Alama\Arazzo\Contracts\Spec\Action\SubWorkflowSuccessAction;
use Alama\Arazzo\Contracts\Spec\Action\SuccessGotoAction;
use Alama\Arazzo\Contracts\Spec\ArazzoDocument;
use Alama\Arazzo\Contracts\Spec\Reusable;
use Alama\Arazzo\Contracts\Spec\Workflow;

/**
 * Collects the transitively reachable workflow closure starting from a target workflow.
 *
 * @internal stays out of the advertised contract; not part of the public API surface
 */
final class WorkflowReachability
{
    /**
     * @return list<Workflow>
     */
    public static function collect(ArazzoDocument $document, Workflow $root): array
    {
        /** @var array<string, true> $visited */
        $visited = [$root->workflowId => true];
        /** @var list<Workflow> $reachable */
        $reachable = [];
        /** @var list<Workflow> $queue */
        $queue = [$root];

        while ($queue !== []) {
            $current = array_shift($queue);
            $reachable[] = $current;

            foreach (self::referencedWorkflowIds($document, $current) as $targetId) {
                if (isset($visited[$targetId])) {
                    continue;
                }

                $target = $document->findWorkflow($targetId);
                if ($target === null) {
                    continue;
                }

                $visited[$targetId] = true;
                $queue[] = $target;
            }
        }

        return $reachable;
    }

    /**
     * @return list<string>
     */
    private static function referencedWorkflowIds(ArazzoDocument $document, Workflow $workflow): array
    {
        $ids = [];

        foreach ($workflow->dependsOn as $dependency) {
            $ids[] = self::extractWorkflowIdFromReference($dependency) ?? $dependency;
        }

        foreach ([$workflow->successActions, $workflow->failureActions] as $actions) {
            array_push($ids, ...self::actionWorkflowIds($document, $actions));
        }

        foreach ($workflow->steps as $step) {
            if ($step->target->workflowId !== null && $step->target->workflowId !== '') {
                $ids[] = $step->target->workflowId;
            }

            foreach ($step->flow->dependsOn as $dependency) {
                $crossWorkflowId = self::extractWorkflowIdFromReference($dependency);
                if ($crossWorkflowId !== null) {
                    $ids[] = $crossWorkflowId;
                }
            }

            $stepActions = [$step->flow->onSuccess, $step->flow->onFailure, $step->flow->onTimeout, $step->flow->onCancel];
            foreach ($stepActions as $actions) {
                array_push($ids, ...self::actionWorkflowIds($document, $actions));
            }
        }

        return $ids;
    }

    /**
     * @param  iterable<object>  $actions
     * @return list<string>
     */
    private static function actionWorkflowIds(ArazzoDocument $document, iterable $actions): array
    {
        $ids = [];

        foreach ($actions as $action) {
            $resolved = $action instanceof Reusable
                ? $document->components->resolveReusableAction($action)
                : $action;

            $workflowId = self::actionTargetWorkflowId($resolved);
            if ($workflowId !== null) {
                $ids[] = $workflowId;
            }
        }

        return $ids;
    }

    private static function actionTargetWorkflowId(?object $action): ?string
    {
        if (
            $action instanceof SuccessGotoAction
            || $action instanceof FailureGotoAction
            || $action instanceof SubWorkflowSuccessAction
            || $action instanceof SubWorkflowFailureAction
            || $action instanceof RetryAction
        ) {
            return $action->workflowId !== null && $action->workflowId !== ''
                ? $action->workflowId
                : null;
        }

        return null;
    }

    private static function extractWorkflowIdFromReference(string $reference): ?string
    {
        if (!str_starts_with($reference, '$workflows.')) {
            return null;
        }

        $rest = substr($reference, strlen('$workflows.'));
        if ($rest === '') {
            return null;
        }

        $stepsPos = strpos($rest, '.steps.');
        if ($stepsPos !== false) {
            $workflowId = substr($rest, 0, $stepsPos);

            return $workflowId !== '' ? $workflowId : null;
        }

        $dotPos = strpos($rest, '.');
        $workflowId = $dotPos === false ? $rest : substr($rest, 0, $dotPos);

        return $workflowId !== '' ? $workflowId : null;
    }
}
