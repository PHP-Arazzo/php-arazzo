<?php

declare(strict_types=1);

namespace Alama\Arazzo\Tests\Expression\Criteria\Registries;

use Alama\Arazzo\Contracts\Attributes\AsCriterionPlugin;
use Alama\Arazzo\Contracts\Attributes\AsExpressionPlugin;
use Alama\Arazzo\Contracts\Interfaces\CriterionEvaluatorPluginInterface;
use Alama\Arazzo\Contracts\Interfaces\ExpressionEvaluatorPluginInterface;
use Alama\Arazzo\Contracts\Spec\Enum\CriterionType;
use Alama\Arazzo\Contracts\Spec\Enum\ExpressionType;
use Alama\Arazzo\Contracts\Spec\Expression as SpecExpression;
use Alama\Arazzo\Contracts\Spec\Interfaces\WorkflowContextInterface;
use Alama\Arazzo\Contracts\Spec\Step;
use Alama\Arazzo\Contracts\Spec\SuccessCriterion;
use Alama\Arazzo\Expression\Criteria\Registries\CriterionEvaluatorRegistry;
use Alama\Arazzo\Expression\Criteria\Registries\ExpressionEvaluatorRegistry;
use Alama\Arazzo\Expression\Expression;
use Alama\Arazzo\Expression\Plugins\Criterion\JsonPathCriterionPlugin;
use Alama\Arazzo\Expression\Plugins\Expression\JsonPathExpressionPlugin;

#[AsExpressionPlugin(ExpressionType::JsonPath)]
class FakeAttributedExpressionPlugin implements ExpressionEvaluatorPluginInterface
{
    public function name(): string
    {
        return 'fake-expr';
    }

    public function priority(): int
    {
        return 0;
    }

    public function supports(SpecExpression $expression): bool
    {
        return str_starts_with($expression->raw, '$custom.');
    }

    public function evaluate(SpecExpression $expression, mixed $context): mixed
    {
        return 'custom-evaluated';
    }
}

#[AsCriterionPlugin(CriterionType::JsonPath)]
class FakeAttributedCriterionPlugin implements CriterionEvaluatorPluginInterface
{
    public function name(): string
    {
        return 'fake-crit';
    }

    public function priority(): int
    {
        return 0;
    }

    public function supports(CriterionType|SuccessCriterion $criterion): bool
    {
        if ($criterion instanceof SuccessCriterion) {
            return $criterion->type === CriterionType::JsonPath;
        }

        return $criterion === CriterionType::JsonPath;
    }

    public function evaluate(SuccessCriterion $criterion, mixed $context, Step $step, WorkflowContextInterface $workflowContext): bool
    {
        return true;
    }
}

it('creates isolated per-instance ExpressionEvaluatorRegistry instances with immutable withPlugin()', function (): void {
    $engine = Expression::create();
    $a = ExpressionEvaluatorRegistry::create($engine);
    $b = ExpressionEvaluatorRegistry::create($engine);

    $custom = new FakeAttributedExpressionPlugin();
    $c = $a->withPlugin($custom);

    expect($a)->not->toBe($b)
        ->and($c)->not->toBe($a)
        ->and($a->all()[0])->toBeInstanceOf(JsonPathExpressionPlugin::class)
        ->and($c->all()[0])->toBe($custom);
});

it('auto-discovers default JsonPathExpressionPlugin in ExpressionEvaluatorRegistry', function (): void {
    $registry = ExpressionEvaluatorRegistry::create(Expression::create());
    $plugins = $registry->all();

    expect($plugins)->toHaveCount(1)
        ->and($plugins[0])->toBeInstanceOf(JsonPathExpressionPlugin::class);
});

it('replaces plugin for the ExpressionType declared via #[AsExpressionPlugin] (last-registered wins)', function (): void {
    $registry = ExpressionEvaluatorRegistry::create(Expression::create());
    $custom = new FakeAttributedExpressionPlugin();
    $registry->register($custom);

    $plugins = $registry->all();
    expect($plugins)->toHaveCount(1)
        ->and($plugins[0])->toBe($custom);
});

it('creates isolated per-instance CriterionEvaluatorRegistry instances with immutable withPlugin()', function (): void {
    $engine = Expression::create();
    $a = CriterionEvaluatorRegistry::create($engine);
    $b = CriterionEvaluatorRegistry::create($engine);

    $custom = new FakeAttributedCriterionPlugin();
    $c = $a->withPlugin($custom);

    expect($a)->not->toBe($b)
        ->and($c)->not->toBe($a)
        ->and($a->all()[0])->toBeInstanceOf(JsonPathCriterionPlugin::class)
        ->and($c->all()[0])->toBe($custom);
});

it('auto-discovers default JsonPathCriterionPlugin in CriterionEvaluatorRegistry', function (): void {
    $registry = CriterionEvaluatorRegistry::create(Expression::create());
    $plugins = $registry->all();

    expect($plugins)->toHaveCount(1)
        ->and($plugins[0])->toBeInstanceOf(JsonPathCriterionPlugin::class);
});

it('replaces plugin for the CriterionType declared via #[AsCriterionPlugin] (last-registered wins)', function (): void {
    $registry = CriterionEvaluatorRegistry::create(Expression::create());
    $custom = new FakeAttributedCriterionPlugin();
    $registry->register($custom);

    $plugins = $registry->all();
    expect($plugins)->toHaveCount(1)
        ->and($plugins[0])->toBe($custom);
});
