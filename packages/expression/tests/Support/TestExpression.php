<?php

declare(strict_types=1);

namespace Alama\Arazzo\Tests\Expression\Support;

use Alama\Arazzo\Contracts\Interfaces\CriterionEvaluatorPluginInterface;
use Alama\Arazzo\Contracts\Interfaces\ExpressionEvaluatorPluginInterface;
use Alama\Arazzo\Contracts\Spec\ArazzoDocument;
use Alama\Arazzo\Contracts\Spec\Enum\ExpressionType;
use Alama\Arazzo\Contracts\Spec\Enum\SpecVersion;
use Alama\Arazzo\Contracts\Spec\Expression as SpecExpression;
use Alama\Arazzo\Contracts\Spec\Interfaces\WorkflowContextInterface;
use Alama\Arazzo\Contracts\Spec\Selector;
use Alama\Arazzo\Contracts\Spec\Step;
use Alama\Arazzo\Contracts\State\WorkflowContext;
use Alama\Arazzo\Expression\Criteria\Data\CriterionResultCollection;
use Alama\Arazzo\Expression\Data\EvaluationContext;
use Alama\Arazzo\Expression\Data\ExpressionReference;
use Alama\Arazzo\Expression\Exceptions\ExpressionSyntaxException;
use Alama\Arazzo\Expression\ExpressionInterface;
use Alama\Arazzo\Expression\Interfaces\EvaluationInputInterface;
use Alama\Arazzo\Expression\Interfaces\SelectorPluginInterface;
use Alama\Arazzo\Expression\Policy\InterpolationPolicy;

class TestExpression implements ExpressionInterface
{
    public function parseExpression(string $raw): ?ExpressionSyntaxException
    {
        return null;
    }

    public function expressionReferences(string $raw): ?ExpressionReference
    {
        return null;
    }

    public function extract(string $template): array
    {
        return [];
    }

    public function parseEmbedded(string $raw, SpecVersion $version = SpecVersion::V1_0): array
    {
        return [];
    }

    public function interpolateTemplate(string $template, callable $resolver, InterpolationPolicy|array|null $policy = null): string
    {
        return $template;
    }

    public function test(string $raw): bool
    {
        return true;
    }

    public function evaluate(SpecExpression $expression, EvaluationInputInterface $context): mixed
    {
        return true;
    }

    public function evaluateCriteria(array $criteria, Step $step, WorkflowContextInterface $context, ?ArazzoDocument $document = null): CriterionResultCollection
    {
        return new CriterionResultCollection([]);
    }

    public function evaluateSuccessCriteria(Step $step, WorkflowContextInterface $context, ?ArazzoDocument $document = null): bool
    {
        return true;
    }

    public function evaluateSelector(Selector $selector, WorkflowContextInterface $context, string $stepId): mixed
    {
        return null;
    }

    public function interpolate(string $value, WorkflowContextInterface $context, string $stepId): string
    {
        return $value;
    }

    public function resolveValue(mixed $value, WorkflowContextInterface $context, ?string $stepId = null): mixed
    {
        if (is_string($value)) {
            return $this->interpolate($value, $context, $stepId ?? '');
        }

        if ($value instanceof SpecExpression) {
            return $this->evaluate($value, new EvaluationContext($context, $stepId));
        }

        if ($value instanceof Selector) {
            return $this->evaluateSelector($value, $context, $stepId ?? '');
        }

        return $value;
    }

    public function replacePayload(Step $step, array $body, ?callable $resolveValue = null, ?WorkflowContext $context = null): array
    {
        return $body;
    }

    public function jsonPath(string $expression, array|object $data): mixed
    {
        return null;
    }

    public function jsonPointer(array $data, ?string $pointer): mixed
    {
        return null;
    }

    public function evaluateRawSelector(
        ExpressionType $type,
        string $expression,
        mixed $data,
        ?string $version = null,
        ?array $namespaces = null,
    ): mixed {
        return null;
    }

    public function xpath(
        string $expression,
        mixed $data,
        ?string $version = null,
        ?array $namespaces = null,
    ): mixed {
        return null;
    }

    public function supportedSelectorVersions(ExpressionType $type): array
    {
        return [];
    }

    public function withSelectorPlugin(SelectorPluginInterface $plugin, ?ExpressionType $type = null): static
    {
        return $this;
    }

    public function withExpressionPlugin(ExpressionEvaluatorPluginInterface $plugin): static
    {
        return $this;
    }

    public function withCriterionPlugin(CriterionEvaluatorPluginInterface $plugin): static
    {
        return $this;
    }
}
