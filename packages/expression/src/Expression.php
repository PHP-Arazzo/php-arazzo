<?php

declare(strict_types=1);

namespace Alama\Arazzo\Expression;

use Alama\Arazzo\Contracts\Spec\ArazzoDocument;
use Alama\Arazzo\Contracts\Spec\Enum\ExpressionType;
use Alama\Arazzo\Contracts\Spec\Enum\SpecVersion;
use Alama\Arazzo\Contracts\Spec\Expression as SpecExpression;
use Alama\Arazzo\Contracts\Spec\Interfaces\WorkflowContextInterface;
use Alama\Arazzo\Contracts\Spec\Selector;
use Alama\Arazzo\Contracts\Spec\Step;
use Alama\Arazzo\Contracts\State\WorkflowContext;
use Alama\Arazzo\Contracts\Support\Events\Dispatcher\NullEventDispatcher;
use Alama\Arazzo\Expression\Criteria\CriteriaEvaluator;
use Alama\Arazzo\Expression\Criteria\Data\CriterionResultCollection;
use Alama\Arazzo\Expression\Criteria\PayloadReplacer;
use Alama\Arazzo\Expression\Criteria\Registries\CriterionEvaluatorRegistry;
use Alama\Arazzo\Expression\Criteria\Registries\ExpressionEvaluatorRegistry;
use Alama\Arazzo\Expression\Criteria\StringInterpolator;
use Alama\Arazzo\Expression\Data\EmbeddedSegment;
use Alama\Arazzo\Expression\Data\EvaluationContext;
use Alama\Arazzo\Expression\Data\ExpressionReference;
use Alama\Arazzo\Expression\Exceptions\ExpressionSyntaxException;
use Alama\Arazzo\Expression\Exceptions\SelectorEvaluationException;
use Alama\Arazzo\Expression\Interfaces\EvaluationInputInterface;
use Alama\Arazzo\Expression\Policy\InterpolationPolicy;
use Alama\Arazzo\Expression\Registries\SelectorPluginRegistry;
use Psr\EventDispatcher\EventDispatcherInterface;

/**
 * Unified public entry point for Arazzo expression parsing, reference projection,
 * selector evaluation, criteria evaluation, string interpolation, and payload replacement.
 *
 * PHPMD counts the unified facade's public methods and collaborator coupling
 * (TooManyPublicMethods, CouplingBetweenObjects). That is the facade's intended
 * surface — hiding parsing, evaluation, selectors, criteria, interpolation, and
 * payload replacement behind one entry point (ADR-007, ADR-019, #260).
 */
