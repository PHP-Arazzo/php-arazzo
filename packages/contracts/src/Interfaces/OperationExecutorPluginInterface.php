<?php

declare(strict_types=1);

namespace Alama\Arazzo\Contracts\Interfaces;

use Alama\Arazzo\Contracts\Spec\ArazzoDocument;
use Alama\Arazzo\Contracts\Spec\Enum\OperationProtocol;
use Alama\Arazzo\Contracts\Spec\Step;
use Alama\Arazzo\Contracts\Spec\StepExecutionOutcome;
use Alama\Arazzo\Contracts\State\WorkflowContext;

/**
 * Executes an Arazzo Step's Operation for one protocol.
 */
interface OperationExecutorPluginInterface extends PluginInterface
{
    /**
     * Canonical protocol slot for registry precedence ordering, or null for
     * custom unpinned executors (which take precedence over built-in protocols).
     */
    public function protocol(): ?OperationProtocol;

    public function supports(Step $step, ArazzoDocument $document): bool;

    public function execute(Step $step, WorkflowContext $context, ArazzoDocument $document, string $executionId): StepExecutionOutcome;
}
