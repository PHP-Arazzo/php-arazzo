<?php

declare(strict_types=1);

namespace Alama\Arazzo\Expression;

use Alama\Arazzo\Contracts\Data\CriterionResultCollection;
use Alama\Arazzo\Contracts\Data\EmbeddedSegment;
use Alama\Arazzo\Contracts\Data\EvaluationContext;
use Alama\Arazzo\Contracts\Data\ExpressionReference;
use Alama\Arazzo\Contracts\Exceptions\ExpressionSyntaxException;
use Alama\Arazzo\Contracts\Exceptions\SelectorEvaluationException;
use Alama\Arazzo\Contracts\Interfaces\CriterionEvaluatorPluginInterface;
use Alama\Arazzo\Contracts\Interfaces\ExpressionEvaluatorPluginInterface;
use Alama\Arazzo\Contracts\Interfaces\ExpressionInterface;
use Alama\Arazzo\Contracts\Interfaces\SelectorPluginInterface;
use Alama\Arazzo\Contracts\Policy\InterpolationPolicy;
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
use Alama\Arazzo\Expression\Criteria\PayloadReplacer;
use Alama\Arazzo\Expression\Criteria\Registries\CriterionEvaluatorRegistry;
use Alama\Arazzo\Expression\Criteria\Registries\ExpressionEvaluatorRegistry;
use Alama\Arazzo\Expression\Criteria\StringInterpolator;
use Alama\Arazzo\Expression\Internal\SelectorMatcher;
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
    private const string BARE_EXPRESSION_PATTERN = '/^\$(?:inputs|outputs|steps|workflows|sourceDescriptions|components|request|response|message|url|method|statusCode|self)(?:[\.#\[]|\z)/';

    private ExpressionDependencyProvider $provider;

    private ExpressionEvaluatorRegistry $expressionRegistry;

    private CriterionEvaluatorRegistry $criterionRegistry;

    private SelectorPluginRegistry $selectorRegistry;

    private EventDispatcherInterface $eventDispatcher;

    private CriteriaEvaluator $criteriaEvaluator;

    private StringInterpolator $stringInterpolator;

    public function __construct(
        ?ExpressionEvaluatorRegistry $expressionRegistry = null,
        ?CriterionEvaluatorRegistry $criterionRegistry = null,
        ?EventDispatcherInterface $eventDispatcher = null,
        ?SelectorPluginRegistry $selectorRegistry = null,
    ) {
        $this->selectorRegistry = $selectorRegistry ?? SelectorPluginRegistry::make();
        $this->provider = new ExpressionDependencyProvider($this->selectorRegistry);
        $selectorMatcher = new SelectorMatcher($this, $this->selectorRegistry);
        $this->expressionRegistry = $expressionRegistry ?? ExpressionEvaluatorRegistry::make($this);
        $this->criterionRegistry = $criterionRegistry ?? CriterionEvaluatorRegistry::make($this, $selectorMatcher);
        $this->eventDispatcher = $eventDispatcher ?? new NullEventDispatcher();

        $this->criteriaEvaluator = new CriteriaEvaluator(
            $this,
            null,
            $this->criterionRegistry,
            $this->eventDispatcher,
            $selectorMatcher,
        );
        $this->stringInterpolator = new StringInterpolator($this);
    }

    public static function make(?EventDispatcherInterface $eventDispatcher = null): self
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

    public function evaluate(SpecExpression $expression, EvaluationContext $context): mixed
    {
        $plugin = $this->expressionRegistry->resolve($expression);
        if ($plugin !== null) {
            return $plugin->evaluate($expression, $context);
        }

        return $this->provider->getExpressionEvaluator()->evaluate($expression, $context);
    }

    public function resolveValue(mixed $value, EvaluationContext $context): mixed
    {
        if ($value instanceof Selector) {
            return $this->evaluateSelector($value, $context);
        }

        if ($value instanceof SpecExpression) {
            return $this->evaluate($value, $context);
        }

        if (!is_string($value)) {
            return $value;
        }

        // Arazzo values may spell a runtime expression either `{$...}` or
        // `${...}`, anywhere in the string; the interpolator understands both.
        if (str_contains($value, '{$') || str_contains($value, '${')) {
            return $this->interpolate($value, $context);
        }

        // A whole value may instead be a bare runtime expression (`$inputs.x`).
        // A bare `$` carries no closing delimiter, so it is only meaningful
        // when it is the entire value under a recognised Arazzo root; literal
        // `$`-prefixed strings such as `$USD` or `$foo` pass through verbatim.
        // Evaluating directly preserves native types (ints, bools, arrays, null).
        if (preg_match(self::BARE_EXPRESSION_PATTERN, $value) === 1 && !str_contains($value, ' ')) {
            return $this->evaluate(new SpecExpression($value), $context);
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

    public function evaluateSelector(Selector $selector, EvaluationContext $context): mixed
    {
        return $this->provider->getSelectorEvaluator()->evaluate($selector, $context);
    }

    public function interpolate(string $value, EvaluationContext $context): string
    {
        return $this->stringInterpolator->interpolate($value, $context);
    }

    public function replacePayload(Step $step, array $body, ?callable $resolveValue = null, ?WorkflowContext $context = null): array
    {
        return PayloadReplacer::apply($this, $step, $body, $resolveValue, $context);
    }

    public function jsonPath(string $expression, array|object $data): mixed
    {
        return $this->evaluateRawSelector(ExpressionType::JsonPath, $expression, $data);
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
        $plugin = $this->selectorRegistry->get($type);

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
        return $this->selectorRegistry->supportedVersions($type);
    }

    public function withSelectorPlugin(SelectorPluginInterface $plugin, ?ExpressionType $type = null): static
    {
        $registry = $type !== null
            ? $this->selectorRegistry->withPlugin($type, $plugin)
            : $this->selectorRegistry->withPlugin($plugin);

        $rebound = new self(
            eventDispatcher: $this->eventDispatcher,
            selectorRegistry: $registry,
        );

        foreach ($this->expressionRegistry->explicitPlugins() as $expressionPlugin) {
            $rebound = $rebound->withExpressionPlugin($expressionPlugin);
        }

        foreach ($this->criterionRegistry->explicitPlugins() as $criterionPlugin) {
            $rebound = $rebound->withCriterionPlugin($criterionPlugin);
        }

        return $rebound;
    }

    public function withExpressionPlugin(ExpressionEvaluatorPluginInterface $plugin): static
    {
        return new self(
            $this->expressionRegistry->withPlugin($plugin),
            $this->criterionRegistry,
            $this->eventDispatcher,
            $this->selectorRegistry,
        );
    }

    public function withCriterionPlugin(CriterionEvaluatorPluginInterface $plugin): static
    {
        return new self(
            $this->expressionRegistry,
            $this->criterionRegistry->withPlugin($plugin),
            $this->eventDispatcher,
            $this->selectorRegistry,
        );
    }
}
