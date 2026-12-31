<?php

declare(strict_types=1);

namespace Alama\Arazzo\Runner\Async;

use Alama\Arazzo\Contracts\Interfaces\DocumentInterface;
use Alama\Arazzo\Contracts\Interfaces\ExpressionInterface;
use Alama\Arazzo\Contracts\Spec\ArazzoDocument;
use Alama\Arazzo\Contracts\Spec\Enum\ExecutionStatus;
use Alama\Arazzo\Contracts\Spec\Enum\StepStatus;
use Alama\Arazzo\Contracts\Spec\Workflow;
use Alama\Arazzo\Contracts\State\ExecutionState;
use Alama\Arazzo\Contracts\State\WorkflowContext;
use Alama\Arazzo\Contracts\Validation\ValidationResult;
use Alama\Arazzo\Runner\Data\ExecuteStepJob;
use Alama\Arazzo\Runner\Events\RunCompletedEvent;
use Alama\Arazzo\Runner\Events\RunStartedEvent;
use Alama\Arazzo\Runner\Exceptions\ExecutionError;
use Alama\Arazzo\Runner\Exceptions\PreflightFailureException;
use Alama\Arazzo\Runner\Exceptions\UnknownWorkflowException;
use Alama\Arazzo\Runner\Execution\Data\AsyncConfig;
use Alama\Arazzo\Runner\Execution\Data\RunControlFlow;
use Alama\Arazzo\Runner\Execution\SourcePolicyResolver;
use Alama\Arazzo\Runner\Execution\SubWorkflowStepExecutor;
use Alama\Arazzo\Runner\Policy\ExecutionPolicy;
use Alama\Arazzo\Runner\Preflight\Preflight;
use Alama\Arazzo\Runner\Registries\OperationExecutorRegistry;
use Alama\Arazzo\Runner\Sync\StepExecutor;
use Alama\Arazzo\Runner\Sync\WorkflowEngine;
use Alama\Arazzo\Runner\Sync\WorkflowExecutor;

/**
 * Assembles the durable/async worker, correlation resumer, and start/resume
 * operations from {@see AsyncConfig}.
 *
 * @internal stays out of the advertised contract; not part of the public API surface
 */
final class AsyncExecutionGraphAssembler
{
    public function __construct(
        private readonly DocumentInterface $document,
        private readonly ExpressionInterface $expression,
        private readonly AsyncConfig $config,
    ) {}

    /**
     * @param  array<string, mixed>  $inputs
     */
    public function start(
        ArazzoDocument $document,
        string $workflowId,
        array $inputs = [],
        ?string $executionId = null,
        ?string $definitionId = null,
    ): string {
        $workflow = $document->findWorkflow($workflowId) ?? throw UnknownWorkflowException::forId($workflowId);
        (new SourcePolicyResolver())->validate($document, $this->config->options->policy);
        $inputs = $this->runStartPreflight($document, $workflow, $inputs);

        $executionId ??= bin2hex(random_bytes(8));
        $resolvedDefId = $this->resolveDefinitionId($document, $definitionId);
        $store = $this->store();
        $deadline = $this->deadline($store);
        $startedAt = $deadline->nowTimestamp();

        $store->markStarted($executionId, $resolvedDefId, $workflowId);

        $context = (new WorkflowContext(
            definitionId: $resolvedDefId,
            inputs: $inputs,
            workflowId: $workflowId,
            executionId: $executionId,
            workflowCallStack: [$workflowId],
        ))->withWorkflowData($workflowId, ['inputs' => $inputs]);

        $this->persistWithStart($store, $executionId, $context, $startedAt);

        $depRunner = new AsyncDependencyRunner($this, $this->config, $deadline);
        $context = $depRunner->runPrerequisites($document, $workflow, $context, $startedAt);
        if ($context === null) {
            return $executionId;
        }

        $this->persistWithStart($store, $executionId, $context, $startedAt);
        $this->emitRunStarted($executionId, $workflowId, $resolvedDefId, $inputs);

        $firstStep = $workflow->firstStep();
        if ($firstStep === null) {
            $this->completeEmptyWorkflow($store, $workflow, $context, $executionId, $startedAt);

            return $executionId;
        }

        $this->config->ports->queueDriver->dispatch(new ExecuteStepJob($firstStep, $context));

        return $executionId;
    }