final readonly class Expression implements ExpressionInterface
{
    private ExpressionDependencyProvider $provider;

    private ExpressionEvaluatorRegistry $expressionRegistry;

    private CriteriaEvaluator $criteriaEvaluator;

    private StringInterpolator $stringInterpolator;

    public function __construct(
        ?ExpressionEvaluatorRegistry $expressionRegistry = null,
        ?CriterionEvaluatorRegistry $criterionRegistry = null,
        ?EventDispatcherInterface $eventDispatcher = null,
    ) {
        $this->provider = new ExpressionDependencyProvider();
        $this->expressionRegistry = $expressionRegistry ?? ExpressionEvaluatorRegistry::create($this);
        $criteriaRegistry = $criterionRegistry ?? CriterionEvaluatorRegistry::create($this);
        $dispatcher = $eventDispatcher ?? new NullEventDispatcher();

        $this->criteriaEvaluator = new CriteriaEvaluator(
            $this,
            null,
            $criteriaRegistry,
            $dispatcher,
        );
        $this->stringInterpolator = new StringInterpolator($this);
    }

    public static function create(?EventDispatcherInterface $eventDispatcher = null): self
    {
        return new self(eventDispatcher: $eventDispatcher);
    }

    public function parseExpression(string $raw): ?ExpressionSyntaxException
    {
        $result = $this->provider->getParser()->parseOrError($raw);

        return $result instanceof ExpressionSyntaxException ? $result : null;
    }

    public function expressionReferences(string $raw): ?ExpressionReference
    {
        $result = $this->provider->getParser()->parseOrError($raw);

        return $result instanceof ExpressionSyntaxException ? null : $this->provider->getParser()->projectReferences($raw);
    }

    public function extract(string $template): array
    {
        return $this->provider->getInterpolator()->extract($template);
    }

    /**
     * @return list<EmbeddedSegment>
     */
    public function parseEmbedded(string $raw, SpecVersion $version = SpecVersion::V1_0): array
    {
        return $this->provider->getEmbeddedExpressionSplitter()->split($raw, $version);
    }

    public function interpolateTemplate(string $template, callable $resolver, InterpolationPolicy|array|null $policy = null): string
    {
        if (is_array($policy)) {
            return $this->provider->getInterpolator()->interpolate($template, $resolver, $policy);
        }

        return $this->provider->getInterpolator()->interpolateWithPolicy($template, $resolver, $policy);
    }

    public function test(string $raw): bool
    {
        return $this->provider->getInterpolator()->test($raw);
    }

    public function evaluate(SpecExpression $expression, EvaluationInputInterface $context): mixed
    {
        $plugin = $this->expressionRegistry->resolve($expression);
        if ($plugin !== null) {
            return $plugin->evaluate($expression, $context);
        }

        return $this->provider->getExpressionEvaluator()->evaluate($expression, $context);
    }

    public function resolveValue(mixed $value, WorkflowContextInterface $context, ?string $stepId = null): mixed
    {
        if ($value instanceof Selector) {
            return $this->evaluateSelector($value, $context, $stepId ?? '');
        }

        if ($value instanceof SpecExpression) {
            return $this->evaluate($value, new EvaluationContext($context, $stepId));
        }

        if (!is_string($value)) {
            return $value;
        }

        if ($stepId === null) {
            $stepId = '';
        }

        // Arazzo values may spell a runtime expression either `{$...}` or
        // `${...}`, anywhere in the string; the interpolator understands both.
        if (str_contains($value, '{$') || str_contains($value, '${')) {
            return $this->interpolate($value, $context, $stepId);
        }

        // A whole value may instead be a bare runtime expression (`$inputs.x`).
        // A bare `$` carries no closing delimiter, so it is only meaningful
        // when it is the entire value.
        if (preg_match('/^\$[A-Za-z]/', $value) === 1 && !str_contains($value, ' ')) {
            return $this->interpolate('{'.$value.'}', $context, $stepId);
        }

        return $value;
    }

    public function evaluateCriteria(array $criteria, Step $step, WorkflowContextInterface $context, ?ArazzoDocument $document = null): CriterionResultCollection
    {
        return $this->criteriaEvaluator->evaluateCriteria($criteria, $step, $context, $document);
    }

    public function evaluateSuccessCriteria(Step $step, WorkflowContextInterface $context, ?ArazzoDocument $document = null): bool
    {
        return $this->criteriaEvaluator->evaluateSuccessCriteria($step, $context, $document);
    }

    public function evaluateSelector(Selector $selector, WorkflowContextInterface $context, string $stepId): mixed
    {
        return $this->provider->getSelectorEvaluator()->evaluate($selector, $context, $stepId);
    }

    public function interpolate(string $value, WorkflowContextInterface $context, string $stepId): string
    {
        return $this->stringInterpolator->interpolate($value, $context, $stepId);
    }

    public function replacePayload(Step $step, array $body, ?callable $resolveValue = null, ?WorkflowContext $context = null): array
    {
        return PayloadReplacer::apply($this, $step, $body, $resolveValue, $context);
    }

    public function jsonPath(string $expression, array|object $data): mixed
    {
        return $this->provider->getJsonPathEvaluator()->evaluate($expression, $data);
    }

    public function jsonPointer(array $data, ?string $pointer): mixed
    {
        return JsonPointer::resolve($data, $pointer);
    }

    public function evaluateRawSelector(
        ExpressionType $type,
        string $expression,
        mixed $data,
        ?string $version = null,
        ?array $namespaces = null,
    ): mixed {
        $plugin = SelectorPluginRegistry::create()->get($type);

        if ($plugin === null) {
            throw SelectorEvaluationException::noPluginRegistered($type->value);
        }

        return $plugin->evaluate($data, $expression, $version, $namespaces);
    }

    public function xpath(
        string $expression,
        mixed $data,
        ?string $version = null,
        ?array $namespaces = null,
    ): mixed {
        return $this->evaluateRawSelector(ExpressionType::XPath, $expression, $data, $version, $namespaces);
    }

    public function supportedSelectorVersions(ExpressionType $type): array
    {
        return SelectorPluginRegistry::create()->supportedVersions($type);
    }
}
