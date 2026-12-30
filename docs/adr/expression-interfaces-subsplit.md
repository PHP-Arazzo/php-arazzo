# ADR: Split ExpressionInterface into sub-interfaces

**Problem:** `ExpressionInterface` (`packages/contracts/src/Interfaces/ExpressionInterface.php`) is a fat interface — 21 methods, single production implementer (`Expression`), type-hinted by constructor DI across 37 communities. Any method change ripples repo-wide. Most dependents only need a slice.

**Decision:** Extract sub-interfaces along the docblock seams. `Expression` remains the single aggregator implementing all of them. Dependents narrow their constructor type-hints incrementally to the slice they use.

## Shape

### 1. ExpressionParserInterface

```php
namespace Alama\Arazzo\Contracts\Interfaces;

interface ExpressionParserInterface
{
    public function parseExpression(string $raw): ?ExpressionSyntaxException;
    public function expressionReferences(string $raw): ?ExpressionReference;
    public function extract(string $template): array;
    public function parseEmbedded(string $raw, SpecVersion $version = SpecVersion::V1_0): array;
    public function test(string $raw): bool;
}
```

### 2. ExpressionInterpolatorInterface

```php
namespace Alama\Arazzo\Contracts\Interfaces;

interface ExpressionInterpolatorInterface
{
    public function interpolateTemplate(
        string $template,
        callable $resolver,
        InterpolationPolicy|array|null $policy = null
    ): string;

    public function interpolate(string $value, EvaluationContext $context): string;
}
```

### 3. ExpressionEvaluatorInterface

```php
namespace Alama\Arazzo\Contracts\Interfaces;

interface ExpressionEvaluatorInterface
{
    public function evaluate(SpecExpression $expression, EvaluationContext $context): mixed;
    public function resolveValue(mixed $value, EvaluationContext $context): mixed;
}
```

### 4. CriteriaEvaluatorInterface

```php
namespace Alama\Arazzo\Contracts\Interfaces;

interface CriteriaEvaluatorInterface
{
    public function evaluateCriteria(
        array $criteria,
        Step $step,
        WorkflowContextInterface $context,
        ?ArazzoDocument $document = null
    ): CriterionResultCollection;

    public function evaluateSuccessCriteria(
        Step $step,
        WorkflowContextInterface $context,
        ?ArazzoDocument $document = null
    ): bool;
}
```

### 5. SelectorEvaluatorInterface

```php
namespace Alama\Arazzo\Contracts\Interfaces;

interface SelectorEvaluatorInterface
{
    public function evaluateSelector(Selector $selector, EvaluationContext $context): mixed;

    public function jsonPath(string $expression, array|object $data): mixed;

    public function jsonPointer(array $data, ?string $pointer): mixed;

    public function evaluateRawSelector(
        ExpressionType $type,
        string $expression,
        mixed $data,
        ?string $version = null,
        ?array $namespaces = null
    ): mixed;

    public function xpath(
        string $expression,
        mixed $data,
        ?string $version = null,
        ?array $namespaces = null
    ): mixed;

    public function supportedSelectorVersions(ExpressionType $type): array;
}
```

### 6. PayloadReplacerInterface

```php
namespace Alama\Arazzo\Contracts\Interfaces;

interface PayloadReplacerInterface
{
    public function replacePayload(
        Step $step,
        array $body,
        ?callable $resolveValue = null,
        ?WorkflowContext $context = null
    ): array;
}
```

### 7. ExpressionPluginRegistrarInterface

```php
namespace Alama\Arazzo\Contracts\Interfaces;

interface ExpressionPluginRegistrarInterface
{
    public function withSelectorPlugin(SelectorPluginInterface $plugin, ?ExpressionType $type = null): static;

    public function withExpressionPlugin(ExpressionEvaluatorPluginInterface $plugin): static;

    public function withCriterionPlugin(CriterionEvaluatorPluginInterface $plugin): static;
}
```

### Aggregator

```php
namespace Alama\Arazzo\Contracts\Interfaces;

interface ExpressionInterface
    extends ExpressionParserInterface,
        ExpressionInterpolatorInterface,
        ExpressionEvaluatorInterface,
        CriteriaEvaluatorInterface,
        SelectorEvaluatorInterface,
        PayloadReplacerInterface,
        ExpressionPluginRegistrarInterface
{
}
```

**`Expression`** (`packages/expression/src/Expression.php:45`) implements `ExpressionInterface` unchanged — all 21 methods stay on the single class. Callers narrow: `ProtocolContext` → `ExpressionParserInterface`, `WsdlStepRule` → `ExpressionInterpolatorInterface`, etc.

## Migration notes (not code)

- `ExpressionInterface` keeps extending all sub-interfaces so `Expression` and existing `implements ExpressionInterface` sites compile without changes.
- Add sub-interface type-hints at call sites one-by-one; no breaking change required.
- `CriterionEvaluatorPluginInterface` and `SelectorPluginInterface` already exist — confirm no name collision before finalizing names above.
