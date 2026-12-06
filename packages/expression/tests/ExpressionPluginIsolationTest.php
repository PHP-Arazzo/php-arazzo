<?php

declare(strict_types=1);

use Alama\Arazzo\Contracts\Data\EvaluationContext;
use Alama\Arazzo\Contracts\Interfaces\CriterionEvaluatorPluginInterface;
use Alama\Arazzo\Contracts\Interfaces\ExpressionEvaluatorPluginInterface;
use Alama\Arazzo\Contracts\Interfaces\SelectorPluginInterface;
use Alama\Arazzo\Contracts\Spec\Enum\CriterionType;
use Alama\Arazzo\Contracts\Spec\Enum\ExpressionType;
use Alama\Arazzo\Contracts\Spec\Expression as SpecExpression;
use Alama\Arazzo\Contracts\Spec\Interfaces\WorkflowContextInterface;
use Alama\Arazzo\Contracts\Spec\Selector;
use Alama\Arazzo\Contracts\Spec\Step;
use Alama\Arazzo\Contracts\Spec\StepFlow;
use Alama\Arazzo\Contracts\Spec\StepIo;
use Alama\Arazzo\Contracts\Spec\StepTarget;
use Alama\Arazzo\Contracts\Spec\SuccessCriterion;
use Alama\Arazzo\Contracts\State\WorkflowContext;
use Alama\Arazzo\Expression\Expression;

it('immutably overrides selector plugins per Expression instance without mutating the base instance', function (): void {
    $customXpath = new class() implements SelectorPluginInterface
    {
        public function supports(ExpressionType $type): bool
        {
            return $type === ExpressionType::XPath;
        }

        public function evaluate(mixed $rootValue, string $expression, ?string $version, ?array $namespaces = null): mixed
        {
            return 'custom-xpath:'.$expression;
        }

        public function matches(mixed $rootValue, string $expression, ?string $version, ?array $namespaces = null): bool
        {
            return true;
        }

        public function supportedVersions(): array
        {
            return ['xpath-custom'];
        }
    };

    $base = Expression::make();
    $customized = $base->withSelectorPlugin($customXpath, ExpressionType::XPath);

    $xml = '<root><id>42</id></root>';
    $context = new EvaluationContext(new WorkflowContext(definitionId: 'def-1', inputs: ['xml' => $xml]), 's1');
    $selector = new Selector(context: '{$inputs.xml}', selector: '//id/text()', type: ExpressionType::XPath);

    expect($customized->supportedSelectorVersions(ExpressionType::XPath))->toBe(['xpath-custom'])
        ->and($customized->xpath('//id/text()', $xml))->toBe('custom-xpath://id/text()')
        ->and($customized->evaluateSelector($selector, $context))->toBe('custom-xpath://id/text()')
        ->and($base->supportedSelectorVersions(ExpressionType::XPath))->not->toContain('xpath-custom')
        ->and($base->xpath('//id/text()', $xml))->toBe('42')
        ->and($base->evaluateSelector($selector, $context))->toBe('42');
});

it('immutably overrides expression plugins per Expression instance without mutating the base instance', function (): void {
    $customExpr = new class() implements ExpressionEvaluatorPluginInterface
    {
        public function name(): string
        {
            return 'custom-magic';
        }

        public function priority(): int
        {
            return 0;
        }

        public function supports(SpecExpression $expression): bool
        {
            return $expression->raw === '$inputs.answer';
        }

        public function evaluate(SpecExpression $expression, mixed $context): mixed
        {
            return 42;
        }
    };

    $base = Expression::make();
    $customized = $base->withExpressionPlugin($customExpr);
    $ctx = new EvaluationContext(new WorkflowContext('def-1', ['answer' => 'original']), 's1');
    $expr = new SpecExpression('$inputs.answer');

    expect($customized->evaluate($expr, $ctx))->toBe(42)
        ->and($base->evaluate($expr, $ctx))->toBe('original');
});

it('immutably overrides criterion plugins per Expression instance without mutating the base instance', function (): void {
    $customCriterion = new class() implements CriterionEvaluatorPluginInterface
    {
        public function name(): string
        {
            return 'always-true-jsonpath';
        }

        public function priority(): int
        {
            return 0;
        }

        public function supports(CriterionType|SuccessCriterion $criterion): bool
        {
            return $criterion instanceof SuccessCriterion
                ? $criterion->type === CriterionType::JsonPath
                : $criterion === CriterionType::JsonPath;
        }

        public function evaluate(SuccessCriterion $criterion, mixed $context, Step $step, WorkflowContextInterface $workflowContext): bool
        {
            return true;
        }
    };

    $base = Expression::make();
    $customized = $base->withCriterionPlugin($customCriterion);

    $step = new Step(
        's1',
        null,
        new StepTarget(operationId: 'op'),
        new StepFlow(),
        new StepIo(successCriteria: [new SuccessCriterion('$response.body', '$.nonexistent', CriterionType::JsonPath)]),
    );
    $context = (new WorkflowContext('def-1'))->withStepResponse('s1', [
        'statusCode' => 200,
        'headers' => [],
        'body' => ['other' => 1],
    ]);

    expect($customized->evaluateSuccessCriteria($step, $context))->toBeTrue()
        ->and($base->evaluateSuccessCriteria($step, $context))->toBeFalse();
});

it('rebinds expression and criterion plugins when overriding a JSONPath selector plugin', function (): void {
    $customJsonPath = new class() implements SelectorPluginInterface
    {
        public function supports(ExpressionType $type): bool
        {
            return $type === ExpressionType::JsonPath;
        }

        public function evaluate(mixed $rootValue, string $expression, ?string $version, ?array $namespaces = null): mixed
        {
            return ['matched-by-custom-selector'];
        }

        public function matches(mixed $rootValue, string $expression, ?string $version, ?array $namespaces = null): bool
        {
            return true;
        }

        public function supportedVersions(): array
        {
            return ['custom-jp'];
        }
    };

    $base = Expression::make();
    $customized = $base->withSelectorPlugin($customJsonPath, ExpressionType::JsonPath);

    $step = new Step(
        's1',
        null,
        new StepTarget(operationId: 'op'),
        new StepFlow(),
        new StepIo(successCriteria: [new SuccessCriterion('$response.body', '$.missing', CriterionType::JsonPath)]),
    );
    $context = (new WorkflowContext('def-1'))->withStepResponse('s1', [
        'statusCode' => 200,
        'headers' => [],
        'body' => ['other' => 1],
    ]);

    expect($customized->jsonPath('$.missing', ['other' => 1]))->toBe(['matched-by-custom-selector'])
        ->and($customized->evaluate(new SpecExpression('$.missing'), new EvaluationContext($context, 's1')))->toBe(['matched-by-custom-selector'])
        ->and($customized->evaluateSuccessCriteria($step, $context))->toBeTrue()
        ->and($base->evaluateSuccessCriteria($step, $context))->toBeFalse();
});
