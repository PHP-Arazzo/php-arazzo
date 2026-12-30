# Investigation — OAI/Arazzo-Specification#336 (Criterion Object & Criterion Expression Type Object Schema) vs `php-arazzo`

- **Date:** 2026-12-21
- **Focus:** `conformance` · **Depth:** `standard`
- **Owner:** `arazzo-detective`
- **Question:** How does upstream [`OAI/Arazzo-Specification#336`](https://github.com/OAI/Arazzo-Specification/issues/336) (*"JSON Schema Issue for Criterion Object and Criterion Expression Type Object"*) compare against the existing `php-arazzo` codebase across parsing, JSON Schema validation, semantic validation, and runtime evaluation — and what concrete work remains?

## Epistemic Tier Summary

| Claim | Tier | Anchor |
| --- | --- | --- |
| Upstream `OAI/Arazzo-Specification#336` and companion PR `#338` remain **open**; the official 1.0 schema (`2025-10-15`) still nests `$ref: criterion-expression-type-object` at `criterion-object.anyOf` root, whereas 1.1 (`2026-04-15`) and 1.2 (`2026-10-14`) already moved it under `properties.type.oneOf`. | T1 | `gh api repos/OAI/Arazzo-Specification/issues/336`, `packages/document/resources/schemas/arazzo-1.0.schema.json:409-428`, `arazzo-1.1.schema.json:542-559` |
| `php-arazzo` **already parses** nested `type: {type, version}` and **already repairs** the 1.0 schema at load time so the valid nested form passes `OfficialSchemaRule`. | T1 | `packages/document/src/Parser/ValueParser.php:125-153`, `packages/document/src/Validator/Schema/DefectRepairs.php:116-145`, `vendor/bin/pest packages/document/tests/Validator/OfficialSchemaProseOverridesTest.php` (27 passed) |
| The **invalid flattened form** explicitly called out in `#336` (`type: "jsonpath", version: "draft-goessner-dispatch-jsonpath-00"` at the Criterion Object root) **falsely PASSES** validation (`VALID=YES`, 0 errors) across Arazzo 1.0.1, 1.1.0, and 1.2.0 in strict conformance mode because `justinrainbow/json-schema ^6.0` ignores draft 2020-12 `unevaluatedProperties: false`. | T1 | Live PHP validation matrix via `Document::make()->withValidatorPolicy(ValidatorPolicy::default()->withConformance(true))` |
| `jsonpath` Criterion Expression Type Object `version` values are **completely unvalidated** at validation time (`version: "not-a-version"`, `version: "xpath-10"`, and 1.0 `version: "rfc9535"` all return `VALID=YES`), while `#336`'s canonical valid 1.0 value (`draft-goessner-dispatch-jsonpath-00`) passes validation and then **throws** `SelectorEvaluationException` at runtime because `Rfc9535Engine` only supports `['rfc9535']`. | T1 | Live PHP validation matrix + `Expression::make()->evaluateRawSelector(...)`; `packages/expression/src/Plugins/ValidationRule/SuccessCriteriaVersionSupportedRule.php:58`, `packages/expression/src/JsonPath/Rfc9535Engine.php:28` |
| Action `criteria` (`onSuccess`, `onFailure`, `workflow.{success,failure}Actions`, `components.{success,failure}Actions`) **bypass** `StepCriteriaTypeContextRule`, `SuccessCriteriaVersionSupportedRule`, and `StepSuccessCriteriaConditionRule`, letting missing `context`, invalid `xpath`/`jsonpath` versions, and flattened `version` pass with 0 errors. | T1 | Live PHP validation matrix (`onSuccess[0].criteria[0]`); `StepCriteriaTypeContextRule.php:25`, `SuccessCriteriaVersionSupportedRule.php:57`, `StepSuccessCriteriaConditionRule.php:24` |
| Draft 2020-12 `dependentRequired: {"type": ["context"]}` is **not enforced** for `type: "simple"` (nor for any criterion type inside action `criteria`) because `justinrainbow` ignores `dependentRequired` and `StepCriteriaTypeContextRule` only checks `JsonPath`, `XPath`, and `Regex` on `step.successCriteria`. | T1 | Live PHP validation matrix (`14_INVALID_type_simple_no_context`); `packages/document/resources/schemas/arazzo-1.0.schema.json:432-436`, `StepCriteriaTypeContextRule.php:22` |

## 1. Ontological Map

Entities read directly in this repository (pinned to `origin/main` `acef0a1ac17c1c31efa347acf446d92166893aba`, identical to `HEAD` on all target files):

- **Vendored Arazzo 1.0 JSON Schema** — `packages/document/resources/schemas/arazzo-1.0.schema.json:395-506` (`$id: https://spec.openapis.org/arazzo/1.0/schema/2025-10-15`).
  - `criterion-object` (`:395-439`) reproduces the exact upstream `#336` bug: `anyOf` applies `#/$defs/criterion-expression-type-object` to `criterion-object` itself instead of `properties.type`. Relies on draft 2020-12 `dependentRequired: {"type": ["context"]}` (`:432-436`) and `unevaluatedProperties: false` (`:438`).
  - `criterion-expression-type-object` (`:440-506`) requires `["type", "version"]`, restricts `type` to `["jsonpath", "xpath"]`, and validates `version` per `type` via `allOf[].if/then` (`jsonpath` → `const: "draft-goessner-dispatch-jsonpath-00"`, `xpath` → `enum: ["xpath-10", "xpath-20", "xpath-30"]`). Note: lacks `unevaluatedProperties: false` even in draft 2020-12.
- **Vendored Arazzo 1.1 & 1.2 JSON Schemas** — `packages/document/resources/schemas/arazzo-1.1.schema.json:529-659` (`$id: .../1.1/schema/2026-04-15`) and `arazzo-1.2.schema.json:558-688` (`$id: .../1.2/schema/2026-10-14`).
  - Both already define `criterion-object.properties.type.oneOf` referencing `#/$defs/expression-type-object`.
  - Upstream schema quirks present in both: `expression-type-object` is shared with `selector-object`, so `type.enum` includes `"jsonpointer"` (`:579-583`) even when used on a `criterion-object`; and `expression-type-object` prose (`:574, :586`) says `version` is optional with defaults while `required` (`:590-593`) still requires `["type", "version"]`. Both also rely on `allOf[].if/then`, `dependentRequired`, and `unevaluatedProperties: false` (and `expression-type-object` lacks `unevaluatedProperties: false`).
- **Schema Preparation & Repair Pipeline** — `packages/document/src/Validator/Schema/PreparedSchema.php:82-97`, `DefectRepairs.php:20-42,106-145`, `RefHoister.php:20-69`, `SchemaDataNormalizer.php:14-246`.
  - `DefectRepairs::criterionExpressionType()` (`DefectRepairs.php:116-145`) runs only for `$minor === '1.0'` (`:27-28`) and rewrites `criterion-object.anyOf` into two object branches (`properties.type.enum` vs `properties.type.$ref: #/$defs/criterion-expression-type-object`).
  - `DefectRepairs` already notes two known `justinrainbow/json-schema ^6.0` draft-04/07 limitations in other methods: `unevaluatedProperties: false` is not enforced (`:151`), and `allOf[].if/then` is not enforced (`:178-179`). Neither limitation is repaired for `criterion-object` or `criterion-expression-type-object` / `expression-type-object`.
- **Official Schema Validation Rule** — `packages/document/src/Plugins/ValidationRule/OfficialSchemaRule.php:28-200` (code `schema.invalid`, phase `ValidationPhase::Schema`).
  - Runs `JsonSchema\Validator` (`justinrainbow/json-schema`) against `PreparedSchema::load($doc->arazzo, $symbols->conformance)`, then applies `applyProseOverrides()` (currently only 1.0 Reusable Object string-value checks).
- **Parser & Spec DTOs** — `packages/document/src/Parser/ValueParser.php:125-153` (`parseSuccessCriterion`), `packages/contracts/src/Spec/SuccessCriterion.php:9-47`, `packages/contracts/src/Spec/Enum/CriterionType.php:7-13`.
  - Accepts bare string `type` or nested map `type: {type, version}`. Rejects `"jsonpointer"` via `CriterionType::tryFrom()` with `ParserException::invalidEnum` (`ValueParser.php:141-144`). Silently ignores any unknown keys on both the criterion map (including flattened root `version`) and the `type` object map.
- **Semantic Validation Rules (Criterion Scope)**:
  - `packages/document/src/Plugins/ValidationRule/StepCriteriaTypeContextRule.php:18-42` (code `step.criteria_type_context`): checks `context` presence only for `[JsonPath, XPath, Regex]` (excludes `Simple`) and only on `$s->io->successCriteria` (skips action `criteria`).
  - `packages/expression/src/Plugins/ValidationRule/SuccessCriteriaVersionSupportedRule.php:32-90` (code `step.success_criteria_version_supported`): checks `version` only when `$c->type === CriterionType::XPath` (`:58`) and only on `$s->io->successCriteria` (`:57`). Explicitly skips `JsonPath` and all action `criteria`.
  - `packages/document/src/Plugins/ValidationRule/StepSuccessCriteriaConditionRule.php:18-64` (code `step.success_criteria_condition`): only walks `$s->io->successCriteria`.
  - `packages/expression/src/Plugins/ValidationRule/JsonPathCriterionConditionRule.php:24-113` (code `expr.jsonpath_condition`): walks `$doc->rawRoot` recursively (`walkRaw`), so it already covers both step and action `jsonpath` criteria.
- **Runtime Evaluation**:
  - `packages/expression/src/Criteria/CriteriaEvaluator.php:131-233`, `BuiltInCriterionEvaluator.php:86-111`, `packages/expression/src/Plugins/Criterion/JsonPathCriterionPlugin.php:48-56`.
  - `packages/expression/src/JsonPath/Rfc9535Engine.php:28`: `private const SUPPORTED_VERSIONS = ['rfc9535'];` — throws `SelectorEvaluationException` on `draft-goessner-dispatch-jsonpath-00`.
  - `packages/expression/src/Xpath/Xpath31Evaluator.php:36`: supports `['xpath-10', 'xpath-31']` (1.0 shim).
- **Related Local Tracking**:
  - Commit `028c731b` (*"fix(document): schema-vs-prose overrides in OfficialSchemaRule"*, absorbing local `#408`) implemented the initial `DefectRepairs::criterionExpressionType()` workaround.
  - Existing open issue **`#20`** (*"feat: 2020-12 JSON Schema validation (P0-1) — investigate + upgrade"*) tracks replacing `justinrainbow/json-schema` with a real draft 2020-12 validator.

## 2. Source Reliability Map

| Fact | Rank | Source |
| --- | --- | --- |
| Upstream `OAI/Arazzo-Specification#336` state (`open`), 5 comments (including `frankkilcommins` 2025-04-29 confirmation that nested `type: {type, version}` is required in 1.0 and `kinlane` 2026-11-15 `arazzo-conformance` confirmation), and companion open PR `#338` patch | 1 | `gh api repos/OAI/Arazzo-Specification/issues/336` + `/comments` + `/timeline` + `/pulls/338/files` |
| Vendored 1.0/1.1/1.2 schema contents and `DefectRepairs::criterionExpressionType()` | 1 | Direct reads of `arazzo-1.{0,1,2}.schema.json` and `DefectRepairs.php` |
| 19-case × 3-version + 5 action-criteria validation matrix (`Document::make()->withValidatorPolicy(...withConformance(true))`) | 1 | Direct PHP 8.4 execution against live repo |
| Runtime `Expression::make()->evaluateRawSelector(JsonPath, ...)` throwing on `draft-goessner-dispatch-jsonpath-00` and `not-a-version` | 1 | Direct PHP 8.4 execution against live repo |
| Existing Pest suite green (`OfficialSchemaProseOverridesTest`, `SuccessCriterionParsingTest`, `SuccessCriteriaVersionSupportedRuleTest`: 27 passed, 56 assertions) | 1 | `vendor/bin/pest ...` |
| Zero OAI conformance examples (`OaiCorpusRunner::documents()`, 6 files) use `type` without `context`, root `version`, or object `type`; `packages/core/tests/fixtures/parser/full.yaml` uses `type: simple` **with** `context` | 1 | Direct PHP scan over `OaiCorpusRunner::documents()` and `packages/core/tests/fixtures/` |
| Open `PHP-Arazzo/php-arazzo` issues (`#20` tracks 2020-12 JSON Schema upgrade; no dedicated open issue tracks the remaining `#336` criterion-validation/runtime gaps) | 2 | Local `open-issues-fresh.json` snapshot (fetched 2026-12-21) |

## 3. Justification Chain

- **Claim 1 (Core `#336` positive path is already handled; negative path is broken).**
  - **Prior.** Because `DefectRepairs::criterionExpressionType()` exists, it was plausible that `#336` was already 100% solved in `php-arazzo`.
  - **Evidence.** `OfficialSchemaProseOverridesTest.php:73-100` passes (confirming valid nested `type: {type: "jsonpath", version: "draft-goessner-dispatch-jsonpath-00"}` is accepted in 1.0.1). However, running the live 19-case PHP validation matrix against `Document::make()->withValidatorPolicy(ValidatorPolicy::default()->withConformance(true))` returned `VALID=YES ERRORS(0)` for `{"context": "$response.body", "condition": "$.id", "type": "jsonpath", "version": "draft-goessner-dispatch-jsonpath-00"}` on **1.0.1, 1.1.0, and 1.2.0** (as well as unknown keys on both `criterion-object` and `criterion-expression-type-object`).
  - **Posterior.** Very high (T1) — the exact flattened anti-pattern from `#336` is accepted silently across all three spec versions.
  - *Falsifier:* This would be falsified if `OfficialSchemaRule` or a semantic rule returned any error for flattened `version` on 1.0.1, 1.1.0, or 1.2.0; I tested all three versions live in conformance mode and got `ERRORS(0)`.

- **Claim 2 (Criterion Expression Type `version` validation is incomplete and inconsistent with runtime).**
  - **Prior.** `arazzo-1.0.schema.json:461-504` and `arazzo-1.1.schema.json:594-657` contain `allOf[].if/then` clauses for `jsonpath` and `xpath` versions, so one might assume schema validation rejects invalid versions.
  - **Evidence.** Live PHP matrix showed `type: {type: "jsonpath", version: "not-a-version"}`, `type: {type: "jsonpath", version: "xpath-10"}`, and 1.0.1 `type: {type: "jsonpath", version: "rfc9535"}` all return `VALID=YES ERRORS(0)` (because `justinrainbow` skips `allOf[].if/then` and `SuccessCriteriaVersionSupportedRule.php:58` returns early whenever `$c->type !== CriterionType::XPath`). Conversely, live `Expression::make()->evaluateRawSelector(ExpressionType::JsonPath, '$.id', ['id' => 1], 'draft-goessner-dispatch-jsonpath-00')` throws `SelectorEvaluationException` because `Rfc9535Engine.php:28` only supports `['rfc9535']`.
  - **Posterior.** Very high (T1) — bogus `jsonpath` versions pass validation while the only valid 1.0.1 `jsonpath` Criterion Expression Type Object version fails at runtime.
  - *Falsifier:* This would be falsified if either `OfficialSchemaRule` rejected `version: "not-a-version"` or `Rfc9535Engine` accepted `draft-goessner-dispatch-jsonpath-00`; live execution disproved both.

- **Claim 3 (Action `criteria` bypass criterion semantic rules, and `dependentRequired: {type: [context]}` is unenforced for `type: simple`).**
  - **Prior.** Semantic rules in `packages/document` and `packages/expression` might walk all Criterion Objects across the document.
  - **Evidence.** Direct reads of `StepCriteriaTypeContextRule.php:23-35`, `SuccessCriteriaVersionSupportedRule.php:55-83`, and `StepSuccessCriteriaConditionRule.php:22-57` show all three iterate exclusively over `$s->io->successCriteria`. Live execution on `onSuccess[0].criteria[0]` returned `VALID=YES ERRORS(0)` for `type: "jsonpath"` without `context`, `type: {type: "xpath", version: "bogus"}`, `type: {type: "jsonpath", version: "not-a-version"}`, and flattened `version`. Live execution on `{"condition": "$statusCode == 200", "type": "simple"}` (without `context`) also returned `VALID=YES ERRORS(0)` on 1.0.1, 1.1.0, and 1.2.0.
  - **Posterior.** Very high (T1).
  - *Falsifier:* This would be falsified if any rule flagged action `criteria` or `type: simple` without `context`; live execution returned `ERRORS(0)` for both.

## 4. Failure Modes Detected

| # | Defect | Severity | Affected Versions | Root Cause |
| --- | --- | --- | --- | --- |
| F1 | **Flattened `version` (and unknown fields) on Criterion Object & Expression Type Object silently pass validation** | High (Conformance) | 1.0, 1.1, 1.2 | `justinrainbow` ignores draft 2020-12 `unevaluatedProperties: false`; `criterion-expression-type-object` / `expression-type-object` omit `unevaluatedProperties: false` even in upstream schema; `DefectRepairs` does not translate them to draft-07 `additionalProperties: false` + `patternProperties: {"^x-": true}`. |
| F2 | **`jsonpath` Criterion Expression Type `version` completely unvalidated** (accepts `"not-a-version"`, `"xpath-10"`, and 1.0 `"rfc9535"`) | High (Conformance) | 1.0, 1.1, 1.2 | `justinrainbow` ignores `allOf[].if/then`; `SuccessCriteriaVersionSupportedRule.php:58` skips non-`xpath` criteria. |
| F3 | **Runtime crash on `#336`'s canonical valid 1.0 example (`draft-goessner-dispatch-jsonpath-00`)** | Medium (Spec Parity / UX) | 1.0, 1.1, 1.2 | `OfficialSchemaProseOverridesTest.php:80` accepts `draft-goessner-dispatch-jsonpath-00` at validation time, but `Rfc9535Engine.php:28` only supports `['rfc9535']` and throws `SelectorEvaluationException` at runtime (unlike XPath where `SuccessCriteriaVersionSupportedRule` refuses unimplemented versions up front). |
| F4 | **Action `criteria` (`onSuccess`, `onFailure`, `workflow.*Actions`, `components.*Actions`) bypass criterion semantic rules** | High (Conformance) | 1.0, 1.1, 1.2 | `StepCriteriaTypeContextRule`, `SuccessCriteriaVersionSupportedRule`, and `StepSuccessCriteriaConditionRule` only walk `$step->io->successCriteria`. |
| F5 | **`dependentRequired: {"type": ["context"]}` not enforced for `type: "simple"` (or action criteria)** | Medium (Conformance) | 1.0, 1.1, 1.2 | `justinrainbow` ignores draft 2020-12 `dependentRequired` (needs draft-07 `dependencies` repair); `StepCriteriaTypeContextRule.php:22` excludes `CriterionType::Simple`. |
| F6 | **`DefectRepairs::criterionExpressionType()` uses root `anyOf` instead of `properties.type.oneOf`** | Low (Diagnostics / Alignment) | 1.0 | `DefectRepairs.php:123-140` emits 3 noisy errors on invalid `type` instead of matching PR `#338` and `arazzo-1.1.schema.json:542-559` (`properties.type.oneOf`). |
| F7 | **1.1/1.2 `expression-type-object` prose-vs-schema contradiction on optional `version`** | Low (Upstream) | 1.1, 1.2 | `arazzo-1.1.schema.json:574,590-593` says `version` is optional with defaults, but `required: ["type", "version"]` rejects `{type: "jsonpath"}` without `version`. |

**Scan-rule audit (`arazzo-detective` conventions):**
- Parser vs validator boundary is respected (`ValueParser` parses DTOs; `OfficialSchemaRule` + semantic rules validate).
- Cross-package layering is respected (`JsonPathCriterionConditionRule` and `SuccessCriteriaVersionSupportedRule` live in `packages/expression`, keeping `packages/document` free of expression-engine dependencies).
- No tier laundering or unfounded findings: every defect above has a live PHP reproduction.

## 5. Confidence Summary

| Finding | Confidence |
| --- | --- |
| Upstream `#336` + PR `#338` remain open for 1.0; 1.1/1.2 fixed upstream | 1.00 |
| `php-arazzo` already parses and schema-accepts valid nested 1.0 `type: {type, version}` | 1.00 |
| F1: Flattened `version` & unknown fields silently pass across 1.0/1.1/1.2 | 1.00 |
| F2: `jsonpath` `version` unvalidated across 1.0/1.1/1.2 | 1.00 |
| F3: `draft-goessner-dispatch-jsonpath-00` accepted by validator, rejected at runtime | 1.00 |
| F4: Action `criteria` bypass semantic criterion rules | 1.00 |
| F5: `dependentRequired: {type: [context]}` unenforced for `type: simple` | 1.00 |
| F6/F7: `DefectRepairs` `properties.type.oneOf` cleanup & 1.1 `version` optionality | 0.95 |

## 6. Recommendations

1. **Harden `DefectRepairs` for Criterion Objects across 1.0, 1.1, and 1.2 (`packages/document/src/Validator/Schema/DefectRepairs.php`):**
   - Align 1.0 `DefectRepairs::criterionExpressionType()` with PR `#338` and `arazzo-1.1.schema.json`: move `type` into `properties.type.oneOf` (`string enum` vs `$ref: #/$defs/criterion-expression-type-object`) and remove the root `anyOf`.
   - Enforce unknown-property rejection in `justinrainbow` (until `#20` migrates to a native 2020-12 validator) on `criterion-object`, `criterion-expression-type-object`, and `expression-type-object` by adding draft-07 `"additionalProperties": false` alongside `"patternProperties": {"^x-": true}` (so `#336`'s flattened `version` and bogus fields fail with `schema.invalid`, while `x-*` extensions still pass).
   - Rewrite `dependentRequired: {"type": ["context"]}` into draft-07 `"dependencies": {"type": ["context"]}` on `criterion-object` (works in `justinrainbow` for all criterion slots: steps, actions, and components!). Verify against existing unit tests (e.g. `StepSuccessCriteriaConditionRuleTest` and `ReceiveStepSuccessCriteriaRuleTest` construct `ArazzoDocument` directly without `rawRoot`, so `OfficialSchemaRule` won't break them, and 0 OAI examples fail).
   - Replace `justinrainbow`-ignored `allOf[].if/then` version constraints on `criterion-expression-type-object` (1.0) and `expression-type-object` (1.1/1.2) with draft-07 `oneOf` branches per `type` (`jsonpath` / `xpath` / `jsonpointer`) so invalid/mismatched `version` values (e.g., `jsonpath` + `"not-a-version"`, `jsonpath` + `"xpath-10"`, 1.0 `jsonpath` + `"rfc9535"`) fail `OfficialSchemaRule` immediately in all criterion slots!
2. **Extend semantic criterion rules to cover Action `criteria` AND `jsonpath` versions (`packages/document` + `packages/expression`):**
   - Update `StepCriteriaTypeContextRule`, `StepSuccessCriteriaConditionRule`, and `SuccessCriteriaVersionSupportedRule` to inspect criteria across **all** slots: `step.successCriteria`, `step.onSuccess[].criteria`, `step.onFailure[].criteria`, `workflow.successActions[].criteria`, `workflow.failureActions[].criteria`, `components.successActions[].criteria`, and `components.failureActions[].criteria`.
   - Decide & align policy for `draft-goessner-dispatch-jsonpath-00`:
     - **Option A (Fail-fast parity with XPath):** Extend `SuccessCriteriaVersionSupportedRule` to also check `CriterionType::JsonPath` against `SelectorPluginRegistry::supportedVersions(ExpressionType::JsonPath)` (note: this means `draft-goessner-dispatch-jsonpath-00` fails validation unless a Goessner plugin is bound, matching XPath `xpath-20`/`xpath-30`, and requires updating `OfficialSchemaProseOverridesTest.php:73` to test `OfficialSchemaRule` only—which it already does!).
     - **Option B (Implement Goessner dialect / compatibility alias):** Support `draft-goessner-dispatch-jsonpath-00` in `packages/expression` (either via a dedicated plugin/mode or documented RFC 9535 subset) so valid Arazzo 1.0.1 documents using the only 1.0 Criterion Expression Type Object JSONPath version actually execute without throwing.
3. **Keep vendored `arazzo-1.0.schema.json` verbatim until OAI merges `#338` (or sync on release):**
   - Because `packages/document/resources/schemas/arazzo-1.0.schema.json` mirrors `https://spec.openapis.org/arazzo/1.0/schema/2025-10-15`, keeping repairs in `DefectRepairs` preserves clean upstream diffing; re-sync when `OAI/Arazzo-Specification#338` merges and a new dated 1.0 schema is published.
4. **Long-term root fix (`#20`):**
   - Migrating `OfficialSchemaRule` from `justinrainbow/json-schema ^6.0` to a full draft 2020-12 validator (tracked in **`#20`**) will eliminate the entire class of `unevaluatedProperties` / `dependentRequired` / `allOf[].if/then` drift across all schema objects.

## 7. Epistemic Gaps

- **1.1/1.2 `expression-type-object` `version` optionality:** Upstream `arazzo-1.1.schema.json:574,590-593` has an internal prose-vs-schema contradiction (`"If omitted, the default..."` vs `"required": ["type", "version"]`). Whether Arazzo 1.1 conformance tests expect `type: {type: "jsonpath"}` (without `version`) to pass or fail was not checked against the external `arazzo-conformance` repo; checking the upstream 1.1 conformance suite would close this gap.
- **Full Pest impact of `StepCriteriaTypeContextRule` including `Simple`:** While 0 OAI examples and 0 fixtures fail `type: simple` without `context`, synthetic PHP unit tests across `packages/*/tests/` that pass `new SuccessCriterion(null, '...', CriterionType::Simple)` to `Validator` (e.g. `StepSuccessCriteriaConditionRuleTest.php:41`, `ReceiveStepSuccessCriteriaRuleTest.php:79`) were not exhaustively executed under a modified `StepCriteriaTypeContextRule`; running `composer run test-document` during implementation will confirm whether `Simple` enforcement belongs in `OfficialSchemaRule`/`DefectRepairs` (`dependencies`) only or also in `StepCriteriaTypeContextRule`.

## Metacognitive Audit

Read not recalled; every claim ranked at T1/T2 with direct file reads, `gh api` calls, and live PHP 8.4 validation + runtime reproductions; posteriors drove confidence; falsifiers searched across 19 criterion cases × 3 spec versions + action criteria + all 6 OAI conformance examples + fixtures; question asked was answered; convention audit completed; uncertainties explicitly logged in §7.

````markdown
### 🧬 7. Source Grounding & Code Location

- `packages/document/resources/schemas/arazzo-1.0.schema.json:395-439` — Vendored upstream 1.0 schema containing the exact `OAI/Arazzo-Specification#336` `anyOf` defect plus draft 2020-12 `dependentRequired` and `unevaluatedProperties: false`.

<details><summary><a href="https://github.com/PHP-Arazzo/php-arazzo/blob/acef0a1ac17c1c31efa347acf446d92166893aba/packages/document/resources/schemas/arazzo-1.0.schema.json#L395-L439">packages/document/resources/schemas/arazzo-1.0.schema.json:395-439</a> @ <code>acef0a1</code></summary>

```json
    "criterion-object": {
      "$comment": "https://spec.openapis.org/arazzo/v1.0#criterion-object",
      "type": "object",
      "properties": {
        "context": { "type": "string" },
        "condition": { "type": "string" }
      },
      "anyOf": [
        { "type": "object", "properties": { "type": { "enum": ["simple", "regex", "jsonpath", "xpath"], "default": "simple" } } },
        { "$ref": "#/$defs/criterion-expression-type-object" }
      ],
      "required": ["condition"],
      "dependentRequired": { "type": ["context"] },
      "$ref": "#/$defs/specification-extensions",
      "unevaluatedProperties": false
    }
```

</details>

- `packages/document/src/Validator/Schema/DefectRepairs.php:116-145` — Repairs 1.0 `criterion-object` to accept nested `type: {type, version}`, but leaves `unevaluatedProperties: false`, `dependentRequired`, and `allOf[].if/then` unenforced under `justinrainbow/json-schema ^6.0`.

<details><summary><a href="https://github.com/PHP-Arazzo/php-arazzo/blob/acef0a1ac17c1c31efa347acf446d92166893aba/packages/document/src/Validator/Schema/DefectRepairs.php#L116-L145">packages/document/src/Validator/Schema/DefectRepairs.php:116-145</a> @ <code>acef0a1</code></summary>

```php
    private static function criterionExpressionType(array $defs): array
    {
        $criterion = $defs['criterion-object'] ?? null;
        if (!is_array($criterion)) {
            return $defs;
        }

        $criterion['anyOf'] = [
            [
                'type' => 'object',
                'properties' => [
                    'type' => [
                        'description' => 'The type of condition to be applied',
                        'enum' => ['simple', 'regex', 'jsonpath', 'xpath'],
                        'default' => 'simple',
                    ],
                ],
            ],
            [
                'type' => 'object',
                'properties' => [
                    'type' => ['$ref' => '#/$defs/criterion-expression-type-object'],
                ],
            ],
        ];

        $defs['criterion-object'] = $criterion;

        return $defs;
    }
```

</details>

- `packages/expression/src/Plugins/ValidationRule/SuccessCriteriaVersionSupportedRule.php:55-61` — Checks only `CriterionType::XPath` on `$s->io->successCriteria`, skipping `CriterionType::JsonPath` and all action `criteria`.

<details><summary><a href="https://github.com/PHP-Arazzo/php-arazzo/blob/acef0a1ac17c1c31efa347acf446d92166893aba/packages/expression/src/Plugins/ValidationRule/SuccessCriteriaVersionSupportedRule.php#L55-L61">packages/expression/src/Plugins/ValidationRule/SuccessCriteriaVersionSupportedRule.php:55-61</a> @ <code>acef0a1</code></summary>

```php
        foreach ($doc->workflows as $i => $w) {
            foreach ($w->steps as $j => $s) {
                foreach ($s->io->successCriteria as $k => $c) {
                    if ($c->type !== CriterionType::XPath || $c->version === null) {
                        continue;
                    }
```

</details>

- `packages/document/src/Plugins/ValidationRule/StepCriteriaTypeContextRule.php:20-36` — Only checks `JsonPath`/`XPath`/`Regex` on `$s->io->successCriteria`, excluding `Simple` and action `criteria`.

<details><summary><a href="https://github.com/PHP-Arazzo/php-arazzo/blob/acef0a1ac17c1c31efa347acf446d92166893aba/packages/document/src/Plugins/ValidationRule/StepCriteriaTypeContextRule.php#L20-L36">packages/document/src/Plugins/ValidationRule/StepCriteriaTypeContextRule.php:20-36</a> @ <code>acef0a1</code></summary>

```php
    public function check(ArazzoDocument $doc, SymbolTable $symbols, ErrorCollector $errors): void
    {
        $needsContext = [CriterionType::JsonPath, CriterionType::XPath, CriterionType::Regex];
        foreach ($doc->workflows as $i => $w) {
            foreach ($w->steps as $j => $s) {
                foreach ($s->io->successCriteria as $k => $c) {
                    if ($c->type !== null && in_array($c->type, $needsContext, true) && ($c->context === null || trim($c->context) === '')) {
                        $errors->error(
                            $this->code(),
                            "successCriteria[{$k}] type '{$c->type->value}' requires a context expression.",
                            "/workflows/{$i}/steps/{$j}/successCriteria/{$k}/context",
                        );
                    }
                }
            }
        }
    }
```

</details>

- Commands:
  - `vendor/bin/pest packages/document/tests/Validator/OfficialSchemaProseOverridesTest.php packages/document/tests/Parser/SuccessCriterionParsingTest.php packages/document/tests/Validator/Rules/SuccessCriteriaVersionSupportedRuleTest.php` → 27 passed (56 assertions)
  - Live PHP 8.4 validation matrix (19 criterion cases × Arazzo 1.0.1/1.1.0/1.2.0 + 5 action-criteria cases) → confirmed F1–F5 return `VALID=YES ERRORS(0)` in strict conformance mode
  - Live PHP 8.4 `Expression::make()->evaluateRawSelector(ExpressionType::JsonPath, '$.id', ['id' => 1], 'draft-goessner-dispatch-jsonpath-00')` → throws `SelectorEvaluationException`

### 📊 9. Epistemic Verification Matrix

| Claim | Tier (T1–T4) | Evidence | Verification |
| --- | --- | --- | --- |
| Upstream `#336` + PR `#338` open for 1.0; 1.1/1.2 already use `properties.type.oneOf` | T1 | `arazzo-1.0.schema.json:409-428`, `arazzo-1.1.schema.json:542-559` | `gh api` + direct read |
| Valid nested 1.0 `type: {type, version}` already parses and passes `OfficialSchemaRule` | T1 | `ValueParser.php:125-153`, `DefectRepairs.php:116-145` | `vendor/bin/pest` (27 passed) |
| Flattened `version` & unknown fields silently pass on 1.0/1.1/1.2 | T1 | `DefectRepairs.php:151` (`justinrainbow` skips `unevaluatedProperties`) | Live PHP matrix (`VALID=YES`, 0 errors) |
| `jsonpath` Criterion Expression Type `version` unvalidated; `draft-goessner-dispatch-jsonpath-00` throws at runtime | T1 | `SuccessCriteriaVersionSupportedRule.php:58`, `Rfc9535Engine.php:28` | Live PHP validation + `evaluateRawSelector` |
| Action `criteria` bypass semantic criterion rules & `type: simple` without `context` passes | T1 | `StepCriteriaTypeContextRule.php:22-25`, `SuccessCriteriaVersionSupportedRule.php:57` | Live PHP matrix (`VALID=YES`, 0 errors) |
````
