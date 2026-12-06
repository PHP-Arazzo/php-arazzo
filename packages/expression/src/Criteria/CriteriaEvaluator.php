<?php

declare(strict_types=1);

namespace Alama\Arazzo\Expression\Criteria;

use Alama\Arazzo\Contracts\Data\CriterionOutcome;
use Alama\Arazzo\Contracts\Data\CriterionReason;
use Alama\Arazzo\Contracts\Data\CriterionResult;
use Alama\Arazzo\Contracts\Data\CriterionResultCollection;
use Alama\Arazzo\Contracts\Data\EvaluationContext;
use Alama\Arazzo\Contracts\Exceptions\SelectorEvaluationException;
use Alama\Arazzo\Contracts\Interfaces\CriterionEvaluatorPluginInterface;
use Alama\Arazzo\Contracts\Interfaces\ExpressionInterface;
use Alama\Arazzo\Contracts\Spec\ArazzoDocument;
use Alama\Arazzo\Contracts\Spec\Enum\CriterionType;
use Alama\Arazzo\Contracts\Spec\Expression;
use Alama\Arazzo\Contracts\Spec\Interfaces\WorkflowContextInterface;
use Alama\Arazzo\Contracts\Spec\Step;
use Alama\Arazzo\Contracts\Spec\SuccessCriterion;
use Alama\Arazzo\Contracts\Support\Events\Dispatcher\NullEventDispatcher;
use Alama\Arazzo\Expression\Criteria\Condition\ConditionEvaluator;
use Alama\Arazzo\Expression\Criteria\Condition\ConditionSyntaxException;
use Alama\Arazzo\Expression\Criteria\Events\CriterionEvaluatedEvent;
use Alama\Arazzo\Expression\Criteria\Exceptions\CriterionEvaluationException;
use Alama\Arazzo\Expression\Criteria\Interfaces\CriteriaEvaluatorInterface;
use Alama\Arazzo\Expression\Criteria\Registries\CriterionEvaluatorRegistry;
use Alama\Arazzo\Expression\Internal\SelectorMatcher;
use Psr\EventDispatcher\EventDispatcherInterface;

/**
 * Evaluates success criteria and reports why each one reached its outcome.
 *
 * Every evaluation failure is deterministic: the boolean convenience methods
 * return `false` and the detailed API records `Error` with a machine-readable
 * reason. That includes a plugin that throws, which is reported as
 * `PluginError` instead of propagating; this is the one deliberate change from
 * the previous behaviour.
 *
 * Each evaluated criterion is emitted as a {@see CriterionEvaluatedEvent}
 * through the injected PSR-14 dispatcher so telemetry can observe outcomes
 * without pulling them back out of the return value.
 *
 * @internal stays out of the advertised contract; not part of the public API surface
 */
class CriteriaEvaluator implements CriteriaEvaluatorInterface
{
    private ConditionEvaluator $conditionEvaluator;

    private ?CriterionEvaluatorRegistry $criterionRegistry;

    private BuiltInCriterionEvaluator $builtIn;

    private EventDispatcherInterface $eventDispatcher;

    public function __construct(
        private ExpressionInterface $expression,
        ?ConditionEvaluator $conditionEvaluator = null,
        ?CriterionEvaluatorRegistry $criterionRegistry = null,
        ?EventDispatcherInterface $eventDispatcher = null,
        ?SelectorMatcher $selectorMatcher = null,
    ) {
        $this->conditionEvaluator = $conditionEvaluator ?? new ConditionEvaluator($expression);
        $this->criterionRegistry = $criterionRegistry;
        $this->builtIn = new BuiltInCriterionEvaluator(
            $this->expression,
            $this->conditionEvaluator,
            $selectorMatcher,
        );
        $this->eventDispatcher = $eventDispatcher ?? new NullEventDispatcher();
    }

    public function evaluateSuccessCriteria(Step $step, WorkflowContextInterface $context, ?ArazzoDocument $document = null): bool
    {
        // Default success behavior: an operation step without explicit criteria
        // passes on any 2xx response (community/spec-tooling convention).
        if ($step->isHttpOperation() && $step->io->successCriteria === []) {
            $steps = $context->getSteps();
            $stepData = $steps[$step->stepId] ?? null;
            $response = is_array($stepData) ? ($stepData['response'] ?? null) : null;

            return self::isSuccessStatusCode(is_array($response) ? ($response['statusCode'] ?? null) : null);
        }

        // A sub-workflow step without explicit criteria succeeds only when the
        // referenced child workflow completes successfully (Arazzo spec / OAI #648).
        if ($step->isSubWorkflow() && $step->io->successCriteria === []) {
            return self::hasSubWorkflowSucceeded($context, $step->stepId);
        }

        // A receive step succeeds by default only when a message actually
        // arrived. The resumer records that explicitly; a missing record or a
        // timeout record must not pass silently.
        if ($step->isReceiveAction() && $step->io->successCriteria === []) {
            return self::hasReceivedMessage($context, $step->stepId);
        }

        return $this->evaluateCriteria($step->io->successCriteria, $step, $context, $document)->criteriaMet();
    }

    /**
     * Evaluate criteria and report why each one reached its outcome.
     *
     * Short-circuits at the first criterion that is not `Passed`, so the last
     * result is the one that decided the outcome. Each evaluated criterion is
     * emitted as a {@see CriterionEvaluatedEvent}.
     *
     * @param  list<SuccessCriterion>  $criteria
     */
    public function evaluateCriteria(array $criteria, Step $step, WorkflowContextInterface $context, ?ArazzoDocument $document = null): CriterionResultCollection
    {
        $results = [];
        $evaluationContext = new EvaluationContext($context, $step, $document);

        foreach ($criteria as $criterion) {
            $result = $this->evaluateCriterion($criterion, $step, $evaluationContext);
            $results[] = $result;

            $this->eventDispatcher->dispatch(
                new CriterionEvaluatedEvent($result, $step->stepId, $document?->info->version ?? null),
            );

            if ($result->outcome !== CriterionOutcome::Passed) {
                break;
            }
        }

        return new CriterionResultCollection($results);
    }

