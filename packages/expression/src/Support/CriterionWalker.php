<?php

declare(strict_types=1);

namespace Alama\Arazzo\Expression\Support;

use Alama\Arazzo\Contracts\Spec\Action\FailureAction;
use Alama\Arazzo\Contracts\Spec\Action\SuccessAction;
use Alama\Arazzo\Contracts\Spec\ArazzoDocument;
use Alama\Arazzo\Contracts\Spec\Reusable;
use Alama\Arazzo\Contracts\Spec\Step;
use Alama\Arazzo\Contracts\Spec\SuccessCriterion;

/**
 * Walks every Criterion Object in an Arazzo document, yielding each criterion
 * keyed by its RFC 6901 JSON Pointer path.
 *
 * @internal stays out of the advertised contract; not part of the public API surface
 */
final class CriterionWalker
{
    /**
     * @return iterable<string, SuccessCriterion>
     */
    public function walk(ArazzoDocument $doc): iterable
    {
        foreach ($doc->workflows as $wi => $wf) {
            foreach ($wf->steps as $si => $step) {
                yield from $this->walkStep($step, "/workflows/{$wi}/steps/{$si}");
            }

            yield from $this->walkActions($wf->successActions->all(), "/workflows/{$wi}/successActions");
            yield from $this->walkActions($wf->failureActions->all(), "/workflows/{$wi}/failureActions");
        }

        yield from $this->walkActions($doc->components->successActions, '/components/successActions');
        yield from $this->walkActions($doc->components->failureActions, '/components/failureActions');
    }

    /**
     * @return iterable<string, SuccessCriterion>
     */
    private function walkStep(Step $step, string $basePath): iterable
    {
        yield from $this->walkCriteria($step->io->successCriteria, "{$basePath}/successCriteria");
        yield from $this->walkActions($step->flow->onSuccess, "{$basePath}/onSuccess");
        yield from $this->walkActions($step->flow->onFailure, "{$basePath}/onFailure");
        yield from $this->walkActions($step->flow->onTimeout, "{$basePath}/onTimeout");
        yield from $this->walkActions($step->flow->onCancel, "{$basePath}/onCancel");
    }

    /**
     * @param  array<int|string, SuccessAction|FailureAction|Reusable>  $actions
     * @return iterable<string, SuccessCriterion>
     */
    private function walkActions(array $actions, string $basePath): iterable
    {
        foreach ($actions as $key => $action) {
            if ($action instanceof Reusable) {
                continue;
            }

            $segment = self::escapePointerSegment((string) $key);
            yield from $this->walkCriteria($action->criteria, "{$basePath}/{$segment}/criteria");
        }
    }

    /**
     * @param  list<SuccessCriterion>  $criteria
     * @return iterable<string, SuccessCriterion>
     */
    private function walkCriteria(array $criteria, string $basePath): iterable
    {
        foreach ($criteria as $index => $criterion) {
            yield "{$basePath}/{$index}" => $criterion;
        }
    }

    private static function escapePointerSegment(string $segment): string
    {
        return str_replace(['~', '/'], ['~0', '~1'], $segment);
    }
}
