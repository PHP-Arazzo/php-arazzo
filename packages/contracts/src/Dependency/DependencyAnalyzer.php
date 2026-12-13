<?php

declare(strict_types=1);

namespace Alama\Arazzo\Contracts\Dependency;

use Alama\Arazzo\Contracts\Spec\Enum\StepStatus;
use Alama\Arazzo\Contracts\Spec\Step;
use Alama\Arazzo\Contracts\State\WorkflowContext;

/**
 * @internal stays out of the advertised contract; used internally by the contracts package.
 */
class DependencyAnalyzer
{
    public function __construct(
        private DependencyGraph $graph,
    ) {}

    /**
     * @return Step[]
     */
    public function getRunnableSteps(WorkflowContext $context): array
    {
        $runnable = [];
        $skipped = $context->getSkippedSteps();

        foreach ($this->graph->getTopologicalOrder() as $stepId) {
            if (in_array($stepId, $skipped, true)) {
                continue;
            }

            $step = $this->graph->getStepsById()[$stepId];
            $status = $context->getStepStatus($step->stepId);

            // A step is only runnable if it hasn't been executed yet (null) or has been reset (Pending)
            if ($status !== null && $status !== StepStatus::Pending) {
                continue;
            }

            $dependencies = $this->graph->getEffectiveDependencies($step->stepId);

            // If no dependencies, it's runnable
            if ($dependencies === []) {
                $runnable[] = $step;

                continue;
            }

            // Check if all dependencies are completed (succeeded)
            $dependenciesMet = true;
            foreach ($dependencies as $dependencyId) {
                if ($context->getStepStatus($dependencyId) !== StepStatus::Succeeded) {
                    $dependenciesMet = false;
                    break;
                }
            }

            if ($dependenciesMet) {
                $runnable[] = $step;
            }
        }

        return $runnable;
    }
}
