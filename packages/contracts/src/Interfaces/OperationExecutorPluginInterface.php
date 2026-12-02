<?php

declare(strict_types=1);

namespace Alama\Arazzo\Contracts\Interfaces;

use Alama\Arazzo\Contracts\Spec\ArazzoDocument;
use Alama\Arazzo\Contracts\Spec\Step;
use Alama\Arazzo\Contracts\Spec\StepExecutionOutcome;
use Alama\Arazzo\Contracts\State\WorkflowContext;

/**
 * Executes an Arazzo Step's Operation for one protocol.
 */
interface OperationExecutorPluginInterface
{
    public function name(): string;

    /**
     * Open protocol key implemented by this executor (e.g., 'http', 'soap',
     * 'rpc', 'asyncapi', or a custom third-party identifier such as 'graphql').
     */
    public function protocol(): string;

    /**
     * Whether this executor acts as a catch-all fallback checked after all
     * specific protocol executors (for example, generic HTTP/OpenAPI fallback).
     */
    public function isFallback(): bool;

    public function supports(Step $step, ArazzoDocument $document): bool;

    public function execute(Step $step, WorkflowContext $context, ArazzoDocument $document, string $executionId): StepExecutionOutcome;
}
