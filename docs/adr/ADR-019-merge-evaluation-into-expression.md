# ADR-019: Merge `evaluation` into `expression` and unify the entry point as `Expression`

## Status

Accepted

## Context

`php-arazzo/arazzo-evaluation` (Arazzo Criterion semantics: condition language, regex/JSONPath/XPath criteria, string interpolation, payload replacement) sat on top of `php-arazzo/arazzo-expression` (runtime expressions, JSON Pointer, JSONPath, XPath selectors).

Package-design review (Noback, *Principles of Package Design*) found:

1. **Common Reuse Principle.** Every in-repo consumer of `expression` outside `evaluation` (`runner`, `protocol-http`, `protocol-soap`) also consumed `evaluation`. The two packages were always reused together.
2. **Blurred boundary and dual-engine wiring.** Both packages exposed "evaluator" vocabulary (`Expression\ExpressionEvaluator`, `Expression\JsonPathEvaluator` vs `Evaluation\Registries\ExpressionEvaluatorRegistry`, `Evaluation\Plugins\Expression\JsonPathExpressionPlugin`, `Evaluation\EvaluationEngine`). Callers routinely had to construct `new EvaluationEngine(expression: new ExpressionEngine())` or carry both interfaces (`HttpProtocol`, `HttpRuntimeContext`, `StepOutputExtractor`).
3. **Co-change.** Since 2026-06, 26 of `evaluation`'s 48 commits also touched `expression` (54%).
4. **Undeclared dependency.** `engine` used `Evaluation\EvaluationEngineInterface` without requiring `php-arazzo/arazzo-evaluation`.
5. **Release cost.** Every standalone package is a public API to version, document and split-publish; `evaluation` has no audience independent of `expression` (tier-1 products are `document`, `expression`, `core`, `cli`).

All packages are at `1.0.0-alpha.1` and not yet published to Packagist, so the merge and unification carry no external BC cost.

## Decision

1. **Merge.** `packages/evaluation` is removed. Its sources move to `packages/expression/src/Criteria/` and its tests to `packages/expression/tests/Criteria/`.
2. **Namespace.** `Alama\Arazzo\Evaluation\*` becomes `Alama\Arazzo\Expression\Criteria\*`. The `Criteria` sub-namespace keeps the criterion semantics a distinct, cohesive module inside the package and avoids collisions (e.g. both packages had `Enum\TokenKind`).
3. **Unified entry point.** `ExpressionEngine` + `EvaluationEngine` (and `ExpressionEngineInterface` + `EvaluationEngineInterface`) are unified into a single package facade matching `Document`, `Sources`, and `Runner`:
   - `Alama\Arazzo\Expression\Expression` (`Expression::create()`)
   - `Alama\Arazzo\Expression\ExpressionInterface`
   - Downstream consumers (`Runner`, `AsyncRunner`, `HttpProtocol`, `StepOutputExtractor`, `HttpRuntimeContext`, `CliRunner`) depend on `ExpressionInterface` once instead of wiring two engines.
   - Where a file also imports the spec DTO `Alama\Arazzo\Contracts\Spec\Expression`, the spec DTO is aliased as `SpecExpression`.
4. **Interpolation disambiguation.** `interpolate(string $value, WorkflowContextInterface $context, string $stepId): string` remains the Arazzo workflow-context interpolation method. The lower-level callback-based template helper is unified as `interpolateTemplate(string $template, callable $resolver, InterpolationPolicy|array|null $policy = null): string`.
5. **Plugins.** `JsonPathExpressionPlugin` and `JsonPathCriterionPlugin` move directly into `packages/expression/src/Plugins/Expression` and `packages/expression/src/Plugins/Criterion` (namespaces `Alama\Arazzo\Expression\Plugins\Expression` and `Alama\Arazzo\Expression\Plugins\Criterion`), declared in `expression`'s `extra.arazzo.plugins` alongside `src/Plugins/Selector` and `src/Plugins/ValidationRule`. Attribute names (`#[AsExpressionPlugin]`, `#[AsCriterionPlugin]`) are unchanged, staying strictly flat and aligned with the ADR-008 `src/Plugins/<Name>` directory convention.
6. **Dependencies.** `expression` gains `psr/event-dispatcher` (for `CriterionEvaluatedEvent`). Every package that required `php-arazzo/arazzo-evaluation` now requires `php-arazzo/arazzo-expression` only; `engine` declares `php-arazzo/arazzo-expression` explicitly.
7. **No aliases.** No `class_alias` shims are shipped (pre-release).

## Consequences

### Positive
- One package and one entry point (`Expression::create()` / `ExpressionInterface`) instead of two; eliminates `new CriteriaEngine(expression: new ExpressionEngine())` wiring across callers and tests.
- `StepOutputExtractor`, `HttpRuntimeContext`, and `HttpProtocol` drop redundant dual-engine parameters.
- `engine`'s hidden dependency is fixed.
- Phase 3 of the composition design (moving ports into `contracts`) now has one fewer package and one unified expression seam to coordinate.

### Negative / Trade-offs
- `expression` was highly stable (I ≈ 0.11) and changed mostly on its own (68% of its commits). It now absorbs the criteria module's change rate and `psr/event-dispatcher`; a standalone "runtime expressions for OpenAPI Links" consumer pulls in Arazzo criteria code it does not use. Accepted: if that audience materialises, `Criteria` can be split out again along the existing namespace boundary.
- Files importing both `Alama\Arazzo\Expression\Expression` and `Alama\Arazzo\Contracts\Spec\Expression` require an alias (`as SpecExpression`).
- Breaking for any in-repo or experimental consumer of `Alama\Arazzo\Evaluation\*`, `EvaluationEngine*`, or `ExpressionEngine*`.
- `ExpressionEvaluatorRegistry` / `JsonPathExpressionPlugin` naming overlap with `ExpressionEvaluator` remains inside `Criteria` and is left for a follow-up.

## Related
- [ADR-007](./ADR-007-expression-package-public-interface-and-plugin-registries.md) — expression public interface and registries (facade unified by this ADR).
- [ADR-008](./ADR-008-plugin-attribute-naming-and-directory-convention.md) — plugin directory convention.
- [ADR-010](./ADR-010-monorepo-observability-and-policy-standards.md) — observability tiers (`expression` core stays pure CPU; `Criteria` emits `CriterionEvaluatedEvent` via PSR-14).
