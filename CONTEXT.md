# php-arazzo — Domain Context & Glossary

This file is the project's shared domain model (CONTEXT.md). It defines the
ubiquitous language used across issues, design reviews, ADRs, and code. Keep it
in sync with the code: when a term's meaning changes, update this file in the
same pull request.

## 1. Project

| Term | Meaning |
|------|---------|
| **php-arazzo** | PHP implementation of the [Arazzo 1.0.1 / 1.1.0](https://www.asyncapi.com/specs/arazzo) spec for describing workflows of API calls. |
| **Monorepo** | Single git repository containing multiple Composer packages under `packages/`, plus `scripts/` and tooling at the root. |
| **`arazzo run`** | CLI command that resolves and executes an Arazzo workflow document: sends HTTP requests, extracts step outputs, evaluates criteria, applies retry/goto/failure semantics, supports single-step targeted execution (`--step` / `-s`) with optional isolated dependency skipping (`--no-deps`), concurrency (`--parallel`), and reports a true result. |
| **`arazzo validate`** | CLI command that lint-checks an Arazzo document: structure, references, expression grammar, parameter/action rules, dependsOn validity, source qualification. |
| **Unified CLI config** | Single typed configuration DTO (`CliConfig`, loaded by `CliConfigLoader`) uniting `ValidatorPolicy`, `DecodePolicy`, `YamlPolicy`, `FetchPolicy`, `ExecutionPolicy`, `HttpPolicy`, `AsyncApiPolicy`, per-source `SourcePolicy` overrides, and optional protocol overrides (`soap`, `rpc`, `mqtt`) across `arazzo.config.php`, `.arazzo.{yaml,yml,json}`, and `arazzo.{yaml,yml,json}` ([ADR-023](docs/adr/ADR-023-unified-cli-policy-configuration.md)). |
| **CLI profile** | Built-in named policy preset (`CliProfile`: `strict`, `local`, `ci`) selected via `--profile` or `ARAZZO_PROFILE`, sitting between `Policy::default()` and config/env/flag overrides in the CLI precedence ladder ([ADR-023](docs/adr/ADR-023-unified-cli-policy-configuration.md)). |

## 2. Conformance

| Term | Meaning |
|------|---------|
| **arazzo-conformance** | The [`api-evangelist/arazzo-conformance`](https://github.com/api-evangelist/arazzo-conformance) scored test suite (SHA `6e93591` is the conformance oracle). php-arazzo targets 100% of scored validation cases (127) and 100% of scored execution cases (14). |
| **Conformance capability manifest** | Machine-readable JSON at `docs/conformance/manifest.json` recording, per capability, whether php-arazzo supports it (`supported` / `partial` / `unsupported` / `not-applicable`), with `evidence` references. Emitted by `scripts/generate-conformance-matrix.php` alongside `docs/CONFORMANCE.md`. |
| **Conformance mode** | Validation mode (`conformance: true` via `ValidationPolicy` / `arazzo validate --policy validation.conformance=true`) where documents must strictly conform to official Arazzo specifications; beyond-spec extensions (such as `invoke` actions and `body`/`querystring`/`metadata`/`variable` parameter locations) are rejected. Default is permissive (`conformance: false`). |
| **Beyond-spec extension** | Proprietary features implemented by php-arazzo outside official Arazzo specifications (e.g. `invoke` action type, `ParameterIn` extensions `body`, `querystring`, `metadata`, `variable`), accepted in permissive mode with dual syntax (`x-*` or bare). |
| **Drift guard** | `scripts/check-conformance-manifest.php`: re-runs the corpus, rebuilds the manifest model, compares to the committed manifest, exits non-zero on mismatch. Runs in CI on every PR. |
| **OAI corpus** | Vendored official OAI Arazzo examples under `packages/core/tests/Conformance/corpus/oai/`. Source of truth for what the manifest claims. |
| **Static conformance** | Document-level parsing and static rule validation against official Arazzo specifications (`arazzo validate --policy validation.conformance=true`, OAI corpus, and `arazzo-conformance` validation cases) without executing live network workflows. |
| **Live scenario conformance** | End-to-end execution of multi-step, multi-protocol Arazzo workflows against live or containerized target services (such as `arazzo run --profile local --json`) verifying outbound wire requests, extracted outputs, criteria, and workflow completion. |

## 3. Execution

| Term | Meaning |
|------|---------|
| **Workflow** | A unit of execution in an Arazzo document, identified by `workflowId`, containing steps. |
| **Step** | An action within a workflow: an `operationId` call, a `workflowId` sub-workflow invocation, or a `successAction`/`failureAction`. |
| **dependsOn** | Declares that a step or workflow must wait for another to complete. Workflow-level `dependsOn` (issue #341) runs dependency workflows before the target. Cross-workflow step `dependsOn` (`$workflows.<id>.steps.<stepId>`, issue #388) references steps in sibling workflows. |
| **Retry** | `onFailure.retry.retryLimit: N` means N+1 total requests (issue #382 R2). |
| **Goto** | Step-level (`onSuccess`/`onFailure`) or workflow-level (`successActions`/`failureActions`) action transferring execution to a target step (`stepId` within current workflow) or workflow (`workflowId` within document), skipping intermediates (issue #382 R3/R4, #343). |
| **Success criteria** | `successCriteria` evaluated via `Expression` across four built-in types: `simple` boolean conditions, `regex` pattern matches, `jsonpath` RFC 9535 non-empty nodelist existence (regardless of falsy node values), and `xpath` `boolean()` semantics over node-sets and scalar results (issues #382 R5, #540). |
| **Sub-workflow (workflowId step)** | A step that references another workflow by `workflowId`; the child runs and its outputs are exposed as `$steps.<childStepId>.outputs` (issue #382 R6). |
| **ExecutionState** | Mutable in-flight working state of an active run (`packages/contracts/src/State/ExecutionState.php` — inputs, step results, outputs, attempts, budget, call stack). Stored in hot state between queued jobs; evictable, not the source of truth for audit or replay. |
| **ExecutionHistory** | Append-only, monotonically sequenced log of execution facts — the canonical source of truth for audit trails, deterministic replay, and lease fencing (`persist-68`). _Avoid_: `EventLedger`. |
| **ExecutionSnapshot** | Immutable, content-hashed (`sha256`), sequence-pinned durable freeze of `ExecutionState` written after terminal steps or joins so workers resume crashed or long-parked runs in O(1) without full-history replay (`persist-70`, `persist-120`). _Avoid_: `SuperstepCheckpoint`. |
| **Runner** | Synchronous, protocol-agnostic, in-process workflow runner facade (`Alama\Arazzo\Runner\Runner`) that executes steps exclusively via `OperationExecutorPluginInterface` plugins. _Avoid_: `RunnerFacade`. |
| **runStep** | Dedicated `RunnerInterface` method executing a targeted step within a workflow (`RunnerInterface::runStep($doc, $stepId, $inputs, $workflowId, $policy)`), implicitly inferring the parent workflow when unambiguous, resolving and executing its transitive upstream dependencies by default or in isolated no-deps mode via `ExecutionPolicy::withNoDeps()`. |
| **AmbiguousStepException** | Fatal exception (`Alama\Arazzo\Runner\Exceptions\AmbiguousStepException`) thrown when `runStep` targets a step ID that exists across multiple workflows in the document and no disambiguating `workflowId` was provided. |
| **UnknownStepException** | Fatal exception (`Alama\Arazzo\Runner\Exceptions\UnknownStepException`) thrown when `runStep` targets a step ID that does not exist in the targeted workflow or document, listing valid step IDs. |
| **Single-step execution** | Execution mode that bounds a workflow run to a target step and its transitive upstream dependencies from `DependencyGraph`, stopping immediately after the target step finishes. |
| **StepRole** | Typed verdict classification enum (`Alama\Arazzo\Runner\Data\Enum\StepRole`: `Standard`, `Dependency`, `Target`) on `StepExecutionResult` designating why a step ran and distinguishing dependencies from the target. |
| **Missing dependency output** | Fatal execution condition (`step.missing_dependency_output`) detected prior to dispatch when a target step in no-deps mode references an upstream step output that was not provided via inputs or initial state. |
| **AsyncRunner** | Durable, queue-driven workflow runner facade (`Alama\Arazzo\Runner\AsyncRunner`) for hosts executing persisted steps and resuming suspended correlations. _Avoid_: `RunnerGraphBuilder`, `AsyncGraphSeams`. |
| **AsyncApiOperationResolver** | Protocol resolver (`Alama\Arazzo\Protocol\AsyncApi\Resolver\AsyncApiOperationResolver`) in `packages/protocol-asyncapi` that dereferences an AsyncAPI step's `channelPath` reference against loaded AsyncAPI sources into a `ResolvedOperation` while preserving real server schemes (`https://`, `mqtt://`, `mqtts://`, etc.). |
| **AsyncAPI wire transport** | Protocol-specific wire plugin implementing `AsyncTransportPluginInterface` and annotated with `#[AsAsyncTransportPlugin(['scheme', ...])]` (e.g., `HttpAsyncTransport` for `http`/`https`), registered in `AsyncTransportRegistry`. |
| **Dual-mode receive** | Execution semantics for AsyncAPI `action: receive` steps (`correlationId` optional): suspends via `PendingCorrelationRegistryInterface` when durable correlation is active with `correlationId` or a push-only transport, or blocks up to `step.flow.timeout` ms (default `AsyncApiPolicy::DEFAULT_RECEIVE_TIMEOUT_MS`) on transports with `supportsBlockingReceive()`. |
| **WorkflowExecutionResult** | Immutable typed outcome returned by `Runner::run()` and `Runner::runStep()`, carrying workflow status (`ExecutionStatus`), outputs, per-step `StepExecutionResult` verdicts, steps spent, call stack, and sequential fallback records. _Avoid_: `ExecutionResult`. |
| **StepExecutionResult** | Immutable typed verdict for a single executed step (`Alama\Arazzo\Runner\Data\StepExecutionResult`), carrying `stepId`, `success`, `outputs`, `error`, and `role` (`StepRole`). _Avoid_: `StepResult`. |
| **Preflight** | Execution-readiness gate run before the first step side effect: validates workflow `inputs` against JSON Schema (always when enabled), step existence (`stepId`), and step operation resolution when `OperationResolverInterface`s are registered. |
| **OperationExecutorRegistry** | Concrete singleton registry (`Alama\Arazzo\Runner\Registries\OperationExecutorRegistry`) holding globally registered `OperationExecutorPluginInterface` plugins ordered by `OperationProtocol`, overridden per-instance via `withExecutor()`. |
| **ExecutionStore** | Single coarse persistence port (`Alama\Arazzo\Runner\ExecutionStoreInterface`) injected into `AsyncRunner` via `withStore()`, owning in-flight execution state, lifecycle status, and pending correlations for OSS durable runs. |
| **Policy (`*Policy`)** | Monorepo-wide convention for immutable rule/limit value objects (`final readonly`, `DEFAULT_*` constants, `::default()`, immutable `with*()` methods — e.g. `DecodePolicy`, `YamlPolicy`, `RetryPolicy`, `ExecutionPolicy`). _Avoid_: `*Options`, `*Settings`, `*Config` on public APIs. |
| **ExecutionPolicy** | Immutable execution rules/limits DTO (`Alama\Arazzo\Runner\Policy\ExecutionPolicy`) configuring budgets (`maxSteps`, `maxWorkflowDepth`, `executionTimeout`), retry, preflight, state TTL, and source-description-scoped policies. |
| **SourcePolicy** | Strict, immutable per-source policy DTO (`Alama\Arazzo\Contracts\Policy\SourcePolicy`) addressed by `sourceDescriptions[*].name`, carrying server overrides, redacted `Credential`s, headers, transport settings, and protocol extensions so API settings never leak across sources. |
| **Tracer** | Vendor-agnostic distributed tracing seam (`Alama\Arazzo\Contracts\Observability\TracerInterface`) shared across I/O and orchestration packages (defaulting to `NullTracer`), bridged to OpenTelemetry via an external adapter (`OtelTracer`). |
| **Clock** | PSR-20 `ClockInterface` time provider injected via `withClock()` (defaulting to `SystemClock`) for deterministic timestamps, retry timing, and replayable execution. |
| **StepExecutionOutcome** | Typed execution outcome value object (`Alama\Arazzo\Contracts\Spec\StepExecutionOutcome`) returned by `OperationExecutorPluginInterface`. Yields `resolved()` for completed steps, `failed()` with typed exception and failure category (`statusCode: null`, never synthetic 500) for failures, or `suspended()` for async correlation, and optionally carries delta `stepsSpent` for nested sub-workflow steps. |
| **TransportException** | Typed exception (`Alama\Arazzo\Contracts\Exceptions\TransportException`) thrown or recorded for network I/O, DNS resolution, connection timeout, socket reset, or transport client failures. |
| **ProtocolException** | Typed exception (`Alama\Arazzo\Contracts\Exceptions\ProtocolException`) thrown for protocol-level framing errors, invalid wire payloads, unexpected content-type mismatches, or malformed responses. |
| **CriteriaException** | Typed exception (`Alama\Arazzo\Contracts\Exceptions\CriteriaException`) thrown or recorded when step or workflow success criteria evaluate to false. |
| **ErrorClassifier** | Centralized error taxonomy classifier (`Alama\Arazzo\Engine\Execution\ErrorClassifier`) in `packages/engine` serving as single source of truth standardizing errors into canonical categories: `transport`, `protocol`, `criteria`, `schema`, `authoring`. |
| **HttpPolicy** | Pure immutable aggregate policy root for `protocol-http` (`Alama\Arazzo\Protocol\Http\Policy\HttpPolicy`), composing `IdempotencyPolicy`, `RateLimitPolicy`, `OutboundSafetyPolicy`, and optional single-level per-source `HttpPolicy` overrides keyed by `sourceDescriptions[*].name`. Carries zero runtime services. _Avoid_: `HttpExecutionPolicy`, `HttpExecutionPolicyCollection`, `OutboundRequestPolicy`. |
| **OutboundSafetyPolicy** | Immutable outbound HTTP safety composite (`Alama\Arazzo\Protocol\Http\Policy\OutboundSafetyPolicy`) inside `HttpPolicy`, composing `RedirectPolicy`, `NetworkPolicy`, and `TransferPolicy`. |
| **RateLimitPolicy** | Immutable outbound HTTP rate-limit and concurrency value object (`Alama\Arazzo\Protocol\Http\Policy\RateLimitPolicy`) inside `HttpPolicy`. _Avoid_: `OutboundRequestPolicy`. |
| **RedirectPolicy** | Immutable HTTP redirect value object (`Alama\Arazzo\Protocol\Http\Policy\RedirectPolicy`) bounding hop limits, TLS downgrade refusal, and cross-origin detection. |
| **NetworkPolicy** | Immutable SSRF target-filtering value object (`Alama\Arazzo\Protocol\Http\Policy\NetworkPolicy`) governing allowed URI schemes, host allow/deny lists, link-local/metadata blocking, and private-network blocking. |
| **TransferPolicy** | Immutable HTTP wire-transfer bounds value object (`Alama\Arazzo\Protocol\Http\Policy\TransferPolicy`) governing response body byte caps and connect timeouts. |
| **IdempotencyPolicy** | Immutable HTTP idempotency header value object (`Alama\Arazzo\Protocol\Http\Policy\IdempotencyPolicy`) configuring automatic idempotency key injection without leaking runtime injector services into `HttpPolicy`. |
| **ExecutionTimeoutException** | Typed runner exception (`Alama\Arazzo\Runner\Exceptions\ExecutionTimeoutException`, error code `transport.execution_timeout`) thrown by `WorkflowExecutor` when cumulative workflow wall-clock duration exceeds `ExecutionBudgets::$executionTimeout`. |
| **Workflow call stack** | Active ancestor `workflowId` chain for the current execution, pushed on sub-workflow entry and popped on return so recursive cycles fail (`WorkflowCycleException`) while sequential sibling invocations succeed. _Avoid_: Visited workflow history. |
| **Workflow depth (`maxWorkflowDepth`)** | Maximum permitted height of the **Workflow call stack** including the root workflow (`1` forbids sub-workflows; `2` allows root → child). Exceeding it throws `WorkflowDepthExceededException`. |
| **Step budget (`maxSteps` / `stepsSpent`)** | Shared, monotonically increasing count of all executed steps across a root workflow, its `dependsOn` prerequisites, and all nested sub-workflows (counting both the delegating sub-workflow step and each child step). Exceeding it throws `StepBudgetExceededException`. |
| **JSONPath admission budget** | Bounded resource ceiling applied to RFC 9535 JSONPath evaluation — covering expression length, selector depth, visited nodes, and result-set size — so untrusted queries cannot exhaust CPU or memory. _Avoid_: `JsonPathLimits`, `QueryQuota`. |

## 4. Validation

| Term | Meaning |
|------|---------|
| **RuleSet** | Collection of validator rules in `packages/document/src/Validator/RuleSet.php`. |
| **ValidatorPolicy** | Immutable validation policy value object (`Alama\Arazzo\Contracts\Validation\ValidatorPolicy`) configuring per-rule severity overrides, disabled rules, strict validation mode, and conformance gating. _Avoid_: `ValidatorOptions`, `ValidatorConfig`. |
| **Source qualification** | Requiring `operationId` to be source-qualified (e.g. `sourceName.operationId`) only when multiple non-arazo sources exist; single source allows unqualified (issue #388 R2/C1). |
| **Cross-workflow dependsOn** | Validator accepts `$workflows.<id>.steps.<stepId>` in `dependsOn` (issue #388 R1). |
| **Strict validation** | Default `true`: outbound request bodies and parameters, as well as inbound responses, are validated against the OpenAPI operation schema (issues #334, #333). Violations fail the step locally before dispatch (requests) or after receipt (responses). Opt-out per step via `x-strict-validation: false`. |
| **RequestValidatorInterface** | Public contracts seam (`Alama\Arazzo\Contracts\Interfaces\RequestValidatorInterface`) for protocol packages to validate outbound request parameters and bodies against operation schemas before transport dispatch. |
| **RequestSchemaValidator** | OpenAPI 3.0/3.1 request schema validator (`Alama\Arazzo\Protocol\Http\Execution\RequestSchemaValidator`) in `protocol-http` validating routed parameters and request bodies prior to PSR-18 dispatch. |
| **Reference resolution (validate)** | `operationId` is resolved against locally-loaded source operations; `$sourceDescriptions.<name>` and `$components.<type>.<name>` are checked against the symbol table. Local sources resolve offline; unreachable remote sources are skipped, never fail validation (issue #384). |
| **Source resolution seam** | Performed in `cli` (`ValidateCommand` → `SourceLoader`); the `document` validator never imports `sources` (issue #384). |
| **Resolve mode (`--resolve-sources`)** | Opt-in validation mode in `arazzo validate` that fetches, parses, and validates the reachability, parseability, and declared type of each source description. _Avoid_: Fetch mode, source check mode. |
| **Source reachability** | The property that a source URL can be retrieved and parsed within fetch policy bounds without transport failure, missing file, or protocol refusal. _Avoid_: Source availability, source connectivity. |
| **Source resolution collection** | Immutable collection of per-source resolution states (`SourceResolutionCollection`) carried on `SymbolTable` to transport source integrity diagnostics across the CLI/document package boundary without I/O coupling. |
| **Source inspection result** | Composite result value object (`SourceInspectionResult`) emitted by `Sources::inspectSources()` binding `SourceResolutionCollection` and `KnownOperations` for single-pass source validation. |
| **Replacement target uniqueness** | Within a step's `requestBody.replacements`, each `target` must be distinct. Duplicate targets are rejected with error code `step.request_body_replacements_duplicate_target` pointing to the duplicate entry. |
| **ExpressionSite** | Value object carrying JSON Pointer, `Expression`, symbol table reference, `currentStepId`, and traversal `context` identifying an expression site in an Arazzo document for static validation rules. |
| **ExpressionWalker** | Internal traversal engine in `packages/expression` that yields `ExpressionSite`s across workflows, steps, and action flows (criteria and parameters) for static analysis. |

## 5. Sources & Identification

| Term | Meaning |
|------|---------|
| **Retrieval URI** | The physical transport address or filesystem path from which a document was retrieved (e.g., `file:///specs/doc.arazzo.yaml`, `https://api.example.com/doc.arazzo.yaml`). Stored on `SourceDocument::$canonicalUri` for backward compatibility, and on `SourceIdentity::$retrievalUri`. _Avoid_: `PhysicalUri`, `FetchAddress`, `FetchPath`. |
| **Resolved target URI** | The absolute URI obtained by resolving a source description's `url` against the owning document's base URI, before retrieval. Identifies the location a source is expected to come from. Equal to the Retrieval URI of a document fetched in that resolution; may differ from the Retrieval URI of a document located through its Identity URI (`$self`). _Avoid_: Canonical target, fetch URL, physical target. |
| **Identity URI (`$self`)** | The author-declared, permanent canonical identifier of the document declared in the root `$self` property (Arazzo 1.1.0 §5.2). MUST NOT contain a fragment. When relative, it is resolved against the Retrieval URI. Stored on `SourceDocument::$selfUri` and `SourceIdentity::$selfUri`. _Avoid_: `DocId`, `DocumentUri`. |
| **Base URI** | The URI against which relative references (e.g., `sourceDescriptions[*].url`) within the document are resolved. RFC 3986 §5.1 hierarchy: equals **Identity URI** if present; falls back to **Retrieval URI** when absent. Exposed via `$sourceDoc->baseUri()`. |
| **Canonical URI** | Historically in `php-arazzo`, `$canonicalUri` held the normalized Retrieval URI. Under Arazzo 1.1.0, the true canonical URI is the Identity URI (`$self`). The property `SourceDocument::$canonicalUri` is retained for backward compatibility and is equivalent to the Retrieval URI. |
| **SourceIdentity** | Immutable value object (`Alama\Arazzo\Contracts\Spec\SourceIdentity`) binding a document's `retrievalUri`, optional `selfUri`, and resolved `SourceDocument`. |
| **SourceIdentityCollection** | Immutable collection of `SourceIdentity` entries providing O(1) identity-first then retrieval-location-second lookup, enforcing idempotency and rejecting duplicate `$self` claims from different retrieval locations. |
| **AsyncApiSourceNormalizer** | Format normalizer (`Alama\Arazzo\Sources\Plugins\SourceNormalizer\AsyncApiSourceNormalizer`) implementing `SourceNormalizerInterface` with `#[AsSourceNormalizerPlugin(SourceType::Asyncapi)]`, indexing AsyncAPI 2.x and 3.x channels and operations into `ResolvedOperation` records. |
| **Channel address resolution** | Dereferencing a step's `channelPath` reference against an AsyncAPI source to determine the concrete transport URL by combining the synthesized server base URL with the channel path/address and interpolating `{param}` path variables. |

## 6. Packages

| Package | Role |
|---------|------|
| `packages/contracts` | State model: `ExecutionState`, `WorkflowContext`, `WorkflowDataMap` (workflow-output map owner — issue #341). |
| `packages/document` | Document parsing & validation rules (issues #388, document-level bugfixes). |
| `packages/expression` | Unified `Expression` (`ExpressionInterface`) facade: runtime expression parsing, JSONPath/XPath selectors (ABNF strictness, issue #386), and `Criteria\*` success criteria evaluation (issue #382 R5, ADR-019). |
| `packages/engine` | Transport-agnostic request pipeline helpers (`RequestCompiler`, `StepParameterMerger`, `IdempotencyKeyInjector`) and runtime state/policy/telemetry utilities. |
| `packages/runner` | Protocol-agnostic execution engine: `Runner` (sync), `AsyncRunner` (durable/queue), `WorkflowExecutionResult`, `StepExecutionResult`, `Preflight`, and workflow lifecycle events. |
| `packages/protocol-asyncapi` | Multi-transport AsyncAPI execution domain (`AsyncApiProtocol`, `AsyncApiPolicy`, `AsyncTransportRegistry`, `AsyncApiOperationResolver`, `AsyncApiStepExecutor` with dual-mode `send`/`receive`). |
| `packages/protocol-http` | PSR-18 HTTP/OpenAPI protocol slice (`HttpProtocol`, `HttpStepExecutor`, `HttpAsyncTransport`, request and response schema validation). |
| `packages/sources` | Source resolution & reachability (`Sources`, `SourceNormalizerRegistry`). |
| `packages/cli` | Console terminal edge: ships the `arazzo` executable binary (`bin/arazzo`), providing `run`, `validate`, `list-workflows`, `explain`, and `render` commands. |

## 7. Architecture decisions (ADRs)

| ADR | Decision | Issue |
|-----|----------|-------|
| ADR-001 | Strict response validation default (`true`) — semantic BC break | #334 |
| ADR-002 | Conformance capability manifest + drift guard | #340 |
| ADR-003 | Runner semantics: retry/goto/criteria/workflowId via shared seam | #382 |
| ADR-004 | Cross-workflow dependsOn + source qualification in RuleSet | #388 |
| ADR-005 | Validation degrades gracefully on unreachable remote sources | #384 |
| ADR-006 | Document package public interface & preflight boundary | #447 |
| ADR-007 | Expression package public interface & unified plugin registries | #457 |
| ADR-008 | `As<Name>Plugin` attributes & `src/Plugins/<Name>` directory convention | #457 |
| ADR-009 | Runner package public interface (`Runner` / `AsyncRunner`), `ExecutionStore`, `ExecutionPolicy` & protocol-agnostic execution | — |
| ADR-010 | Monorepo observability tiers, vendor-agnostic `TracerInterface` & `*Policy` value-object standard | — |
| ADR-011 | Static expression walking for action criteria & parameters with step/workflow context isolation | #344 |
| ADR-012 | Validator policy, `contracts` placement & collector severity interception | #346 |
| ADR-013 | Outbound request schema validation default (`true`) & RequestValidatorInterface seam | #333 |
| ADR-014 | Gating beyond-spec extensions via ValidatorPolicy & dual x-* naming | #171 |
| ADR-015 | Validation source reachability data carrier and dedicated integrity rules | #331 |
| ADR-016 | AsyncAPI channelPath resolution and source normalization | #169 |
| ADR-017 | Runner single-step execution mode and execution result domain types (`WorkflowExecutionResult`, `StepExecutionResult`) | #370 |
| ADR-018 | Transport failure typed exceptions, synthetic 500 elimination & unified HttpPolicy | #24 |
| ADR-019 | Merge `evaluation` into `expression` and unify entry point as `Expression` (`ExpressionInterface`) | #569 |
| ADR-020 | Strict RFC 9535 JSONPath conformance and removal of non-RFC-9535 filter dialects | #544 |
| ADR-021 | Source document cache identity by Resolved target URI and seeded-document target agreement | #550 |
| ADR-022 | Multi-transport AsyncAPI domain (`packages/protocol-asyncapi`), `AsyncTransportPluginInterface`, dual-mode `receive`, and `HttpAsyncTransport` | #737 |
| ADR-023 | Unified CLI policy configuration (`CliConfigLoader`), `--profile` presets, `--policy` dot-path overrides, precedence, and `--json` output | #738 |

## 8. How to update this file

When a design decision changes a term above, update CONTEXT.md in the same pull request as the implementation. Do not let the glossary drift from the code.
