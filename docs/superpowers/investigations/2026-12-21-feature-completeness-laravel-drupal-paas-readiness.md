# Investigation — Feature Completeness, Laravel/Drupal & PaaS Readiness, and GitHub Issue Backlog Audit

- **Date:** 2026-12-21
- **Focus:** `architecture` · `security` · `conformance` · `general` · **Depth:** `deep`
- **Owner:** `arazzo-detective`
- **Code Anchor:** Local `main` @ `b7cf9c92` (`origin/main` @ `acef0a1a`, which adds merged PRs `#640` RPC wire profiles & `#641` root/core READMEs; open PRs `#637` `#535`, `#638` `#527`, `#639` `#554` noted inline)
- **Question:** How feature-complete is `php-arazzo` across the Arazzo 1.0/1.1 spec and its 11 packages, how ready is it for integration into **Laravel (11/12/13)**, **Drupal (10/11)**, and a **multi-tenant PaaS**, which of the **164 open GitHub issues** are valid vs stale/resolved/duplicated, and what new issues must be filed?

> **Executive Verdict (Tier 1 / Empirical):**
> 1. **Core Arazzo 1.0/1.1 Engine — Strong Foundation (~75–80% feature-complete), Not Yet GA-Complete:** Parsing, validation (60 rules, `123/127` conformance), RFC 9535 JSONPath, HTTP/OpenAPI 3.0–3.1 sync execution, HTTP SSRF hardening (`SafeHttpDispatcher`), and WSDL 1.1/Proto3 basics are solid. Key gaps remain in **cross-document workflows**, **document bundling**, **XML HTTP payloads**, **`in: querystring`/`x-body` runtime routing**, **nested `x-*` extensions**, **GraphQL (stubbed only)**, **AsyncAPI broker transport (HTTP-only)**, **XPath 3.1 (shim)**, **true 2020-12 JSON Schema**, **Sync/Async control-flow parity**, and **Protobuf nested messages/HTTP/2 gRPC**.
> 2. **Laravel (11/12/13) & Drupal (10/11) Readiness — Framework-Pure Core, Blocked on Packaging, Symfony/OTel Dependencies, DI Seams & Custom Step Handlers:** Zero `Illuminate`/`Drupal` leakage in `packages/*/src/`, and clean PSR-3/14/17/18/20 seams. **Hard blockers:** `@dev` constraints + no subtree-split, `symfony/{yaml,console}: ^7.0` + `cebe/php-openapi` blocking **Drupal 10 (Symfony 6.4)** and **Laravel 13 on Symfony 8**, mandatory `open-telemetry/{sdk,exporter-otlp}` in `arazzo-engine` forcing `google/protobuf` + 2 Composer plugins (`php-http/discovery`, `tbachert/spi`) onto every consumer, `Document::resolveValidator()` ignoring injected `$validator`, mutable `ValidationRuleRegistry` singleton, `PluginDiscovery` ignoring Drupal module enablement, missing `Sources::withCache()`, unwired `ExecutionStoreCorrelationBridge`, `ExecuteStepJob` full-AST serialization, unserializable `Throwable` in PSR-14 events, and **0% implementation** of `x-handler` / `StepHandlerResolverInterface` (drafted in `docs/database-schema.md`).
> 3. **Multi-Tenant PaaS Readiness — NOT READY (Hard Security, Concurrency & Isolation Blockers):** Do **not** run untrusted tenant workflows yet. Live blockers include **SSRF + arbitrary local file read in `packages/sources`** (`HttpFetcher`/`LocalFetcher`), a **live IPv6 `%zone` SSRF bypass in `protocol-http`** (`[fe80::1%25eth0]`), the **live octal IPv4 SSRF bypass in SOAP/RPC (`#636`)**, **4 unprotected Regex ReDoS sites + unbounded XPath**, **30s exclusive execution lock held across outbound HTTP/SOAP/RPC I/O**, **no CAS/`stateVersion`/lease fencing** on `ExecutionStoreInterface`, **no `tenantId`/metadata scoping**, **process-local `usleep`-blocking `OutboundRateLimiter`**, **unbounded non-tenant caches**, **cleartext secrets in state/events/spans**, **no cancellation or expired-correlation sweeper**, **no `ExecutionHistory`/`ExecutionSnapshot`**, **no immutable definition versioning**, and **blocking `SimpleSpanProcessor` + `STDOUT` hazard in `OtelSetup`**.
> 4. **GitHub Backlog Validation (164 Open Issues):** **17 open issues should be closed immediately** (6 deleted-package issues, 7 already implemented in code or empty epics, 4 duplicates/superseded), **16+ open issues need label/scope refreshes**, and **18 concrete new issues** should be filed to cover verified gaps not tracked anywhere today.

---

## Epistemic Tier Summary

| Claim | Tier | Anchor |
|---|---|---|
| `NetworkPolicy::default()->withBlockPrivateNetworks(true)->allowsHost('[fe80::1%25eth0]')` returns **`true`** (live IPv6 zone-ID SSRF bypass in `protocol-http`); `SoapPolicy`/`RpcOutboundSafetyPolicy` return **`true`** for `0177.0.0.1` (`#636`) | T1 | Live PHP 8.4 probe (`2026-12-21`); `packages/protocol-http/src/Execution/IpNetworkMatcher.php:42-50`; `SoapNetworkMatcher.php:71-78`; `RpcIpNetworkMatcher.php:70-77` |
| `packages/sources` `HttpFetcher` has zero SSRF protection & buffers full body before `maxBytes`; `LocalFetcher` allows arbitrary file read (`file:///etc/passwd`) and `FetchPolicy` enables `file` by default | T1 | Direct read: `HttpFetcher.php:46-90`, `DefaultFetchers.php:20-28`, `LocalFetcher.php:16-44`, `FetchPolicy.php:22` |
| `StepExecutionWorker` holds a hardcoded 30s execution lock **across outbound network I/O**; `ExecutionStoreInterface::saveState()` has no CAS/versioning; `AsyncExecutionGraphAssembler::start()` never persists initial state before dispatching Step 1 | T1 | Direct read: `StepExecutionWorker.php:118-157`, `ExecutionStoreInterface.php:25`, `AsyncExecutionGraphAssembler.php:59-68` |
| `packages/engine/composer.json:14-17` hard-requires `open-telemetry/{sdk,exporter-otlp}` pulling `google/protobuf` + Composer plugins `php-http/discovery` & `tbachert/spi` into every host; `symfony/{yaml,console}: ^7.0` + `cebe/php-openapi` block Drupal 10 & Laravel 13 on Symfony 8 | T1 | Direct read: `packages/*/composer.json`, `composer.lock` (`laravel/framework v13.46.0`, `cebe/php-openapi 1.8.0`) |
| `Document::resolveValidator()` ignores constructor-injected `$this->validator` and always builds via static singleton `ValidationRuleRegistry::make()`; `Sources` has no `withCache()` despite requiring `psr/simple-cache: ^3.0` | T1 | Direct read: `packages/document/src/Document.php:47-53,127-135`, `ValidationRuleRegistry.php:24,48`, `packages/sources/src/Sources.php`, `packages/sources/composer.json:16` |
| `x-handler` / `StepHandlerResolverInterface` / `x-before-handlers` / `x-after-handlers` are **0% implemented**; nested `x-*` extensions are dropped on all child Spec DTOs | T1 | Direct read + grep: `docs/database-schema.md:104-179`, `Parser.php:83-95`, `StepParser.php:142-150`, `StepOperationTargetPresentRule.php:23-61` |
| 164 open GitHub issues audited: 17 closable immediately (`#42`, `#104`, `#105`, `#109`, `#110`, `#111`, `#126`, `#128`, `#133`, `#239`, `#310`, `#348`, `#454`, `#494`, plus duplicates `#96`, `#100`, `#174`); 3 open Wave 6A PRs (`#637–#639`) + 2 merged on `origin/main` (`#640`, `#641`) | T1/T2 | Live GitHub REST API dump (`open-issues.json`, `open-prs.json`, `milestones.json`) cross-checked directly against `packages/*/src/` (`SourcePolicyApplicator.php:29-294`, `MessageRefRequiresReceiveRule.php:29-60`, `RetryPolicy.php:28-105`, `ReferenceKind.php:13`, `docs/CODING-STANDARDS.md`) |