    public function resume(ArazzoDocument $document, string $executionId): void
    {
        $store = $this->store();
        $persisted = $store->loadState($executionId);
        if ($persisted === null) {
            throw ExecutionError::stateMissing($executionId);
        }

        $workflowId = is_string($persisted['workflowId'] ?? null) ? $persisted['workflowId'] : '';
        $workflow = $document->findWorkflow($workflowId) ?? throw UnknownWorkflowException::forId($workflowId);

        $this->deadline($store)->failIfExceeded(
            $executionId,
            $workflowId,
            $this->config->options->policy->executionTimeout(),
        );

        $definitionId = is_string($persisted['definitionId'] ?? null) ? $persisted['definitionId'] : $workflowId;
        $store->markStarted($executionId, $definitionId, $workflowId);

        $context = WorkflowContext::fromPersisted($persisted, $executionId);

        foreach ($workflow->steps as $step) {
            if ($context->getStepStatus($step->stepId) !== StepStatus::Succeeded) {
                $this->config->ports->queueDriver->dispatch(new ExecuteStepJob($step, $context));

                return;
            }
        }
    }

    public function handleStep(ExecuteStepJob $job): void
    {
        $store = $this->store();
        $this->deadline($store)->failIfExceeded(
            $job->executionId(),
            (string) $job->context->getWorkflowId(),
            $this->config->options->policy->executionTimeout(),
        );

        $this->buildWorker()->handle($job);
    }

    public function buildWorker(): StepExecutionWorker
    {
        $workflowEngine = $this->workflowEngine();
        $preflight = $this->preflight();
        $registry = $this->executorRegistry($workflowEngine, $preflight);

        $controlFlow = new RunControlFlow(
            workflowEngine: $workflowEngine,
            queueDriver: $this->config->ports->queueDriver,
            observability: $this->config->options->observability,
            policy: $this->config->options->policy,
            preflight: $preflight,
        );

        return new StepExecutionWorker(
            $this->config->ports->withStore($this->store()),
            $this->expression,
            $registry,
            $controlFlow,
        );
    }

    public function buildResumer(): CorrelationResumer
    {
        $workflowEngine = $this->workflowEngine();
        $preflight = $this->preflight();
        $workflowExecutor = $this->workflowExecutor($workflowEngine, $preflight);
        $store = $this->store();

        $controlFlow = new RunControlFlow(
            workflowEngine: $workflowEngine,
            queueDriver: $this->config->ports->queueDriver,
            observability: $this->config->options->observability,
            policy: $this->config->options->policy,
            preflight: $preflight,
        );

        $invoker = new SubWorkflowInvoker(
            $this->config->ports->definitions,
            $workflowExecutor,
            $this->expression,
        );

        $outcomeHandler = new StepOutcomeHandler(
            $store,
            $controlFlow,
            $invoker,
            $this->expression,
        );

        return new CorrelationResumer(
            $this->config->ports->withStore($store),
            $this->expression,
            $outcomeHandler,
            $this->config->options->observability,
        );
    }

    public function buildDependencyExecutor(ExecutionPolicy $policy): WorkflowExecutor
    {
        $workflowEngine = new WorkflowEngine(
            $this->expression,
            maxRetryAttempts: $policy->retryPolicy,
        );
        $graphRegistry = OperationExecutorRegistry::make()->snapshot($this->config->options->executors);
        $workflowExecutor = $this->buildWorkflowExecutor($graphRegistry, $workflowEngine, null, $policy);
        $graphRegistry->setSubWorkflow(new SubWorkflowStepExecutor($workflowExecutor, $this->expression));

        return $workflowExecutor;
    }

    /**
     * @param  array<string, mixed>  $inputs
     * @return array<string, mixed>
     */
    private function runStartPreflight(ArazzoDocument $document, Workflow $workflow, array $inputs): array
    {
        if (!$this->config->options->policy->preflight) {
            return $inputs;
        }

        $errors = [];
        $warnings = [];

        $inputsSchema = $workflow->inputs;
        if (is_array($inputsSchema) && $inputsSchema !== []) {
            $inputResult = $this->document->validateInputs($document, $workflow->workflowId, $inputs);
            if (!$inputResult->isValid()) {
                $errors = [...$errors, ...$inputResult->errors];
                $warnings = [...$warnings, ...$inputResult->warnings];
            } elseif ($inputResult->inputs !== []) {
                $inputs = $inputResult->inputs;
            }
        }

        $preflight = $this->preflight();
        if ($preflight !== null) {
            $preflightResult = $preflight->validateWorkflow($document, $workflow);
            $errors = [...$errors, ...$preflightResult->errors];
            $warnings = [...$warnings, ...$preflightResult->warnings];
        }

        if ($errors !== []) {
            throw PreflightFailureException::fromResult(new ValidationResult($document, $errors, $warnings));
        }

        return $inputs;
    }

