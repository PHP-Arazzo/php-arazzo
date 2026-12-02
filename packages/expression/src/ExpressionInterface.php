<?php

declare(strict_types=1);

namespace Alama\Arazzo\Expression;

use Alama\Arazzo\Contracts\Interfaces\CriterionEvaluatorPluginInterface;
use Alama\Arazzo\Contracts\Interfaces\ExpressionEvaluatorPluginInterface;
use Alama\Arazzo\Contracts\Spec\ArazzoDocument;
use Alama\Arazzo\Contracts\Spec\Enum\ExpressionType;
use Alama\Arazzo\Contracts\Spec\Enum\SpecVersion;
use Alama\Arazzo\Contracts\Spec\Expression as SpecExpression;
use Alama\Arazzo\Contracts\Spec\Interfaces\WorkflowContextInterface;
use Alama\Arazzo\Contracts\Spec\PayloadReplacement;
use Alama\Arazzo\Contracts\Spec\Selector;
use Alama\Arazzo\Contracts\Spec\Step;
use Alama\Arazzo\Contracts\Spec\SuccessCriterion;
use Alama\Arazzo\Contracts\State\WorkflowContext;
use Alama\Arazzo\Expression\Criteria\Data\CriterionResultCollection;
use Alama\Arazzo\Expression\Criteria\Events\CriterionEvaluatedEvent;
use Alama\Arazzo\Expression\Data\EmbeddedSegment;
use Alama\Arazzo\Expression\Data\ExpressionReference;
use Alama\Arazzo\Expression\Exceptions\ExpressionSyntaxException;
use Alama\Arazzo\Expression\Exceptions\SelectorEvaluationException;
use Alama\Arazzo\Expression\Interfaces\EvaluationInputInterface;
use Alama\Arazzo\Expression\Interfaces\SelectorPluginInterface;
use Alama\Arazzo\Expression\Policy\InterpolationPolicy;

/**
 * Entry-point seam for Arazzo expression parsing, analysis, selector evaluation,
 * criteria evaluation, string interpolation, and payload replacement.
 */
interface ExpressionInterface
{
    /**
     * Parse an expression string. Returns null if valid, or the syntax exception if invalid.
     */
    public function parseExpression(string $raw): ?ExpressionSyntaxException;

    /**
     * Statically inspect what an expression references. Returns null on syntax error.
     */
    public function expressionReferences(string $raw): ?ExpressionReference;

    /**
     * Extract all runtime expressions embedded in a template string.
     *
     * Returns an array of bare expression strings (e.g., '$inputs.clientId').
     *
     * @return list<string>
     */
    public function extract(string $template): array;

    /**
     * Split a template string into ordered literal/expression segments with byte offsets.
     *
     * Each expression segment is validated with the same parser used for bare expressions.
     * The spec version selects the embedded-expression policy: 1.0.x is
     * prose-only and also accepts the legacy `${...}` spelling, while 1.1.x /
     * 1.2.x follow `embedded-expression = "{" expression "}"` and treat
     * `${...}` as literal text.
     *
     * @return list<EmbeddedSegment>
     *
     * @throws ExpressionSyntaxException on unterminated or invalid embedded expression
     */
    public function parseEmbedded(string $raw, SpecVersion $version = SpecVersion::V1_0): array;

    /**
     * Interpolate a template string by replacing embedded expressions with resolved values via a callback.
     *
     * @param  callable(string): mixed  $resolver  Receives bare expression (e.g., '$inputs.foo'), returns resolved value
     * @param  InterpolationPolicy|array{stringify?: (callable(mixed): string)|null}|null  $policy
     */
    public function interpolateTemplate(string $template, callable $resolver, InterpolationPolicy|array|null $policy = null): string;

    /**
     * Test if a string is a valid runtime expression.
     */
    public function test(string $raw): bool;

    /**
     * Evaluate an Arazzo expression against a run context.
     */
    public function evaluate(SpecExpression $expression, EvaluationInputInterface $context): mixed;

    /**
     * Resolve a step-level runtime value: a {@see SpecExpression}, a {@see Selector},
     * a string carrying Arazzo expression templates, or a plain value passed through.
     */
    public function resolveValue(mixed $value, WorkflowContextInterface $context, ?string $stepId = null): mixed;

    /**
     * Evaluate a list of success criteria against the current workflow step.
     *
     * Short-circuits at the first criterion that is not `Passed`. Each evaluated
     * criterion is emitted as a {@see CriterionEvaluatedEvent}.
     *
     * @param  list<SuccessCriterion>  $criteria
     */
    public function evaluateCriteria(array $criteria, Step $step, WorkflowContextInterface $context, ?ArazzoDocument $document = null): CriterionResultCollection;

    /**
     * Evaluate a step's declared success criteria (2xx default when applicable).
     */
    public function evaluateSuccessCriteria(Step $step, WorkflowContextInterface $context, ?ArazzoDocument $document = null): bool;

    /**
     * Evaluate a selector (JSONPath, JSON-pointer or XPath) against the workflow context.
     */
    public function evaluateSelector(Selector $selector, WorkflowContextInterface $context, string $stepId): mixed;

    /**
     * Interpolate {$...} expression references within a string against the workflow context.
     */
    public function interpolate(string $value, WorkflowContextInterface $context, string $stepId): string;

    /**
     * Apply a step's payload replacements to an array-shaped body.
     *
     * @param  array<array-key, mixed>  $body
     * @param  callable(PayloadReplacement): mixed|null  $resolveValue
     * @return array<array-key, mixed>
     */
    public function replacePayload(Step $step, array $body, ?callable $resolveValue = null, ?WorkflowContext $context = null): array;

    /**
     * Evaluate a raw JSONPath expression against data.
     *
     * @param  array<array-key, mixed>|object  $data
     */
    public function jsonPath(string $expression, array|object $data): mixed;

    /**
     * Resolve a JSON Pointer against an array-shaped document.
     *
     * @param  array<array-key, mixed>  $data
     */
    public function jsonPointer(array $data, ?string $pointer): mixed;

    /**
     * Evaluate a raw selector against data.
     *
     * @param  array<string, string>|null  $namespaces
     *
     * @throws SelectorEvaluationException on evaluation error or unsupported selector type
     */
    public function evaluateRawSelector(
        ExpressionType $type,
        string $expression,
        mixed $data,
        ?string $version = null,
        ?array $namespaces = null,
    ): mixed;

    /**
     * Evaluate an XPath expression against data.
     *
     * @param  array<string, string>|null  $namespaces
     *
     * @throws SelectorEvaluationException on evaluation error
     */
    public function xpath(
        string $expression,
        mixed $data,
        ?string $version = null,
        ?array $namespaces = null,
    ): mixed;

    /**
     * @return list<string> Supported version tokens for the given type, or [] if no plugin is registered.
     */
    public function supportedSelectorVersions(ExpressionType $type): array;

    /**
     * Immutably register or override a selector plugin on this instance.
     */
    public function withSelectorPlugin(SelectorPluginInterface $plugin, ?ExpressionType $type = null): static;

    /**
     * Immutably register or override an expression evaluator plugin on this instance.
     */
    public function withExpressionPlugin(ExpressionEvaluatorPluginInterface $plugin): static;

    /**
     * Immutably register or override a criterion evaluator plugin on this instance.
     */
    public function withCriterionPlugin(CriterionEvaluatorPluginInterface $plugin): static;
}