---

## 1. Ontological Map

### 1.1 Monorepo Topology (11 Packages, PHP `^8.4`)
- `packages/contracts` (`php-arazzo/arazzo-contracts`): Spec DTOs, `ExecutionState`, `WorkflowContext`, `SourcePolicy`/`Credential`, `TracerInterface`, `SystemClock`, `PluginDiscovery`, `ReferenceKind`.
- `packages/document` (`php-arazzo/arazzo-document`): `Document`, `Parser`, `StepParser`, `ValueParser`, `ComponentsParser`, `Loader`, `Validator`, `RuleSet` (60 rules), `InputsSchemaValidator`, `YamlSecurityScanner`, `ValidationRuleRegistry` (static singleton).
- `packages/expression` (`php-arazzo/arazzo-expression`): `Expression`, `Parser`, `ExpressionEvaluator`, `StepReferenceResolver`, `Rfc9535Engine` (`JsonPathBudget`), `DomXpathEvaluator`, `Xpath31Evaluator` (1.0 shim), `BuiltInCriterionEvaluator`, `PayloadReplacer`, `ExpressionWalker`, `MessageRefRequiresReceiveRule`.
- `packages/engine` (`php-arazzo/arazzo-engine`): `RequestCompiler`, `StepParameterMerger`, `ReusableParameterResolver`, `ScalarSchemaValidator`, `RetryPolicy`, `FileStateStore`, `FileLockStrategy`, `OtelSetup`, `OtelTracer`, `OtelSpan` — **hard-requires `open-telemetry/{api,context,sdk,exporter-otlp}` and `cebe/php-openapi`**.
- `packages/sources` (`php-arazzo/arazzo-sources`): `Sources`, `DefaultSourceResolver`, `SourceInspector`, `HttpFetcher`, `LocalFetcher`, `CachedFetcher` (`@internal`, unwired), `OpenApiSourceNormalizer` (3.0/3.1), `AsyncApiSourceNormalizer` (2.x/3.x).
- `packages/runner` (`php-arazzo/arazzo-runner`): `Runner` (sync), `AsyncRunner` (durable/queue), `WorkflowExecutor`, `StepExecutor`, `WorkflowEngine`, `WorkflowNavigator`, `StepExecutionWorker`, `WorkerStateSynchronizer`, `StepOutcomeHandler`, `CorrelationResumer`, `ExecutionStoreInterface`, `DefinitionStoreInterface`, `ExecutionStoreCorrelationBridge` (`@internal`, unwired), 9 PSR-14 `Events/*`, `ExecuteStepJob`.
- `packages/protocol-http` (`php-arazzo/arazzo-protocol-http`): `HttpProtocol`, `HttpStepExecutor`, `DefaultOpenApiExecutor`, `SafeHttpDispatcher`, `GuzzleHandlerInspector`, `OutboundSafetyGuard`, `IpNetworkMatcher`, `HostResolver`, `OutboundRateLimiter`, `SourcePolicyApplicator`, `RequestCredentialRedactor`, `OpenApiDocumentLoader`, `AsyncApiStepExecutor`.
- `packages/protocol-soap` (`php-arazzo/arazzo-protocol-soap`): `SoapProtocolExtension`, `WsdlSourceNormalizer` (1.1 only), `SoapOperationExecutor`, `SoapEnvelope`, `SoapRequestBuilder`, `SoapFaultMapper`, `XsdResponseValidator`, `SoapOutboundSafetyGuard`, `SoapNetworkMatcher`. *(No standalone `SoapProtocol` facade.)*
- `packages/protocol-rpc` (`php-arazzo/arazzo-protocol-rpc`): `RpcProtocolExtension`, `ProtoParser`, `ProtoSourceNormalizer`, `RpcOperationExecutor`, `RpcRequestBuilder`, `RpcMessageCodec`, `RpcWireProfile` (updated in PR `#640` on `origin/main`), `RpcOutboundSafetyGuard`, `RpcIpNetworkMatcher`. *(No standalone `RpcProtocol` facade.)*
- `packages/cli` (`php-arazzo/arazzo-cli`): 5 registered Symfony Console commands (`validate`, `list-workflows`, `explain`, `run`, `render`), plus unregistered `ArazzoGenerator` / `OpenAiClient` and unwired `CliRunner`.
- `packages/core` (`php-arazzo/arazzo-core`): `Arazzo` (static facade), `ArazzoFactory`, global `arazzo()` helper (`functions.php`).

### 1.2 Deleted Packages Still Referenced in Docs / Open Issues
- `packages/laravel` (extracted out; still referenced in root `composer.json:3`, `docs/architecture/06-laravel-integration.md`, `docs/database-schema.md`, and issues `#42`, `#109`, `#110`, `#128`, `#194`, `#196`).
- `packages/events` (merged into `packages/runner`; still referenced in issues `#19`, `#93`, `#107`, `#126`, `#337`).
- `packages/runtime` (merged into `packages/engine`; still referenced in issues `#19`, `#26`, `#82`, `#100`, `#105`, `#107`, `#108`, `#133`).
- `packages/evaluation` (merged into `packages/expression` in PR `#570`; still referenced in `#150`, `#310`, `#311`).

---

## 2. Source Reliability Map

| Fact | Rank | Source |
|---|---|---|
| Live SSRF probes (`[fe80::1%25eth0]` HTTP = `true`, `0177.0.0.1` SOAP/RPC = `true`, `NetworkPolicy::DEFAULT_BLOCK_PRIVATE_NETWORKS = false`) | 1 | Live PHP 8.4 execution against `vendor/autoload.php` (2026-12-21) |
| All `packages/*/src/` feature, security, concurrency, DI, and serialization audits | 1 | Direct file reads with exact `file:line` anchors across all 11 packages |
| Composer version constraints, transitive OTel/protobuf/Composer-plugin graph, Laravel 13 / Symfony 8 constraints | 2 | Direct reads of all 11 `packages/*/composer.json`, root `composer.json`, and `composer.lock` |
| GitHub open issues (164), open PRs (4), and milestones (5) | 2 | Live REST API fetch via `gh api --paginate` (`open-issues.json`, `open-prs.json`, `milestones.json`, 2026-12-21) |
| Arazzo 1.0.1 / 1.1.0 / 1.2 draft requirements (`$self`, `timeout`, `$message`, `in: querystring`, `Reusable`, `x-*`) | 3 | `docs/superpowers/investigations/2026-11-09-arazzo-1-1-spec-gap-analysis.md`, `docs/CONFORMANCE.md`, `docs/database-schema.md`, vendored schemas |
| Drupal 10/11 & Laravel 11–13 runtime/ecosystem norms (Symfony 6.4/7/8, Drupal `http_client`, `QueueInterface`, `LockBackendInterface`, `CacheBackendInterface`, Octane/Swoole) | 4 | Framework architecture knowledge — verify exact host constraints via `composer why` in target Laravel/Drupal host projects |

---

## 3. Justification Chain (Key Claims, Priors → Evidence → Posteriors & Falsifiers)