    private function evaluateCriterion(
        SuccessCriterion $criterion,
        Step $step,
        EvaluationContext $evaluationContext,
    ): CriterionResult {
        $type = $criterion->type ?? CriterionType::Simple;

        if ($this->criterionRegistry !== null) {
            $plugin = $this->criterionRegistry->resolve($criterion);

            if ($plugin !== null) {
                return $this->evaluatePlugin($criterion, $plugin, $step, $evaluationContext);
            }
        }

        try {
            $root = $this->resolveRoot($criterion, $type, $evaluationContext);
        } catch (\Throwable $exception) {
            return self::error($criterion, CriterionReason::ContextUnresolved, $exception->getMessage());
        }

        try {
            $passed = $this->builtIn->evaluate($criterion, $type, $root, $evaluationContext);
        } catch (ConditionSyntaxException $exception) {
            return self::error($criterion, CriterionReason::SyntaxError, $exception->getMessage());
        } catch (\Throwable $exception) {
            return self::error($criterion, CriterionReason::SelectorError, $exception->getMessage());
        }

        return self::result($criterion, $passed);
    }

    private function evaluatePlugin(
        SuccessCriterion $criterion,
        CriterionEvaluatorPluginInterface $plugin,
        Step $step,
        EvaluationContext $evaluationContext,
    ): CriterionResult {
        try {
            $root = $this->criterionRoot($criterion, $evaluationContext);
        } catch (\Throwable $exception) {
            return self::error($criterion, CriterionReason::ContextUnresolved, $exception->getMessage());
        }

        try {
            $passed = $plugin->evaluate($criterion, $root, $step, $evaluationContext->getWorkflowContext());
        } catch (SelectorEvaluationException $exception) {
            return self::error($criterion, CriterionReason::SelectorError, $exception->getMessage());
        } catch (\Throwable $exception) {
            return self::error($criterion, CriterionReason::PluginError, $exception->getMessage());
        }

        return self::result($criterion, $passed);
    }

    /**
     * Resolve the value a criterion evaluates against. Simple conditions resolve
     * their own operands, so they need no root.
     *
     * @throws \RuntimeException when the criterion declares no context but needs one
     */
    private function resolveRoot(
        SuccessCriterion $criterion,
        CriterionType $type,
        EvaluationContext $evaluationContext,
    ): mixed {
        if ($type === CriterionType::Simple) {
            return null;
        }

        if ($type === CriterionType::Regex && $criterion->context === null) {
            throw CriterionEvaluationException::regexRequiresContext();
        }

        return $this->criterionRoot($criterion, $evaluationContext);
    }

    /**
     * The root a criterion applies to: its resolved `context` expression, or the
     * step's response body when no context is declared. Shared by the built-in
     * branch and the plugin dispatch so the two cannot drift.
     *
     * @throws \Throwable when the context expression cannot be evaluated or resolves to null
     */
    private function criterionRoot(
        SuccessCriterion $criterion,
        EvaluationContext $evaluationContext,
    ): mixed {
        if ($criterion->context === null) {
            return $this->responseBody($evaluationContext);
        }

        $root = $this->expression->evaluate(
            new Expression($criterion->context),
            $evaluationContext,
        );

        if ($root === null) {
            throw CriterionEvaluationException::nullContext($criterion->context);
        }

        return $root;
    }

    private function responseBody(EvaluationContext $evaluationContext): mixed
    {
        $stepId = $evaluationContext->getCurrentStepId();
        if ($stepId === null) {
            return [];
        }

        $response = $evaluationContext->stepResponse($stepId);

        return is_array($response) ? ($response['body'] ?? []) : [];
    }

    private static function hasSubWorkflowSucceeded(WorkflowContextInterface $context, string $stepId): bool
    {
        $record = $context->getSteps()[$stepId] ?? null;
        if (!is_array($record)) {
            return false;
        }

        $response = is_array($record['response'] ?? null) ? $record['response'] : [];
        if (($record['failureCategory'] ?? $response['failureCategory'] ?? null) !== null) {
            return false;
        }

        return self::isSuccessStatusCode($response['statusCode'] ?? $record['statusCode'] ?? null);
    }

    private static function hasReceivedMessage(WorkflowContextInterface $context, string $stepId): bool
    {
        $record = $context->getSteps()[$stepId] ?? null;

        return is_array($record) && ($record['messageReceived'] ?? false) === true;
    }

    private static function isSuccessStatusCode(mixed $statusCode): bool
    {
        if (is_int($statusCode)) {
            return $statusCode >= 200 && $statusCode < 300;
        }

        if (is_string($statusCode) && ctype_digit($statusCode)) {
            $code = (int) $statusCode;

            return $code >= 200 && $code < 300;
        }

        return false;
    }

    private static function result(SuccessCriterion $criterion, bool $passed): CriterionResult
    {
        return new CriterionResult(
            $criterion,
            $passed ? CriterionOutcome::Passed : CriterionOutcome::Failed,
            CriterionReason::Evaluated,
        );
    }

    private static function error(SuccessCriterion $criterion, CriterionReason $reason, string $message): CriterionResult
    {
        return new CriterionResult($criterion, CriterionOutcome::Error, $reason, $message);
    }
}