    private function resolveDefinitionId(ArazzoDocument $document, ?string $definitionId): string
    {
        if ($definitionId !== null && $this->config->ports->definitions->find($definitionId) !== null) {
            return $definitionId;
        }

        return $this->config->ports->definitions->save($document, $definitionId);
    }

    private function workflowEngine(): WorkflowEngine
    {
        return new WorkflowEngine(
            $this->expression,
            maxRetryAttempts: $this->config->options->policy->retryPolicy,
        );
    }

    private function preflight(): ?Preflight
    {
        if (!$this->config->options->policy->preflight || $this->config->options->executors === []) {
            return null;
        }

        return new Preflight($this->executorRegistry($this->workflowEngine(), null));
    }

    private function executorRegistry(WorkflowEngine $workflowEngine, ?Preflight $preflight): OperationExecutorRegistry
    {
        $graphRegistry = OperationExecutorRegistry::make()->snapshot($this->config->options->executors);

        $workflowExecutor = $this->buildWorkflowExecutor($graphRegistry, $workflowEngine, $preflight);
        $graphRegistry->setSubWorkflow(new SubWorkflowStepExecutor($workflowExecutor, $this->expression));

        return $graphRegistry;
    }

    private function workflowExecutor(WorkflowEngine $workflowEngine, ?Preflight $preflight): WorkflowExecutor
    {
        $graphRegistry = OperationExecutorRegistry::make()->snapshot($this->config->options->executors);
        $workflowExecutor = $this->buildWorkflowExecutor($graphRegistry, $workflowEngine, $preflight);
        $graphRegistry->setSubWorkflow(new SubWorkflowStepExecutor($workflowExecutor, $this->expression));

        return $workflowExecutor;
    }

    private function buildWorkflowExecutor(
        OperationExecutorRegistry $graphRegistry,
        WorkflowEngine $workflowEngine,
        ?Preflight $preflight,
        ?ExecutionPolicy $policy = null,
    ): WorkflowExecutor {
        $resolvedPolicy = $policy ?? $this->config->options->policy;
        $stepExecutor = new StepExecutor(
            expression: $this->expression,
            executors: $graphRegistry,
            outputExtractor: $this->config->ports->outputExtractor,
            policy: $resolvedPolicy,
        );

        return new WorkflowExecutor(
            stepExecutor: $stepExecutor,
            workflowEngine: $workflowEngine,
            events: $this->config->options->observability,
            preflight: $preflight,
            document: $resolvedPolicy->preflight ? $this->document : null,
        );
    }

    private function store(): AsyncRunStore
    {
        $store = $this->config->ports->store;

        return $store instanceof AsyncRunStore
            ? $store
            : new AsyncRunStore($store, $this->config->options->observability->clock);
    }

    private function deadline(AsyncRunStore $store): AsyncExecutionDeadline
    {
        $obs = $this->config->options->observability;

        return new AsyncExecutionDeadline($store, $obs->clock, $obs->events, $obs->logger);
    }

    private function persistWithStart(
        AsyncRunStore $store,
        string $executionId,
        WorkflowContext $context,
        float $startedAt,
    ): void {
        $payload = [...$context->toArray(), AsyncExecutionDeadline::STARTED_AT_KEY => $startedAt];
        $store->saveState($executionId, $payload, $this->config->options->policy->stateTtlSeconds);
    }

    /**
     * @param  array<string, mixed>  $inputs
     */
    private function emitRunStarted(
        string $executionId,
        string $workflowId,
        string $definitionId,
        array $inputs,
    ): void {
        $obs = $this->config->options->observability;
        $obs->logger->info('Workflow execution started.', [
            'executionId' => $executionId,
            'workflowId' => $workflowId,
        ]);
        $obs->events->dispatch(new RunStartedEvent(
            $executionId,
            $workflowId,
            $definitionId,
            $inputs,
            $obs->clock->now(),
        ));
    }

    private function completeEmptyWorkflow(
        AsyncRunStore $store,
        Workflow $workflow,
        WorkflowContext $context,
        string $executionId,
        float $startedAt,
    ): void {
        $outputs = $this->workflowEngine()->evaluateWorkflowOutputs($workflow, ExecutionState::fromContext($context));
        $finalContext = $context->withWorkflowData($workflow->workflowId, ['outputs' => $outputs]);
        $this->persistWithStart($store, $executionId, $finalContext, $startedAt);
        $store->markCompleted($executionId, ExecutionStatus::Succeeded);

        $obs = $this->config->options->observability;
        $obs->events->dispatch(new RunCompletedEvent(
            $executionId,
            $workflow->workflowId,
            $outputs,
            $obs->clock->now(),
        ));
    }
}