### Claim 1 — Feature Completeness: Solid Core Arazzo 1.0/1.1 Engine, With Specific Spec & Multi-Protocol Gaps
- **Prior:** Medium-high — 30+ PRs merged across Waves 1–6A suggested near-100% feature completeness.
- **Evidence (Rank 1):**
  - **Strong / Shipped:** Full 1.0/1.1 parsing including `Reusable` parameters (`ValueParser.php:30-39`, `ReusableParameterResolver.php:25-47`), 60 validation rules + `MessageRefRequiresReceiveRule.php:29-60`, RFC 9535 `Rfc9535Engine`, OpenAPI 3.0/3.1 normalization + server variables + security scheme injection (`SourcePolicyApplicator.php:29-294`), HTTP request/response schema validation, WSDL 1.1 + SOAP 1.1/1.2 Faults (with PR `#639` wiring outputs/XSD/SourcePolicy), Proto3 codec + Connect/Twirp/gRPC-Web (merged in PR `#640` on `origin/main`), sync `retryAfter` (PR `#638`), `RequestCompiler` scalar/`{}` + `in: cookie` (PR `#637`).
  - **Verified Gaps / Stubs:**
    1. **Cross-document workflows & bundling (`#83`, `#84`, `#592`):** Zero bundler; `SubWorkflowStepExecutor.php:51`, `SubWorkflowInvoker.php:38`, `WorkflowEngine.php:225`, `WorkflowExecutor.php:246` only query local `$document->findWorkflow()`; `$sourceDescriptions.<name>.<workflowId>.outputs.*` returns `null` (`ExpressionEvaluator.php:111-115`); `SourceDescriptionCollection::hasExternalSourceFor()` (`:59-64`) checks `$name.` instead of `$sourceDescriptions.$name.`.
    2. **Nested `x-*` specification extensions:** Only root `ArazzoDocument::$specificationExtensions` (`Parser.php:83-95`) and 3 hardcoded step flags (`StepParser.php:147-149`) exist; all other child `x-*` keys are dropped.
    3. **Runtime `ParameterIn` gaps:** `in: querystring` (Arazzo 1.1) and `in: x-body` fall into `$auto` → emitted as regular query params (`RequestCompiler.php:63-68`, `DefaultOpenApiExecutor.php:152`); `ParameterQuerystringOperationShapeRule.php:39-51` is a stub; `in: x-variable` has no executor.
    4. **`step.timeout` unit/type mismatch:** `StepTimeoutRequires11Rule.php:42` describes seconds, `StepParser.php:144` parses `optionalInt()` (rejecting floats), while `StepFlow.php:24,97-100` divides by `1000.0` (ms).
    5. **Control flow gaps:** Backward `goto` stalls (`WorkflowNavigator.php:102`, `StepExecutionWorker.php:134-136` — `#528`); `retry` with repair `workflowId` checks current `$stepId` in target workflow (`WorkflowEngine.php:206-208` — `#82`); sync `WorkflowExecutor.php:334-338` lacks `TransitionType::Invoke` return-to-parent; cross-workflow step `dependsOn` fails at runtime (`WorkflowNavigator.php:118-122`); `WorkflowEngine::evaluateWorkflowOutputs()` (`:96-100`) ignores `Selector` outputs; `WorkflowEngine::bindGotoParameters()` (`:254-257`) skips `Reusable` params; `StepParameterMerger` merges before `ReusableParameterResolver`; CLI `--parallel` is a no-op (`RunExecutor.php:89`, `RunOutputRenderer.php:34-38` — `#368`/`#369`).
    6. **XML HTTP payloads (`#16`, `#113`, `#115`, `#552`):** `DefaultOpenApiExecutor.php:210-218` only serializes exact `application/json` (falls back to `http_build_query`); `HttpStepExecutor.php:123-127` omits `rawBody` when extracting HTTP outputs.
    7. **Protocols & Schema engines:** `GraphQL` (`SourceType::Graphql`) has **zero** normalizer/executor; `AsyncAPI` `send` is HTTP-POST-only (`AsyncApiStepExecutor.php:226-273`, discards response/outputs); `Swagger 2.0` (`#167`) & `WSDL 2.0` (`#77`) rejected; `Xpath31Evaluator.php:53,65` is a 1.0 shim (`#303`); `justinrainbow/json-schema ^6.0` is draft-04/07 with `DefectRepairs` workarounds (`#20`); `RpcMessageCodec` lacks nested messages/`map`/`enum`/`oneof`/imports/compressed frames & HTTP/2 trailers; `Interaction` steps (`#189–#195`) have no executor and no `$interaction.*` root; `DocUnknownFieldRule.php:36` rejects `$self` on `1.2.*`; `SourcePolicyApplicator.php:231` skips `$ref` `securitySchemes`.
- **Posterior:** **Very High (T1)** → Fact: core HTTP/OpenAPI Arazzo 1.0/1.1 authoring & sync execution is strong, while multi-document, async, XML, GraphQL, advanced RPC/SOAP, and 1.1/1.2 corner cases have concrete, cataloged gaps.
- **Falsifier:** Would be falsified if `packages/protocol-graphql`, a bundler class, or runtime `in: querystring` handling existed; grep & direct reads across all 11 packages confirmed none exist.

### Claim 2 — Laravel (11/12/13) & Drupal (10/11) Readiness: Clean Core, Blocked by Packaging, Dependencies, DI Bugs & Missing `x-handler` Seam
- **Prior:** Medium — expected `php-arazzo` to drop straight into Laravel and Drupal once `@dev` constraints are fixed.
- **Evidence (Rank 1 & 2):**
  1. **Composer Matrix Blockers:** `php: ^8.4` across all 11 packages; `symfony/{yaml,console}: ^7.0` blocks **Drupal 10 (Symfony 6.4)** and **Symfony 8 (Laravel 13)**; `cebe/php-openapi: ^1.7` hard-caps `symfony/yaml` at `^7.0` even if Arazzo loosens its own constraint; `guzzlehttp/guzzle: ^7.9` blocks Guzzle 8 (allowed by Laravel 13) and older Drupal 10 locks (`7.5–7.8`); `packages/engine/composer.json:14-17` hard-requires `open-telemetry/{sdk,exporter-otlp}`, forcing `google/protobuf` and two Composer plugins (`php-http/discovery`, `tbachert/spi`) onto every Laravel/Drupal site.
  2. **DI & Long-Lived Runtime Bugs:** `Document::resolveValidator()` (`packages/document/src/Document.php:127-135`) ignores injected `$this->validator`; `ValidationRuleRegistry::$instance` (`:24,48`) is a mutable static singleton (unsafe under Laravel Octane / FrankenPHP / Drupal container rebuilds); `PluginDiscovery` (`:19-22`) auto-loads all Composer-installed packages regardless of Drupal `core.extension` module enablement; `Expression` & `HttpProtocol` have private constructors requiring factory wiring in Drupal `services.yml`; `Sources` requires `psr/simple-cache: ^3.0` (`composer.json:16`) yet exposes no `withCache()` method; `ArazzoFactory` has no `withStore()`/`withDefinitions()`/`withQueueDriver()`/`withLockManager()` builders and never wires `ExecutionStoreCorrelationBridge`.
  3. **HTTP Client Interop:** Drupal's `http_client` (`GuzzleHttp\Client` + `HandlerStack` + `Proxy::wrapStreaming(Curl)`) **passes** `GuzzleHandlerInspector` cleanly (`:78-137`). However, **Laravel `Http::fake()` / Guzzle `MockHandler`** and **Symfony `Psr18Client`** (or PSR-18 decorators wrapping Guzzle) are **rejected fail-closed** unless `TransferPolicy::withAllowUnsafeClient(true)` is set, and `HttpProtocol` does not expose `withHostResolver()`.
  4. **Custom Framework Step Handlers (Laravel Actions / Drupal Plugins / ECA):** `x-handler`, `x-before-handlers`, `x-after-handlers`, and `StepHandlerResolverInterface` exist **only in `docs/database-schema.md:104-179`** (0% in `packages/*/src/`). Because `Step` drops nested `x-*` and `StepOperationTargetPresentRule` enforces a closed union, bridging a Laravel Action or Drupal Plugin today requires fragile workarounds.
  5. **Queue & Events:** `ExecuteStepJob` (`:14-19`) embeds full `Step` AST + full `WorkflowContext` (not `JsonSerializable`); `AsyncExecutionGraphAssembler::start()` (`:59-68`) never calls `$store->saveState()` before dispatching Step 1; `RunFailedEvent`/`StepFailedEvent`/`StepRetriedEvent` carry raw `Throwable` objects (breaking Laravel `ShouldQueue` listeners); Drupal `QueueInterface` has no native `$delaySeconds` for `retryAfter`.
- **Posterior:** **Very High (T1)** → Fact: Drupal 11 & Laravel 11/12 (on PHP 8.4) can integrate after packaging + OTel/DI/queue fixes; Drupal 10 and Laravel 13 on Symfony 8 are hard-blocked at `composer require` today.
- **Falsifier:** Would be falsified if `composer.lock` showed `cebe/php-openapi` supporting Symfony 8 or `Document::resolveValidator()` returning `$this->validator`; direct reads disproved both.

### Claim 3 — Multi-Tenant PaaS Readiness: Hard Security, Distributed Concurrency & Isolation Blockers Exist Today
- **Prior:** Medium — Waves 1–4 closed 10/11 QA security items, suggesting PaaS security was mostly done.
- **Evidence (Rank 1):**
  1. **Critical Untrusted-Tenant Egress/LFI Holes:** `packages/sources` `HttpFetcher.php:46-90` has **zero SSRF guard**, follows redirects (`DefaultFetchers.php:20-28`), and buffers full bodies into RAM before checking `maxBytes`; `LocalFetcher.php:16-44` allows arbitrary local file reads (`/etc/passwd`, `.env`) with `file` enabled by default (`FetchPolicy.php:22`). Live PHP 8.4 probe proved **`NetworkPolicy` allows `[fe80::1%25eth0]`** (IPv6 zone-ID link-local bypass in `IpNetworkMatcher.php:42-50`), `NetworkPolicy::DEFAULT_BLOCK_PRIVATE_NETWORKS` is `false`, SOAP/RPC allow octal `0177.0.0.1` (`#636`), and SOAP/RPC bypass IP-pinning, redirect blocking, response byte caps, and timeouts.
  2. **4 Unprotected Regex ReDoS Sites + Unbounded XPath:** `BuiltInCriterionEvaluator.php:57-73`, `IRegexpTranslator.php:97-107`, `ScalarSchemaValidator.php:48`, `SchemaDataNormalizer.php:164-165` run raw `preg_match` without length or `pcre.backtrack_limit` guards; `DomXpathEvaluator.php:51-169` has no XML byte/node/result-set cap or DTD rejection.
  3. **Distributed Lock & Concurrency Hazards:** `StepExecutionWorker.php:118-157` holds a hardcoded **30s exclusive lock across outbound HTTP/SOAP/RPC I/O** (and `StepOutcomeHandler.php:275` runs entire child workflows inside the parent's 30s lock!). `ExecutionStoreInterface::saveState()` (`:25`) has **no `stateVersion`/CAS/fencing token**. `AsyncRunner` lacks `executionTimeout` enforcement, `$outcome->isFailed()` handling, `markCompleted(Failed)` on exceptions, `ExecutionStoreCorrelationBridge` wiring, `cancel()`, and active `findExpiredCorrelations()` sweeping. `ExecutionHistory` (`persist-68`) and `ExecutionSnapshot` (`persist-70`) do not exist in code.
  4. **Multi-Tenant Leakage & Metering Gaps:** Unbounded non-tenant-scoped caches (`DefaultSourceResolver`, `OpenApiDocumentLoader`, `CachedFetcher`); process-local `usleep`-blocking `OutboundRateLimiter` (`RateLimitScope::Run` uses `'__global_run__'` globally across all runs!); zero `tenantId` or metadata bag across state/stores/correlations/locks/events; cleartext secrets in `$inputs`/step responses/`ExecutionState`/PSR-14 events/unredacted `$span->recordException($e)`/`HttpFetcher` URL logs; no `MetricsRecorderInterface`; `OtelSetup` uses blocking `SimpleSpanProcessor` (`:104`), `STDOUT` (`:86`), world-writable `0777` `fopen('ab')` (`:185-187`), no `forceFlush()`; mutable non-versioned `DefinitionStoreInterface`.
- **Posterior:** **Very High (T1)** → Fact: `php-arazzo` is **not** ready for untrusted multi-tenant PaaS execution until the security, lock-release/CAS, tenant-scoping, and OTel worker blockers are fixed.
- **Falsifier:** Would be falsified if `HttpFetcher` used `SafeHttpDispatcher`, `StepExecutionWorker` released its lock before `$executor->execute()`, or `IpNetworkMatcher` rejected `[fe80::1%25eth0]`; direct code reads and live PHP 8.4 probe disproved all three.

---

## 4. Failure Modes Detected & Full Readiness Matrices

### 4.1 Feature & Spec Completeness Matrix

| Area | Status | What Works | Confirmed Gaps / Defects (`file:line`) |
|---|---|---|---|
| **Arazzo 1.0 / 1.1 Parsing** | **Strong** | Full 1.0/1.1 DTOs, `$self`, `components.*`, `Reusable` params (`ValueParser.php:30-39`) | Nested `x-*` dropped on all child DTOs (`Parser.php:83-95`, `StepParser.php:142-150`); `step.timeout` parsed as `optionalInt` vs float/ms-vs-s (`StepParser.php:144`, `StepFlow.php:97`); `Reusable` Selector overrides not parsed (`ValueParser.php:237-244`) |
| **Document Validation** | **Strong** | 60 rules, strict `--conformance`, `DenyingUriRetriever`, `MessageRefRequiresReceiveRule`, `YamlSecurityScanner` | `justinrainbow/json-schema ^6.0` is draft-04/07 (`#20`); `ParameterQuerystringOperationShapeRule.php:39-51` stub; `DocUnknownFieldRule.php:36` rejects `$self` on `1.2.*`; `WorkflowDependsOnExistsRule.php:23` rejects external Arazzo deps |
| **Expressions & Selectors** | **Strong** | All 1.0/1.1 roots, RFC 9535 `Rfc9535Engine`, `PayloadReplacer`, `ExpressionWalker` | `Xpath31Evaluator.php:53,65` is a 1.0 shim (`#303`); no `$interaction.*` (`#192`); `$sourceDescriptions.<name>.<wf>.outputs.*` returns `null` (`ExpressionEvaluator.php:111-115`); 4 Regex ReDoS sites + unbounded XPath |
| **Sources & Bundling** | **Partial** | OpenAPI 3.0/3.1, AsyncAPI 2.x/3.x, WSDL 1.1, Proto3, RFC 3986 URIs, canonical cache identity | No bundler (`#84`/`#592`); no cross-doc workflow resolution (`#83`); no Swagger 2.0 (`#167`), WSDL 2.0 (`#77`), or GraphQL normalizer; **SSRF in `HttpFetcher` + LFI in `LocalFetcher` (`#332`)**; no `Sources::withCache()` |
| **Sync Runner** | **Strong** | Retry/goto/end/sub-workflow/`runStep`, budgets, `SourcePolicy`, PR `#638` adds `retryAfter` delay | Backward `goto` (`#528`); `retry` repair `workflowId` (`#82`); `TransitionType::Invoke` never returns; cross-workflow step `dependsOn` broken (`WorkflowNavigator.php:118-122`); `Selector` workflow outputs ignored; `--parallel` no-op (`#368`); no dry-run/replay/test runner (`#322`/`#362`/`#366`) |
| **Async / Durable Runner** | **Partial** | `AsyncRunner`, `ExecutionStoreInterface`, `DefinitionStoreInterface`, `CorrelationResumer`, 9 PSR-14 events | Lock held across network I/O (`StepExecutionWorker.php:118-157`); no CAS/versioning; bloated `ExecuteStepJob` + missing Step-1 `saveState()`; unwired `ExecutionStoreCorrelationBridge`; missing sync parity (`#531`, `#528`); no `cancel()` / expired-correlation sweeper / `ExecutionHistory` / `ExecutionSnapshot`; `$message.header.*` missing in `CorrelationResumer.php:131-134` outputs & TTL wiped (`:156`) |
| **HTTP / OpenAPI** | **Strong** | `SafeHttpDispatcher` (IP pinning, redirects, caps), schema validation, `SourcePolicyApplicator` (server vars + security schemes), credential redaction | Live `[fe80::1%25eth0]` IPv6 zone bypass; `DEFAULT_BLOCK_PRIVATE_NETWORKS = false`; `in: querystring`/`x-body` misrouted to query (PR `#637` fixes `in: cookie` + scalar/`{}`); XML/`+json`/charset bodies (`#552`, `#113`, `#115`); operation-level `servers` (`#552`); `$ref` `securitySchemes` skipped (`SourcePolicyApplicator.php:231`) |
| **AsyncAPI** | **Partial** | Send (HTTP webhook via `SafeHttpDispatcher`), receive suspend/resume via `CorrelationResumer` | HTTP-POST-only (no Kafka/AMQP/MQTT broker seam); `send` discards outputs; `ExecutionStoreCorrelationBridge` unwired by default; `timeout` ms/s (`#534`) |
| **SOAP** | **Good** | WSDL 1.1, SOAP 1.1/1.2 envelopes & Faults, SSRF guard; PR `#639` wires lists/XPath/XSD/outputs/`SourcePolicy` | Live octal `0177.0.0.1` bypass (`#636`); no IP pinning/redirects/byte cap/timeout; no WSDL 2.0 (`#77`); no WS-Security / custom `<Header>`; `XPathReplacementTargetResolver` unwired in `SoapProtocolExtension.php:45-49` |
| **RPC** | **Good** | Proto3 parser + packed/zigzag/fixed32/64; PR `#640` (on `origin/main`) aligns Connect/Twirp/gRPC-Web wire profiles | Live octal `0177.0.0.1` bypass (`#636`); no IP pinning/redirects/byte cap/timeout; unary only (no streaming); no nested messages/`map`/`enum`/`oneof`/imports/compressed frames; no native HTTP/2 gRPC transport |
| **GraphQL** | **Stub** | Parsed & validated (`GraphQlStepRule`) only | **Zero normalizer, zero executor, no `protocol-graphql` package** |
| **CLI** | **Good** | `validate`, `list-workflows`, `explain`, `run`, `render` (MD/Mermaid) | `generate` unregistered (`ArazzoGenerator` exists); `CliRunner` resume unwired; no `bundle`/`test`/`replay`/`mcp`/`view`/`--dry-run`/`--json`/`--server` (`#585`, `#589–#593`, `#564`, `#565`, `#87–#97`) |

### 4.2 Laravel & Drupal Readiness Scorecard

| Dimension | Laravel 11 / 12 (PHP 8.4) | Laravel 13 (PHP 8.4) | Drupal 11 (PHP 8.4) | Drupal 10 (Symfony 6.4) | Primary Anchor |
|---|---|---|---|---|---|
| **Composer Installability** | Blocked until `@dev`/split (`#511`, `#515`) | **Blocked on Symfony 8** (`symfony/*: ^7.0` + `cebe/php-openapi`) & Guzzle 8 | Blocked until `@dev`/split; PHP 8.4 floor excludes 8.3 sites | **Hard-blocked** (`symfony/*: ^7.0`, `guzzle ^7.9`, `php ^8.4`) | `packages/*/composer.json`, `composer.lock` |
| **Transitive Footprint** | **Heavy**: forces `open-telemetry/sdk`, `google/protobuf`, `php-http/discovery`, `tbachert/spi` | Same | Same (painful Composer plugin approval on Drupal scaffolds) | Same + `json-schema ^6.0` vs `^5.2` contrib conflict | `packages/engine/composer.json:14-17` |
| **DI Container & Long-Lived Workers** | `Document::resolveValidator()` bug; `ValidationRuleRegistry` & `Arazzo::$instance` singletons unsafe under Octane | Same | `PluginDiscovery` ignores disabled modules in multi-site; private ctors on `Expression`/`HttpProtocol` need factory wiring | Same | `Document.php:127-135`, `ValidationRuleRegistry.php:24`, `PluginDiscovery.php:19` |
| **HTTP Client Interop** | `Http::` not PSR-18; **`Http::fake()` / `MockHandler` rejected** unless `allowUnsafeClient(true)` | Same | **Good:** Drupal `http_client` (`Guzzle` + `HandlerStack` + `Curl`) passes `GuzzleHandlerInspector` | Same | `SafeHttpDispatcher.php:103-150`, `GuzzleHandlerInspector.php:74-137` |
| **Queue / Lock / Cache / Events** | Queue & `Cache::lock` fit well; `ExecuteStepJob` bloated + missing Step-1 `saveState`; `Throwable` breaks `ShouldQueue` listeners; no `Sources::withCache()` | Same | PSR-14 `@event_dispatcher` & `LockBackendInterface` fit natively; `QueueInterface` lacks native `$delaySeconds` & JSON `ExecuteStepJob`; needs PSR-16 bridge + `Sources::withCache()` | Same | `ExecuteStepJob.php:14-19`, `AsyncExecutionGraphAssembler.php:59-68`, `RunFailedEvent.php:15` |
| **Custom Step Handlers (`x-handler`)** | **0% implemented** (no `Step::$specificationExtensions`, closed validator union) | Same | **0% implemented** (cannot invoke Drupal Plugin / ECA / Action cleanly) | Same | `docs/database-schema.md:104-179`, `StepOperationTargetPresentRule.php:23-61` |

### 4.3 PaaS Multi-Tenant Readiness Scorecard

| PaaS Pillar | Status | Critical Blockers (`file:line`) |
|---|---|---|
| **Multi-Tenant Isolation** | **RED** | Unbounded non-tenant caches (`DefaultSourceResolver.php:22-37`, `OpenApiDocumentLoader.php:20`, `CachedFetcher.php:24`); process-local `usleep`-blocking `OutboundRateLimiter` with global `'__global_run__'` (`:58-68`); zero `tenantId`/metadata bag across state/stores/locks/correlations/events |
| **Durable Execution & Concurrency** | **RED** | 30s lock held **across network I/O** (`StepExecutionWorker.php:118-157`) & child workflows (`StepOutcomeHandler.php:275`); blind-overwrite `saveState()` without CAS/`stateVersion`; bloated `ExecuteStepJob`; missing async parity (`#531`, `#528`); no `cancel()`, no `findExpiredCorrelations()`, no `ExecutionHistory`/`ExecutionSnapshot` |
| **Untrusted-Tenant Security & DoS** | **RED** | `HttpFetcher` zero SSRF + OOM before `maxBytes` (`#332`); `LocalFetcher` arbitrary file read (`#332`); live `[fe80::1%25eth0]` IPv6 zone bypass (`IpNetworkMatcher.php:42-50`); live `0177.0.0.1` SOAP/RPC bypass (`#636`); SOAP/RPC missing IP-pinning/redirects/caps/timeouts; 4 Regex ReDoS sites; unbounded `DomXpathEvaluator`; cleartext secrets in state/events/spans (`#337`) |
| **Observability & Metering** | **AMBER/RED** | `OtelSetup` uses blocking `SimpleSpanProcessor` (`:104`), `STDOUT` (`:86`), world-writable `0777` `fopen('ab')` (`:185-187`), no `forceFlush()`, scope-leak risk in SOAP/RPC; zero `MetricsRecorderInterface` / byte & latency billing hooks |
| **Versioned Definitions** | **RED** | `DefinitionStoreInterface` is a mutable KV store (`find`/`save`); `AsyncExecutionGraphAssembler::resolveDefinitionId()` (`:192-199`) silently serves stale definitions on ID reuse; no `version`/`contentHash` or source-spec snapshot pinning |

---

## 5. GitHub Issue Backlog Validation (All 164 Open Issues)

### 5.1 Issues Recommended to CLOSE Immediately (17 Issues)

| Issue(s) | Category | Verified Evidence (`file:line` / repo state) |
|---|---|---|
| **`#126`, `#128`, `#133`** | Deleted Package Trackers | `packages/events`, `packages/laravel`, `packages/runtime` no longer exist in the 11-package monorepo. |
| **`#42`, `#109`, `#110`** | Deleted Package Refactors | `refactor(laravel): reduce churn...` targets deleted `packages/laravel`. Move to the standalone `laravel-arazzo` repo if still relevant. |
| **`#494`** | Completed Epic | Milestone `#3` (`Document & Validation`) has **0 open child stories** — all 10+ stories merged (`#608`, `#612`, `#616`, `#620`, `#621`, `#631`, `#634`). |
| **`#454`** | Already Implemented | `docs/CODING-STANDARDS.md` (150 lines) already exists and is linked from `AGENTS.md`. |
| **`#105`** | Already Implemented | `packages/contracts/src/Clock/SystemClock.php` + PSR-20 `ClockInterface` are wired into `RetryPolicy.php:28-105`, `Runner.php:184`, `AsyncRunner.php:131`, and `InMemoryExecutionStore.php:28`. |
| **`#111`** | Already Implemented | `ReferenceKind` already lives in `packages/contracts/src/Data/ReferenceKind.php:13`, with zero leak to `packages/expression`. |
| **`#348`** | Already Implemented | Per-source base URL override is implemented in `SourcePolicy::server()` + `SourcePolicyApplicator::resolveBaseUrl()` (`packages/protocol-http/src/Execution/SourcePolicyApplicator.php:29-58`). *(Keep `#349`/`#590` for CLI `--server`.)* |
| **`#104`** | Already Implemented | OpenAPI security requirement injection (`ApiKey` header/query/cookie, `Bearer`, `OAuth2`, `Basic`, op-level & root `security`, `security: []`) is implemented in `SourcePolicyApplicator.php:157-294`. *(Track tiny `$ref` `SecurityScheme` fix in new spec-polish issue.)* |
| **`#310`** | Already Implemented | `$message` parser (`MessageRef`), evaluator (`StepReferenceResolver::message()`), `CorrelationResumer`, and `MessageRefRequiresReceiveRule.php:29-60` are all implemented. *(Track tiny `$message.header.*` output bug in `CorrelationResumer` issue.)* |
| **`#239`** | Duplicate | Superseded by **`#453`** (`update file-issue skill documentation and support uninitialized submodules in worktrees`). |
| **`#96`** | Duplicate / Overlap | Overlaps **`#358` + `#359`** (`render --format html with themes and WCAG audit`). Consolidate under one story. |
| **`#100`** | Superseded | Stale namespace audit + docs refresh covered by merged PR `#641` (`#559`) and open **`#565`** (`refresh architecture docs`). |
| **`#174`** | Overlap | Packagist distribution metadata overlaps **`#523`**; either close `#174` or narrow it strictly to post-release ecosystem submissions (`awesome-php`, OAI tooling directory). |

### 5.2 Open PRs Ready to Merge Right Now (Closes 3 More Open Issues)
- **PR `#637`** → closes **`#535`** (`RequestCompiler` scalar/`{}` payload + `in: cookie`)
- **PR `#638`** → closes **`#527`** (sync `retryAfter` delay + `StepRetriedEvent::$delaySeconds`)
- **PR `#639`** → closes **`#554`** (SOAP lists, XPath `&` attr escaping, outputs/payload/`SourcePolicy`/XSD wiring)
- *(PRs `#640` / `#548` & `#641` / `#559` already merged on `origin/main` @ `acef0a1a`.)*

### 5.3 Open Issues Needing Label, Title, or Scope Refreshes (18 Issues)
- **Re-label deleted packages (`package:events` / `package:runtime`):** `#19`, `#26`, `#82`, `#93`, `#107`, `#108`, `#337` → update to `package:runner` / `package:engine` / `package:cli`.
- **Re-scope deleted `packages/laravel` & `packages/evaluation` references:** `#150` (`packages/evaluation` merged into `expression` — close once `#311` is reparented), `#189–#196` (especially `#194`, `#196`: remove `packages/laravel` scope, keep core contracts/docs).
- **Narrow partially-implemented issues:**
  - **`#103`** (server variable substitution): root `servers[0]` substitution already works (`SourcePolicyApplicator.php:42-55`); narrow to operation/path-item `servers` + enum validation (deduplicate with `#552`).
  - **`#375`** (`run HTTP policy flags`): rate-limit/concurrency flags already live in `RunCommand.php:40-44`; merge remaining timeout/redirect/body-cap flags into `#590`.
  - **`#519`** & **`#561`**: update titles/bodies from 12 packages / 7 undocumented READMEs → **11 packages / 6 undocumented READMEs** (after `#570`).
  - **`#332`** (`sources` `LocalFetcher` confinement + `HttpFetcher` SSRF/caps) & **`#337`** (secret redaction in persisted state/events/traces): **promote both to `priority:high` and attach to Milestone `#4` / `#5` — both are hard PaaS blockers currently sitting unmilestoned with `needs-info`!**

### 5.4 Valid Open Issues Confirmed High-Value (Keep & Prioritize)
- **Packagist GA (MS `#5`):** `#511`, `#515`, `#517`, `#518`, `#519`, `#520`, `#521`, `#523`, `#524`, `#561` + `#636` (closes Epic `#491`).
- **Runtime & Async Parity (MS `#2`):** `#526`, `#528`, `#531`, `#532`, `#533`, `#534`, `#536`, `#537`, `#81`, `#82`, `#22`, `#19`/`#107`/`#108`, `#368`/`#369`, `#322`/`#360`/`#364`/`#366`.
- **Spec & Protocols (MS `#4` + backlog):** `#552`, `#557`, `#558`, `#83`, `#84`/`#592`, `#16`/`#113`/`#115`, `#20`, `#77`, `#167`, `#303`, `#311`, `#189–#195`.
- **CLI & Ecosystem:** `#585`/`#589–#593`, `#525`, `#564`, `#565`, `#87–#93` (MCP), `#88`/`#94`/`#95` (heuristic generator).

---

## 6. New GitHub Issues Recommended to File (18 Grounded Issues)

### Group A — P0 Multi-Tenant PaaS Security & DoS (3 Issues, Parent: `#491` / `#129` / `#127`)
1. **`fix(protocol-http): strip IPv6 zone IDs in IpNetworkMatcher to close [fe80::1%25eth0] link-local SSRF bypass`** (`package:protocol-http`, `priority:high`, `kind:bugfix`) — `IpNetworkMatcher.php:42-50`; also consider fail-closed `NetworkPolicy::strict()` / PaaS preset (`blockPrivateNetworks: true`, `blockUnresolvable: true`).
2. **`fix(protocol-soap): route SOAP and RPC outbound HTTP through shared IP-pinned, redirect-checked, byte-capped, timeout-enforced transport`** (`package:protocol-soap`, `package:protocol-rpc`, `priority:high`, `kind:bugfix`) — closes DNS rebinding TOCTOU, unchecked redirects, OOM bodies, missing timeouts, and synthetic 500s in `SoapOperationExecutor.php:100-120` & `RpcOperationExecutor.php:106-122`.
3. **`fix(expression): bound regex backtracking (ReDoS) and XPath/XML DOM resource budgets on untrusted documents`** (`package:expression`, `package:document`, `package:engine`, `priority:high`, `kind:bugfix`) — guards `BuiltInCriterionEvaluator.php:57-73`, `IRegexpTranslator.php:97-107`, `ScalarSchemaValidator.php:48`, `SchemaDataNormalizer.php:164-165`, `DomXpathEvaluator.php:51-169`, `WsdlDomReader.php:32`.

### Group B — P0 Laravel & Drupal Installability, DI & Framework Seams (3 Issues)
4. **`chore(core): widen Symfony (^6.4||^7.0||^8.0) and Guzzle (^7.5||^8.0) constraints and plan cebe/php-openapi replacement for Drupal 10 & Laravel 13`** (`package:core`, `package:document`, `package:sources`, `package:cli`, `package:protocol-http`, `priority:high`, `kind:chore`).
5. **`refactor(engine): extract OpenTelemetry SDK/OTLP exporter into optional package and make OtelSetup worker-safe (BatchSpanProcessor, forceFlush, finally span-end)`** (`package:engine`, `priority:high`, `kind:chore`) — removes `open-telemetry/{sdk,exporter-otlp}`, `google/protobuf`, `php-http/discovery`, `tbachert/spi` from required dependency tree of Laravel/Drupal hosts; fixes `OtelSetup.php:86,104,185-193` and SOAP/RPC span leaks. *(Coordinate with `#537`.)*
6. **`fix(document): fix Document::resolveValidator() DI bug, eliminate mutable ValidationRuleRegistry singleton, make PluginDiscovery configurable for Drupal multi-site, and expose Sources::withCache()`** (`package:document`, `package:contracts`, `package:sources`, `package:core`, `priority:high`, `kind:bugfix`) — covers `Document.php:127-135`, `ValidationRuleRegistry.php:24,48`, `PluginDiscovery.php:19-22`, `Sources.php` + `CachedFetcher.php`, and `ArazzoFactory` durable port builders.

### Group C — P0 Durable Async Concurrency & PaaS Runtime Core (5 Issues)
7. **`feat(runner): release execution lock across network I/O and add optimistic concurrency (stateVersion / CAS) and configurable lock TTL to ExecutionStoreInterface`** (`package:runner`, `package:contracts`, `priority:high`, `kind:feature`) — fixes `StepExecutionWorker.php:118-157`, `StepOutcomeHandler.php:275`, `ExecutionStoreInterface.php:25`.
8. **`feat(runner): shrink ExecuteStepJob to compact JsonSerializable IDs and persist initial state in AsyncRunner::start()`** (`package:runner`, `priority:high`, `kind:feature`) — fixes `ExecuteStepJob.php:14-19` & `AsyncExecutionGraphAssembler.php:59-68` (unblocks SQS 256 KB, rolling deploys, Drupal Queue JSON, and Step-1 state recovery).
9. **`fix(runner): wire ExecutionStoreCorrelationBridge into ArazzoFactory/AsyncRunner, add findExpiredCorrelations() sweeper port, and fix CorrelationResumer headers & TTL`** (`package:runner`, `package:core`, `priority:high`, `kind:bugfix`) — fixes unwired `ExecutionStoreCorrelationBridge.php:18`, reactive-only expiry (`CorrelationResumer.php:121-125`), missing `$message.header.*` on output extraction (`:131-134`), and wiped TTL (`:156`).
10. **`feat(runner): add workflow cancellation (ExecutionStatus::Cancelled/TimedOut, AsyncRunner::cancel()) and tenant/opaque metadata propagation across state, stores, locks, correlations, and events`** (`package:runner`, `package:contracts`, `priority:high`, `kind:feature`).
11. **`feat(runner): add immutable versioned DefinitionStoreInterface (version, contentHash, source snapshot pinning) and JsonSerializable failure/retry PSR-14 events`** (`package:runner`, `package:contracts`, `priority:high`, `kind:feature`) — fixes `DefinitionStoreInterface.php:14-25`, `AsyncExecutionGraphAssembler.php:192-199`, `ArazzoDocument::$rawRoot`, and unserializable `Throwable` in `RunFailedEvent`/`StepFailedEvent`/`StepRetriedEvent` (for Laravel `ShouldQueue` listeners).

### Group D — P1 Multi-Tenant Scale, Framework Extensibility & Observability (4 Issues)
12. **`feat(document): capture nested specification extensions (x-*) on Spec DTOs and implement framework-extensible step handlers (x-handler, StepHandlerResolverInterface, before/after hooks)`** (`package:document`, `package:contracts`, `package:runner`, `priority:high`, `kind:feature`) — materializes `docs/database-schema.md:104-179` so Laravel Actions/Jobs and Drupal Plugins/ECA steps are first-class citizens.
13. **`feat(protocol-http): extract pluggable distributed RateLimiterInterface (tenant+host scoped, non-blocking) and bound/tenant-scope source & OpenAPI caches`** (`package:protocol-http`, `package:sources`, `priority:high`, `kind:feature`) — fixes `OutboundRateLimiter.php:22-68,139-168`, `DefaultSourceResolver.php:22-37`, `OpenApiDocumentLoader.php:20`, `CachedFetcher.php:24`.
14. **`feat(runner): introduce ExecutionHistory (append-only audit log), ExecutionSnapshot (checkpoints), and MetricsRecorderInterface for PaaS replay and tenant metering`** (`package:runner`, `package:contracts`, `priority:normal`, `kind:feature`) — materializes `CONTEXT.md:40-41` (`persist-68`, `persist-70`, `obs-39`) and adds step duration/byte/call counters + per-step `rawBody` retention caps.
15. **`feat(protocol-http): expose withHostResolver() and ergonomic test-client hooks on HttpProtocol for Laravel Http::fake() and Guzzle MockHandler`** (`package:protocol-http`, `priority:normal`, `kind:feature`).

### Group E — P1/P2 Feature & Spec Completeness Gaps Not Yet Tracked (3 Issues)
16. **`feat(engine): implement runtime support for Arazzo 1.1 in: querystring and beyond-spec in: x-body/x-metadata parameters and fix step.timeout ms-vs-seconds unit mismatch`** (`package:engine`, `package:document`, `package:protocol-http`, `priority:high`, `kind:bugfix`) — fixes `RequestCompiler.php:63-68`, `ParameterQuerystringOperationShapeRule.php:39-51`, `StepParser.php:144` vs `StepFlow.php:97` vs `StepTimeoutRequires11Rule.php:42`.
17. **`fix(runner): fix cross-workflow step dependsOn runtime lookup, workflow outputs Selector evaluation, Reusable param merge/goto handling, $self on 1.2 docs, and $ref securitySchemes`** (`package:runner`, `package:engine`, `package:document`, `package:protocol-http`, `priority:normal`, `kind:bugfix`).
18. **`feat(protocol-rpc): add nested protobuf messages, maps, enums, oneof, imports, HTTP/2 gRPC trailers, and decide GraphQL protocol scope (implement protocol-graphql or deprecate dead SourceType::Graphql)`** (`package:protocol-rpc`, `package:sources`, `priority:normal`, `kind:feature`) — *(split into 2 stories when filing: one for `protocol-rpc` proto3 completeness, one ADR/decision + implementation for `protocol-graphql`.)*

---

## 7. Confidence Summary

| Audit Pillar | Confidence | Rationale |
|---|---|---|
| Feature & Arazzo Spec Completeness | `0.98` | Direct reads of parser, 60 rules, expression engine, 4 source normalizers, sync/async runners, HTTP/SOAP/RPC executors, and all 5 CLI commands. |
| Laravel & Drupal Integration Readiness | `0.96` | Direct reads of all 11 `composer.json` manifests, `composer.lock`, DI constructors, `SafeHttpDispatcher`/`GuzzleHandlerInspector`, `ExecuteStepJob`, and PSR-14 events. |
| PaaS Multi-Tenant & Durable Runtime Readiness | `0.99` | Direct reads of all static state, caches, rate limiter, lock/store seams, OTel setup, plus live PHP 8.4 verification of IPv6 zone-ID & octal IPv4 SSRF bypasses. |
| GitHub Issue Backlog Validation (164 issues) | `0.97` | Complete paginated REST dump of all 164 open issues cross-checked directly against live source files; minor uncertainty only on whether any external `laravel-arazzo` repo still tracks `#42`/`#109`/`#110`. |

---

## 8. Epistemic Gaps

1. **External `laravel-arazzo` / Drupal / PaaS Host Repositories:** Not present in this workspace; exact target PHP/Symfony versions of the user's PaaS and Drupal/Laravel deployments are inferred (Rank 4/6) rather than read from their `composer.json`.
2. **`origin/main` vs Local `HEAD` Delta:** Local `main` was at `b7cf9c92` while `origin/main` was at `acef0a1a` (PRs `#640`, `#641`); PRs `#637–#639` were open and unmerged at inspection time. Their effects were accounted for explicitly from git log and PR metadata rather than re-running full suites on merged PRs `#637–#639`.
3. **Runtime Load & Memory Profiling:** Unbounded cache growth, lock contention under >50 concurrent workers, and OTel `SimpleSpanProcessor` latency impact were proved structurally (Rank 1 code reads), not load-benchmarked with wall-clock p99 numbers.

---

## Metacognitive Audit

Read actual code across all 11 packages, `composer.lock`, and all 164 open GitHub issues rather than recalling from memory; ranked every claim by source reliability; updated priors from live PHP 8.4 probes (discovering the live `[fe80::1%25eth0]` IPv6 zone-ID SSRF bypass, `Document::resolveValidator()` DI bug, unwired `ExecutionStoreCorrelationBridge`, and 7 already-implemented open issues); stated and executed falsifiers for every major claim; audited php-arazzo conventions (60 rules, plugin attributes, `*Policy` standards, ADR-009/010); no inconvenient finding suppressed.

````markdown
### 🧬 7. Source Grounding & Code Location

- `packages/protocol-http/src/Execution/IpNetworkMatcher.php:42-50` — `normalizeHost()` omits IPv6 `%zone` stripping; live PHP 8.4 probe proves `NetworkPolicy::default()->withBlockPrivateNetworks(true)->allowsHost('[fe80::1%25eth0]') === true`.
- `packages/sources/src/Resolver/Fetchers/HttpFetcher.php:46-90` & `LocalFetcher.php:16-44` & `packages/sources/src/Policy/FetchPolicy.php:22` — zero SSRF protection on HTTP source fetches, full-body buffering before `maxBytes`, and unconfined local file reads with `file` enabled by default.
- `packages/runner/src/Async/StepExecutionWorker.php:118-157` & `packages/runner/src/ExecutionStoreInterface.php:25` — hardcoded 30s exclusive lock held across outbound network I/O and blind-overwrite `saveState()` without CAS/`stateVersion`.
- `packages/runner/src/Data/ExecuteStepJob.php:14-19` & `packages/runner/src/Async/AsyncExecutionGraphAssembler.php:59-68` — full `Step` AST + `WorkflowContext` serialized in queue jobs and initial state not saved before Step 1 dispatch.
- `packages/engine/composer.json:14-17`, `packages/document/composer.json:11`, `packages/sources/composer.json:17`, `packages/cli/composer.json:18` — hard `open-telemetry/{sdk,exporter-otlp}` dependency + `symfony/{yaml,console}: ^7.0` + `cebe/php-openapi` Symfony 8 cap.
- `packages/document/src/Document.php:47-53,127-135` & `packages/document/src/Registries/ValidationRuleRegistry.php:24,48` — `resolveValidator()` ignores injected `$this->validator` and mutates global singleton `ValidationRuleRegistry`.
- `packages/protocol-http/src/Execution/SourcePolicyApplicator.php:29-294`, `packages/expression/src/Plugins/ValidationRule/MessageRefRequiresReceiveRule.php:29-60`, `packages/engine/src/Runtime/Policy/RetryPolicy.php:28-105`, `packages/contracts/src/Data/ReferenceKind.php:13` — prove open issues `#104`, `#105`, `#111`, `#310`, `#348` are already implemented.
- Commands: `php -r '...allowsHost("[fe80::1%25eth0]")...'` → `true`; `gh api --paginate repos/PHP-Arazzo/php-arazzo/issues?state=open` → `164` open issues audited.

### 📊 9. Epistemic Verification Matrix

| Claim | Tier (T1–T4) | Evidence | Verification |
|---|---|---|---|
| Live `[fe80::1%25eth0]` IPv6 zone-ID SSRF bypass in `protocol-http` + `0177.0.0.1` bypass in SOAP/RPC | T1 | `IpNetworkMatcher.php:42-50`, `SoapNetworkMatcher.php:71-78`, `RpcIpNetworkMatcher.php:70-77` | Live PHP 8.4 probe (`allowsHost()` returned `true` for all 3) |
| `sources` `HttpFetcher` SSRF/OOM & `LocalFetcher` arbitrary file read | T1 | `HttpFetcher.php:46-90`, `LocalFetcher.php:16-44`, `FetchPolicy.php:22` | Direct source read |
| `StepExecutionWorker` holds 30s lock across network I/O & `saveState()` lacks CAS | T1 | `StepExecutionWorker.php:118-157`, `ExecutionStoreInterface.php:25` | Direct source read |
| Drupal 10 & Laravel 13 (Symfony 8) Composer blockers + mandatory OTel/protobuf/Composer plugins | T1 | `packages/*/composer.json`, `composer.lock` | Direct manifest & lockfile read |
| `Document::resolveValidator()` DI bug & 0% `x-handler` implementation | T1 | `Document.php:127-135`, `StepParser.php:142-150`, `docs/database-schema.md:104-179` | Direct source read & grep |
| 17 of 164 open GitHub issues are closable (already implemented, deleted package, or duplicate) | T1/T2 | `open-issues.json` cross-checked against `SourcePolicyApplicator.php`, `RetryPolicy.php`, `ReferenceKind.php`, `MessageRefRequiresReceiveRule.php`, `docs/CODING-STANDARDS.md` | Paginated REST API fetch + direct file verification |
````
