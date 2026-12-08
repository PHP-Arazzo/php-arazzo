# Core Seams Audit: Remote URL Loading, Exchange Capture, Secret Redaction, Bundling, and Cross-Document Workflows

**Date:** 2026-12-07
**Issue:** #588 (`chore(sources): audit core seams for URL loading, exchange capture, redaction, bundling, and cross-document workflows`)
**Parent Epic:** #585
**Method:** Primary-source inspection of PHP classes across `packages/{contracts,document,expression,engine,sources,runner,protocol-http,protocol-soap,protocol-rpc,core,cli}`, package `composer.json` manifests, Pest `ArchTest.php` guards, and `docs/adr/ADR-001` through `ADR-020`.

> **ADR Inventory Note:** `docs/adr/` contains `ADR-001` through `ADR-014` (with two files numbered `ADR-013`: `ADR-013-beyond-spec-extensions-gating-and-naming.md` and `ADR-013-outbound-request-schema-validation.md`) and `ADR-016` through `ADR-020`. **`ADR-015` does not exist in `docs/adr/`.**

---

## Executive Summary

| Domain | Existing Seams | Missing Seams / Gaps | Governing ADRs & Arch Guards |
|---|---|---|---|
| **1. Remote URL Document Loading** | `Sources::fetch()` (`packages/sources/src/Sources.php:73-83`), `DefaultSourceResolver::fetch()`, `HttpFetcher`, `LocalFetcher`, `FetchPolicy`, `UriReferenceResolver`, `Document::loadFromYaml()` / `loadFromJson()` | `Loader::load()` is filesystem-only; CLI commands call `Document::load()` directly; `RunPreflight` calls `chdir(dirname($file))`; `ValidateCommand` passes `dirname($file)` and hardcodes `['file']` offline policy; `ArazzoDocument` drops `RawDocument::$path`; OpenAPI/WSDL/Protobuf resolvers hardcode `getcwd()`; `HttpFetcher` buffers before `maxBytes` and lacks SSRF guards | `ADR-005`, `ADR-006` (`document` stays pure, zero HTTP I/O), `ADR-010` Tier 1/2, `ADR-014`, `packages/document/tests/ArchTest.php` |
| **2. Exchange Capture, Telemetry, Criteria & Untaken Actions** | 9 public PSR-14 lifecycle events (`packages/runner/src/Events/*`); internal `CriterionEvaluatedEvent` + `CriterionResultCollection`; `StepExecutionOutcome` (with `request`, `responseHeaders`, `responseBody`, `rawBody`, `contentType`, `failed()`); `RequestCompiler::requestRecord()` / `decodeResponse()`; `TracerInterface` / `LoggerInterface` / `ClockInterface` | `StepExecutionResult` & runner events discard captured exchanges, timing, attempt history, criteria verdicts, and transitions; `CriteriaEvaluator::evaluateSuccessCriteria()` discards `CriterionResultCollection` and skips events for default 2xx/subworkflow/receive checks; `WorkflowEngine::evaluateActions()` drops untaken/exhausted actions; `RunExecutor` attaches no live PSR-14 listener; `HttpStepPipeline` captures pre-idempotency/pre-trace/pre-redirect & post-credential requests; SOAP/RPC/AsyncAPI omit `$request` (SOAP/RPC still fabricate synthetic 500s) | `ADR-003`, `ADR-009` (`runner` stays protocol/transport-free), `ADR-010` Tier 2/3, `ADR-017`, `ADR-018` |
| **3. Secret Redaction** | `Credential` (`#[SensitiveParameter]` + `__debugInfo()` returning `'[REDACTED]'`); `WorkflowContext::toArray()` excludes `$activeSourcePolicy`; `SafeHttpDispatcher::SENSITIVE_HEADERS` + `SourcePolicyApplicator::injectedHeaderNames()` for redirect stripping | Zero redaction helpers or `RedactionPolicy` anywhere in the monorepo; credential-injected headers/cookies/query params are captured into `WorkflowContext::$steps[*]['request']` and persisted in `toArray()`; `SourcePolicy::$headers` has no `__debugInfo()` masking; workflow inputs, step/workflow outputs, logs, spans, events, and CLI terminal/JSON renderers emit raw unmasked values | `ADR-009`, `ADR-010` (strict secret handling & `*Policy` standard) |
| **4. Bundling, Dereferencing & Cross-Document Workflows** | `SourceIdentityCollection` (`$self`-first, retrieval-URI-second), `UriReferenceResolver` (RFC 3986), `SourceDocument::baseUri()`, `SelfUriSyntaxRule`, `DefaultSourceResolver` cycle guard (`$resolving`), `RefHoister` (internal schema helper), `StepDependsOnNoCycleRule` cross-doc syntax acceptance, `SourcePolicyResolver` dotted-key reservation | No general `$ref` walker/bundler/dereferencer for Arazzo documents; `SourceDescriptionCollection::hasExternalSourceFor()` checks `<name>.<wfId>` instead of spec-canonical `$sourceDescriptions.<name>.<wfId>`; `WorkflowDependsOnExistsRule`, `ActionGotoTargetResolvesRule`, `SubWorkflowInvokeTargetResolvesRule` reject cross-doc refs; no `SourceType::Arazzo` normalizer; `ExpressionEvaluator::source()` only resolves `url`/`type`; `SubWorkflowStepExecutor`, `WorkflowExecutor`, `WorkflowEngine`, and async worker only call `$document->findWorkflow()`; `WorkflowContext` call-stack and `$workflows` map lack document scoping | `ADR-003`, `ADR-004`, `ADR-005`, `ADR-006`, `ADR-009`, `ADR-014`, `ADR-016`, `packages/{document,sources,runner}/tests/ArchTest.php` |

---

## Architectural Guardrails & Package Dependency Graph

Verified directly from `packages/*/composer.json` and `packages/*/tests/ArchTest.php`:

```text
contracts  (zero Arazzo deps; PSR clock/event/http-client/http-factory/log only)
   ├── document     (contracts + symfony/yaml + justinrainbow/json-schema)  [ADR-006, ADR-010 Tier 1]
   ├── expression   (contracts + psr/event-dispatcher + softcreatr/jsonpath) [ADR-007, ADR-019]
   ├── engine       (contracts + expression + open-telemetry/api + psr/clock)
   ├── sources      (contracts + document + expression + guzzle + json-schema + psr/http/log/cache) [ADR-010 Tier 2]
   ├── runner       (contracts + document + engine + expression + psr/clock/event/log) [ADR-009, ADR-010 Tier 3]
   ├── protocol-http (contracts + document + expression + engine + sources + cebe + guzzle) [ADR-010 Tier 2]
   ├── protocol-soap (contracts + engine + ext-dom + psr/http/log)           [ADR-010 Tier 2]
   ├── protocol-rpc  (contracts + engine + psr/http/log)                     [ADR-010 Tier 2]
   ├── core         (composition root: Arazzo / ArazzoFactory)
   └── cli          (Symfony Console adapter over core + all facades)
```

Hard architecture test invariants that every proposed seam **must** obey:

1. **`packages/document/tests/ArchTest.php:38-49` (`ADR-006`, `ADR-010` Tier 1):** `Alama\Arazzo\Document` MUST NOT import `Alama\Arazzo\Sources`, `GuzzleHttp`, `Psr\Http`, `Psr\SimpleCache`, `cebe`, `Alama\Arazzo\Expression`, `Alama\Arazzo\Runner`, or `Alama\Arazzo\Cli`. Pure CPU model only.
2. **`packages/runner/tests/ArchTest.php:46-57` (`ADR-009`, `ADR-010` Tier 3):** `Alama\Arazzo\Runner` MUST NOT import `Alama\Arazzo\Sources`, `Alama\Arazzo\Protocol`, `GuzzleHttp`, `Psr\Http`, `cebe\openapi`, `OpenTelemetry`, `Alama\Arazzo\Cli`, or `Illuminate`. Any source/document resolution injected into `runner` MUST cross a thin `Alama\Arazzo\Contracts\Interfaces\*` port.
3. **`packages/sources/tests/ArchTest.php:18-45` (`ADR-010` Tier 2):** `Alama\Arazzo\Sources` MUST NOT import `Alama\Arazzo\Runner`, `Alama\Arazzo\Cli`, `Alama\Arazzo\Protocol\*`, `cebe\openapi`, `OpenTelemetry`, or `Psr\EventDispatcher`. It **already depends on `arazzo-document` and `arazzo-contracts`** (`packages/sources/composer.json:11-14`).
4. **`ADR-010` Policy Standard (`docs/adr/ADR-010-monorepo-observability-and-policy-standards.md:39-47`):** All new public configuration DTOs MUST be `final readonly class <Domain>Policy` with `DEFAULT_*` constants, `::default()`, immutable `with*()` methods, and `#[SensitiveParameter]` + `__debugInfo()` redaction for secrets.

---

## 1. Remote URL Arazzo Document Loading

### 1.1 How Local Files vs. URLs Are Loaded Today

- **`packages/document/src/Document.php:99-112`:** Exposes `load(string $path)`, `loadFromYaml(string $content, string $virtualPath = 'inline.yaml')`, and `loadFromJson(string $content, string $virtualPath = 'inline.json')`, delegating directly to internal `Loader` and `Parser`.
- **`packages/document/src/Parser/Loader.php:61-85`:** `Loader::load(string $path)` is strictly local-filesystem only:
  - Checks `is_file($path)` (line 63) and `is_readable($path)` (line 66).
  - Determines format solely via `pathinfo($path, PATHINFO_EXTENSION)` mapped through `Format::fromExtension()` (`packages/contracts/src/Spec/Enum/Format.php:12-19`: `'yaml'|'yml'|'json'`).
  - Reads via `@file_get_contents($path)` (line 79) and decodes using `SymfonyYamlDecoder` or `NativeJsonDecoder` configured with `DecodePolicy` (`packages/document/src/Parser/DecodePolicy.php:9-20`: default 5 MiB, depth 64, 100k nodes).
- **`packages/sources/src/Sources.php:73-83` & `SourcesInterface.php:30`:** **Already exposes `fetch(string $urlOrPath, string $basePath = ''): string`**! It resolves the scheme via `UriReferenceResolver::resolve()` (`Sources.php:203-222`), enforces `FetchPolicy::allowsScheme()` (`Sources.php:224-235`), and delegates to `DefaultSourceResolver::fetch()` (`packages/sources/src/Resolver/DefaultSourceResolver.php:182-197`), which caches raw payloads in `$rawCache[$canonicalUri]` and dispatches to:
  - `HttpFetcher` (`packages/sources/src/Resolver/Fetchers/HttpFetcher.php:45-112`) for `http` / `https` (PSR-18 `ClientInterface`, W3C `traceparent` injection, `FetchPolicy::$maxBytes` check, PSR-3 logs + `TracerInterface` spans).
  - `LocalFetcher` (`packages/sources/src/Resolver/Fetchers/LocalFetcher.php:16-44`) for `file`.
- **CLI document loading entry points:**
  - `packages/cli/src/Console/DocumentLoader.php:20-29` (used by `ExplainCommand.php:38`, `ListWorkflowsCommand.php:34`, `RenderCommand.php:40`): calls `($arazzo ?? Arazzo::make())->document()->load($file)`.
  - `packages/cli/src/Console/Run/RunPreflight.php:24-39` (used by `RunExecutor.php:53`): calls `$facade->load($file)` and immediately runs `chdir(dirname($file))` (line 31).
  - `packages/cli/src/Console/Command/ValidateCommand.php:93-99`: calls `$app->document()->load($file)`.

### 1.2 Concrete Blockers Preventing `arazzo run https://...` and `arazzo validate https://...`

1. **`Loader::load()` rejects URLs (`packages/document/src/Parser/Loader.php:63-72`):** `is_file('https://...')` returns `false`, throwing `LoaderException::notFound()`. Even if `load()` accepted streams, `pathinfo()` breaks on query strings (e.g., `https://host/spec.yaml?token=abc` yields extension `yaml?token=abc`) and extensionless endpoints (`/arazzo`).
2. **CLI bypasses `Sources::fetch()` (`DocumentLoader.php:23`, `RunPreflight.php:30`, `ValidateCommand.php:94`):** None of the CLI loading paths inspect URI schemes or route `http://`/`https://` targets through `$app->sources()->fetch($file)`.
3. **Destructive `chdir(dirname($file))` in `RunPreflight::load()` (`packages/cli/src/Console/Run/RunPreflight.php:31`):** Calling `chdir(dirname('https://example.com/workflows/petstore.arazzo.yaml'))` passes `'https://example.com/workflows'` to `chdir()`, which fails at runtime and emits a PHP warning. This global `chdir()` exists only as a workaround because protocol operation resolvers rely on `getcwd()` (see Blocker #6).
4. **Local-path assumptions in `ValidateCommand` (`packages/cli/src/Console/Command/ValidateCommand.php:112,120-121,155`):**
   - Line 112 & 121: `dirname($file)` is passed as `$basePath` to `inspectSources()` and `knownOperations()`. While `dirname('https://host/dir/doc.yaml')` happens to return `'https://host/dir'`, `dirname('https://host/doc.yaml')` returns `'https://host'`, and query strings or trailing slashes corrupt relative RFC 3986 resolution (`UriReferenceResolver::resolve()` expects a full retrieval URI or directory URI, not a stripped `dirname()`).
   - Line 120: Without `--resolve-sources`, `ValidateCommand` forces `FetchPolicy::default()->withAllowedSchemes(['file'])`. For a remote Arazzo document whose `sourceDescriptions` use relative URLs (`./openapi.yaml`), `UriReferenceResolver` resolves them to `https://...`, which is then silently blocked by the `file`-only policy (acceptable under `ADR-005`/`ADR-014` offline base validation, but must be documented explicitly so users know `--resolve-sources` is required to validate remote relative sources).
   - Line 155: `ValidateConfigLoader::load(workingDirectory: dirname($file))` (`packages/cli/src/Console/Config/ValidateConfigLoader.php:24-34`) checks `is_file('https://.../arazzo.validate.php')` instead of falling back to `getcwd()` when `$file` is a remote URL.
5. **`ArazzoDocument` discards its retrieval URI (`packages/contracts/src/Spec/ArazzoDocument.php:17-27`, `packages/document/src/Parser/Parser.php:54-100`):** `Parser::parse(RawDocument $raw)` uses `$raw->path` only to construct `ParseContext($raw->path)` (line 56) and never stores it on `ArazzoDocument`. Only `$self` (optional author-declared URI) is stored (line 98). Consequently, downstream consumers (`Sources`, `Runner`, protocol resolvers) cannot derive the RFC 3986 retrieval base URI (`Arazzo 1.1.0 §5.2`) from an `ArazzoDocument` instance alone.
6. **Protocol operation resolvers hardcode `getcwd()` instead of using document base URI:**
   - `packages/protocol-http/src/Resolver/OpenApiOperationResolver.php:110`: `$this->loader->load($source, getcwd() ?: '')` — ignores both `$document->self` and any retrieval URI!
   - `packages/protocol-soap/src/Execution/WsdlOperationResolver.php:64`: `$this->fetcher->fetch($source->url, getcwd() ?: '')` — same!
   - `packages/protocol-rpc/src/Protocol/ProtobufOperationResolver.php:57`: `$this->fetcher->fetch($source->url, getcwd() ?: '')` — same!
   - By contrast, `packages/protocol-http/src/Resolver/AsyncApiOperationResolver.php:81-83` already resolves `$this->basePath` → `$document->self` → `getcwd() ?: ''`.
   - Without fixing these three resolvers, a remote Arazzo document containing a relative `sourceDescriptions[*].url` (e.g., `openapi.yaml`) will fail to resolve during `arazzo run https://...` because `HttpFetcher::resolveUrl()` (`packages/sources/src/Resolver/Fetchers/HttpFetcher.php:114-125`) throws `relativeUrlRequiresHttpBase` or `LocalFetcher` looks on local disk!
7. **`HttpFetcher` safety and format-detection gaps:**
   - `packages/sources/src/Resolver/Fetchers/HttpFetcher.php:85-99`: reads the entire response body into memory via `(string) $response->getBody()` **before** enforcing `$this->policy->maxBytes`. Unlike `SafeHttpDispatcher` / `OutboundSafetyGuard` in `protocol-http` (`ADR-018`), `HttpFetcher` has no streaming byte cap, no SSRF / `NetworkPolicy` (link-local/private IP blocking), and no redirect hop/downgrade bounds (Guzzle default `allow_redirects: true` follows up to 5 redirects including HTTPS→HTTP downgrades and cross-origin redirects).
   - `packages/sources/src/Resolver/DefaultSourceResolver.php:245`: format sniffing is `str_starts_with(trim($content), '{') ? Format::Json : Format::Yaml`. While valid for Arazzo root objects (always JSON objects or YAML mappings), `HttpFetcher` discards the HTTP `Content-Type` header and final redirected URL (`effectiveUri`), losing both format hints and the RFC 3986 post-redirect retrieval URI.

### 1.3 Clean Seam Design (Respecting `ADR-006` & `ADR-010`)

- **Keep `packages/document` pure (`ADR-006`):** Do **not** add HTTP fetching or `Sources` dependencies to `Document` or `Loader`. `Document::loadFromYaml()` and `Document::loadFromJson()` are already the pure parsing boundary.
- **Carry retrieval URI on `ArazzoDocument` (`packages/contracts`):** Add optional `public ?string $retrievalUri = null` (and `public function baseUri(): ?string` returning `$this->self ?? $this->retrievalUri`, mirroring `SourceDocument::baseUri()` at `packages/contracts/src/Spec/SourceDocument.php:27-30`). Populate it in `Parser::parse()` from `$raw->path` (normalized to URI or kept as path/URI).
- **Add remote Arazzo loading in `packages/sources`:** Because `packages/sources` already depends on `arazzo-document` (`packages/sources/composer.json:12`) and owns `Sources::fetch()` + `FetchPolicy` + `UriReferenceResolver`, expose `SourcesInterface::loadDocument(string $urlOrPath, string $basePath = '', ?DocumentInterface $document = null): ArazzoDocument` (or a sibling `ArazzoDocumentLoader` wired via `ArazzoFactory`):
  1. Resolve canonical URI via `UriReferenceResolver::resolve($urlOrPath, $basePath)`.
  2. Fetch raw bytes via `Sources::fetch($urlOrPath, $basePath)` (enforcing `FetchPolicy` schemes, timeouts, and bounded streaming size; optionally sharing `OutboundSafetyPolicy` / `NetworkPolicy` if extracted to `contracts` or replicated on `FetchPolicy`).
  3. Sniff format (extension on URL path without query string, or leading `{` fallback) and delegate to `$document->loadFromJson($raw, $canonicalUri)` / `$document->loadFromYaml($raw, $canonicalUri)` so `DecodePolicy` limits and `$retrievalUri` are preserved identically for local and remote documents.
- **Unify CLI loading & remove `chdir()`:** Route `cli/Console/DocumentLoader`, `RunPreflight::load()`, and `ValidateCommand` through a single CLI helper that calls `$app->sources()->loadDocument($file)` for `http://`/`https://` (and keeps local `$app->document()->load($file)` or unified `loadDocument` for local paths). Remove `chdir(dirname($file))` from `RunPreflight.php:31`, fall back to `getcwd()` in `ValidateConfigLoader` for remote targets, and update `OpenApiOperationResolver`, `WsdlOperationResolver`, and `ProtobufOperationResolver` to resolve base URI via `$document->baseUri() ?? (getcwd() ?: '')`.

---

## 2. Exchange Capture, Step Telemetry, Criteria Verdicts & Untaken Actions

### 2.1 Existing Events, DTOs & Capture Points

#### Public Runner PSR-14 Events (`packages/runner/src/Events/`)

All 9 lifecycle events are `final readonly` public DTOs (`ADR-009`):

| Event | Fields (`packages/runner/src/Events/*.php`) | Emitted By |
|---|---|---|
| `RunStartedEvent` | `executionId`, `workflowId`, `definitionId`, `inputs`, `at` | `WorkflowExecutor.php:145,293`, `AsyncRunner` |
| `RunCompletedEvent` | `executionId`, `workflowId`, `outputs`, `at` | `WorkflowExecutor.php:218,487`, `StepExecutionWorker.php:272`, `StepOutcomeHandler.php:304` |
| `RunFailedEvent` | `executionId`, `workflowId`, `cause`, `at`, `category` | `WorkflowExecutor.php:194,259,475,507`, `StepExecutionWorker.php:282,301,349`, `StepOutcomeHandler.php:311` |
| `StepStartedEvent` | `executionId`, `workflowId`, `stepId`, `attempt`, `at` | `WorkflowExecutor.php:372`, `StepExecutionWorker.php:146` |
| `StepExecutedEvent` | `executionId`, `workflowId`, `stepId`, `statusCode`, `outputs`, `criteriaMet`, `at` | `WorkflowExecutor.php:440`, `StepExecutionWorker.php:180` |
| `StepFailedEvent` | `executionId`, `workflowId`, `stepId`, `cause`, `at`, `category` | `WorkflowExecutor.php:427`, `StepExecutionWorker.php:341` |
| `StepRetriedEvent` | `executionId`, `workflowId`, `stepId`, `attempt`, `lastError`, `at` | `WorkflowExecutor.php:415`, `StepOutcomeHandler.php:208` |
| `CorrelationPendingEvent` | `executionId`, `workflowId`, `stepId`, `correlationId`, `channelPath`, `at` | `StepExecutionWorker.php:233`, `StepOutcomeHandler.php:148` |
| `CorrelationResumedEvent` | `executionId`, `workflowId`, `stepId`, `correlationId`, `at` | `CorrelationResumer` |

#### Internal Criteria Evaluation Events & DTOs

- **`packages/expression/src/Criteria/Events/CriterionEvaluatedEvent.php:19-26` (`@internal`):** Carries `CriterionResult $result`, `string $stepId`, `?string $documentId = null` (which holds `$document?->info->version`).
- **`packages/contracts/src/Data/CriterionResult.php:16-39` (`@internal`):** Carries `SuccessCriterion $criterion`, `CriterionOutcome $outcome` (`Passed`/`Failed`/`Error`), `CriterionReason $reason`, `?string $message`.
- **`packages/contracts/src/Data/CriterionResultCollection.php:18-53` (`@internal`):** Wraps `list<CriterionResult>` with `criteriaMet()`.
- **Wiring note:** `ArazzoFactory::expression()` (`packages/core/src/ArazzoFactory.php:120-123`) ALREADY passes `$this->observability->dispatcher` into `Expression::make()`, so any PSR-14 dispatcher registered on `ObservabilityContext` receives both runner lifecycle events and `CriterionEvaluatedEvent`.

#### Result & Outcome DTOs

- **`StepExecutionOutcome` (`packages/contracts/src/Spec/StepExecutionOutcome.php:9-148`):** Already captures `statusCode`, `outputs`, `responseBody`, `inputs`, `request` (`?array<string, mixed>`), `responseHeaders`, `rawBody`, `contentType`, `failureCategory`, `exception`, and `stepsSpent`.
- **`StepExecutionResult` (`packages/runner/src/Data/StepExecutionResult.php:13-89`):** Carries ONLY `stepId`, `success`, `outputs`, `error`, `role` (`StepRole::Standard|Dependency|Target`).
- **`WorkflowExecutionResult` (`packages/runner/src/Data/WorkflowExecutionResult.php:12-142`):** Carries `workflowId`, `status`, `outputs`, `stepResults` (`array<string, StepExecutionResult>`), `stepsSpent`, `workflowCallStack`, `sequentialFallbacks`.
- **`ExecutionPolicy` (`packages/runner/src/Policy/ExecutionPolicy.php:14-114`):** Carries `budgets`, `retryPolicy`, `preflight`, `stateTtlSeconds`, `sourcePolicies`, `noDeps`. Has no exchange-capture or verbosity configuration.

#### Protocol Executor Capture Audit

| Protocol Executor | Captures `$request`? | Captures Response Headers/RawBody/ContentType? | ADR-018 `failed()` Compliance |
|---|---|---|---|
| `HttpStepExecutor` (`packages/protocol-http/src/Execution/HttpStepExecutor.php:119-140`) + `HttpStepPipeline.php:80-119` | Yes, via `RequestCompiler::requestRecord()` on success & `[method, url, headers]` on failure | Yes (`headers`, `body`, `rawBody`, `contentType`, `statusCode`) | Compliant (`StepExecutionOutcome::failed(..., failureCategory: 'transport')`, `statusCode: null`) |
| `AsyncApiStepExecutor` (`packages/protocol-http/src/Execution/AsyncApiStepExecutor.php:80-85`) | **No** (`send` returns `StepExecutionOutcome::resolved($response->getStatusCode(), [], [])`) | **No** (headers, body, rawBody, contentType all omitted) | Uncaught `ClientExceptionInterface` (not wrapped in `failed()`) |
| `SoapOperationExecutor` (`packages/protocol-soap/src/Execution/SoapOperationExecutor.php:88-140`) + `SoapFaultMapper.php:23-44` | **No** (`request` parameter omitted in both success and fault/transport paths) | Partial (`responseHeaders`, `rawBody`, `responseBody['transfer']`; no `contentType`) | **Drift:** line 103-106 constructs synthetic `SoapResponseTransfer(status: 500, ...)` via `SoapFaultMapper::map()` calling `StepExecutionOutcome::resolved(statusCode: 500, ...)` instead of `StepExecutionOutcome::failed()` |
| `RpcOperationExecutor` (`packages/protocol-rpc/src/Execution/RpcOperationExecutor.php:93-155`) + `RpcFailureMapper.php:23-44` | **No** (`request` parameter omitted in both success and failure paths) | Partial (`responseHeaders`, `rawBody`, `responseBody['transfer']`; no `contentType`) | **Drift:** line 108-111 constructs synthetic `RpcResponseTransfer(status: 500, ...)` via `RpcFailureMapper::map()` calling `StepExecutionOutcome::resolved(statusCode: 500, ...)` instead of `StepExecutionOutcome::failed()` |
| `SubWorkflowStepExecutor` (`packages/runner/src/Execution/SubWorkflowStepExecutor.php:85-95`) | Synthetic (`['method' => 'WORKFLOW', 'url' => '#workflows/...']`) | N/A (`outputs` + `stepsSpent` propagated; child `stepResults` are discarded) | Uses `statusCode: 200/500` with `failureCategory: 'subworkflow'` |

### 2.2 What Is Missing for Live Progress, `--verbose` Exchanges, Criteria Verdicts & Untaken Actions

1. **Live Step Progress in CLI:**
   - The runner already dispatches `RunStartedEvent`, `StepStartedEvent`, `StepRetriedEvent`, `StepExecutedEvent`, `StepFailedEvent`, `RunCompletedEvent`, and `RunFailedEvent` in real time.
   - However, `RunExecutor::execute()` (`packages/cli/src/Console/Run/RunExecutor.php:70-87`) never attaches a PSR-14 `EventDispatcherInterface` via `$app->withObservability(...)`. All output is rendered post-hoc by `RunOutputRenderer::render()` (`packages/cli/src/Console/Run/RunOutputRenderer.php:20-46`).
   - Additionally, `StepRetriedEvent` in `WorkflowExecutor.php:415-422` and `StepOutcomeHandler.php:208-215` hardcodes `lastError: null` and omits `delaySeconds` (`$transition->delaySeconds`).
   - Also note `StepExecutionWorker.php:180` (async path) dispatches `StepExecutedEvent` even when `$criteriaMet === false` (unless an exception is thrown), whereas sync `WorkflowExecutor.php:425-448` dispatches `StepFailedEvent` whenever `$result->isFailed()` (including criteria failures) and never dispatches `StepExecutedEvent` on failure. This sync/async event semantics discrepancy must be unified if CLI or reporters subscribe to step events.

2. **HTTP/Protocol Exchange Capture (`--verbose`) & Step Timing:**
   - **Dropped at the runner boundary:** `StepExecutor::execute()` (`packages/runner/src/Sync/StepExecutor.php:80,108-115,141-151`) writes `request` and `response` into `WorkflowContext`. `WorkflowExecutor::runStepIteration()` (`packages/runner/src/Sync/WorkflowExecutor.php:375-393`) reads `$raw = $stepContext->getStepRecord($stepId)`, extracts only `exception`, `failureCategory`, and `statusCode`, and **discards the entire `request` and `response` payload** when instantiating `StepExecutionResult` and dispatching `StepExecutedEvent`/`StepFailedEvent`.
   - **No step duration / timestamps:** `WorkflowExecutor::runStepIteration()` does not record start/end timestamps (`$this->clock->now()`) or `durationMs` on `StepExecutionResult` or `StepExecutedEvent`/`StepFailedEvent`.
   - **Retry attempt overwriting:** `WorkflowExecutor::executeCanonically()` (`WorkflowExecutor.php:328`) and `executeStepSequence()` (`WorkflowExecutor.php:185`) assign `$results[$stepId] = $stepResult`, overwriting earlier failed attempts when a step retries. There is no `list<StepAttempt>` / per-attempt exchange log.
   - **Capture timing bugs inside `protocol-http`:**
     - `HttpStepPipeline::dispatch()` (`packages/protocol-http/src/Execution/HttpStepPipeline.php:93-101`) assigns `$capturedRequest = $request` **before** `$activeInjector->inject(...)` (so `Idempotency-Key` is missing from `$capturedRequest`), **before** `DefaultOpenApiExecutor::injectTraceContext()` (`DefaultOpenApiExecutor.php:106`, so `traceparent` is missing), and **before** `SafeHttpDispatcher::dispatch()` follows redirects (`SafeHttpDispatcher.php:55-84`, so redirect hops and final effective URI are invisible).
     - Conversely, `DefaultOpenApiExecutor::execute()` (`DefaultOpenApiExecutor.php:98`) injects `SourcePolicy` credentials **before** `$requestInterceptor` runs at line 102 — meaning raw secrets land directly inside `$capturedRequest` (see Section 3).
     - `RequestCompiler::requestRecord()` (`packages/engine/src/Execution/RequestCompiler.php:151-158`) drops raw request body string (only captures array `$payload->body`, returning `[]` for scalar/form/XML bodies) and drops `protocolVersion` / `bodyMediaType` / `requestBodyBytes`.
     - `HttpStepPipeline.php:107-111` (failure path) builds an ad-hoc `[method, url, headers]` array whose `headers` values are `array<string, list<string>>` (unflattened), inconsistent with `RequestCompiler::flattenHeaders()` (`array<string, string>`).
   - **SOAP, RPC, AsyncAPI parity:** `SoapOperationExecutor`, `RpcOperationExecutor`, and `AsyncApiStepExecutor` must populate `StepExecutionOutcome::$request` (using the same canonical exchange shape) and SOAP/RPC should migrate transport failures to `StepExecutionOutcome::failed()` per `ADR-018`.

3. **Evaluated Criteria Verdicts:**
   - **Discarded by `StepExecutor`:** `StepExecutor::handleSuccessfulOutcome()` (`packages/runner/src/Sync/StepExecutor.php:129`) calls `$this->expression->evaluateSuccessCriteria($step, $context, $document)`, which returns only `bool` and discards the `CriterionResultCollection`.
   - **Default criteria are invisible:** `CriteriaEvaluator::evaluateSuccessCriteria()` (`packages/expression/src/Criteria/CriteriaEvaluator.php:77-96`) handles three implicit defaults (HTTP 2xx when `successCriteria === []`, sub-workflow success, receive message arrival) by returning `bool` directly — emitting **zero** `CriterionEvaluatedEvent`s and producing **no** `CriterionResult`.
   - **Internal & context-poor event DTO:** `CriterionEvaluatedEvent` (`packages/expression/src/Criteria/Events/CriterionEvaluatedEvent.php:19-25`), `CriterionResult`, and `CriterionResultCollection` are all `@internal`. Furthermore, `CriterionEvaluatedEvent` lacks `executionId`, `workflowId`, `attempt`, and evaluation scope (cannot tell whether a criterion came from `step.successCriteria` vs. an `onSuccess`/`onFailure` action's `criteria`!).
   - **Short-circuit visibility:** `CriteriaEvaluator::evaluateCriteria()` (`CriteriaEvaluator.php:123-125`) breaks on the first non-`Passed` criterion, leaving remaining criteria unevaluated (not recorded as `Skipped`/`NotEvaluated`).

4. **Untaken Actions (`onSuccess`, `onFailure`, Workflow-Level Actions):**
   - `WorkflowEngine::evaluateActions()` (`packages/runner/src/Sync/WorkflowEngine.php:131-152`) iterates `$this->navigator->resolveActions(...)` (which merges step-level and workflow-level actions in precedence order), evaluates each action's `$action->criteria`, and immediately returns the first matching `Transition`.
   - **All action-routing telemetry is lost:**
     - `Transition` (`packages/runner/src/Execution/Data/Transition.php:15-24`) records only `type`, `state`, `stepId`, `workflowId`, `delaySeconds`, `status` — NOT the taken action's `name`/`type` (`ActionKind`), NOT whether fallback transition was used, and NOT the list of untaken candidate actions!
     - Candidate actions skipped because their criteria returned false (`WorkflowEngine.php:140-142`), skipped because `retryLimit` was exhausted (`WorkflowEngine.php:195-204`, which only appends an untyped array to `$state->errors`), or bypassed after a prior action matched are completely invisible to both `StepExecutionResult` and PSR-14 events.
     - Note also: actions from the *opposite* branch (e.g., `onFailure` actions when the step succeeded, or `onSuccess` actions when it failed) are never even passed to `evaluateActions()`, though verbose/diagnostic reports often want to distinguish **evaluated-but-unmatched**, **retry-exhausted**, **short-circuited (after earlier match)**, and **branch-not-applicable** actions.

### 2.3 Clean Seam Design (Respecting `ADR-009`, `ADR-010`, `ADR-017`, `ADR-018`)

- **Protocol-agnostic exchange DTO in `packages/contracts/src/Data/` (`ADR-009`):** Introduce a transport-free, `final readonly` `StepExchange` (with `RequestSnapshot` + `ResponseSnapshot` value objects: `protocol`, `method`, `url`, `headers`, `body`, `rawBody`, `contentType`, `statusCode`, `durationMs`, `redirectHops`, `redacted: bool`). Because it lives in `packages/contracts` with zero PSR-7 / Guzzle / HTTP types, `packages/runner` stays 100% protocol-agnostic and ArchTest-clean.
- **Promote criteria & action-evaluation DTOs in `packages/contracts/src/Data/`:**
  - Promote `CriterionResult`, `CriterionOutcome`, `CriterionReason`, and `CriterionResultCollection` out of `@internal` to public contract DTOs (and add a helper method on `ExpressionInterface`, e.g., `evaluateSuccessCriteriaDetailed(Step, WorkflowContextInterface, ?ArazzoDocument): CriterionResultCollection`, which synthesizes a `CriterionResult` for default 2xx / sub-workflow / receive checks too).
  - Introduce `ActionEvaluation` (`actionName`, `actionType`, `branch`, `outcome: Taken|CriteriaNotMet|RetryExhausted|ShortCircuited`, `criteriaResults`, `targetStepId`, `targetWorkflowId`, `delaySeconds`).
- **Surface on `Transition`, `StepExecutionResult`, and Runner Events (`packages/runner`):**
  - Attach `?ActionEvaluation $takenAction` and `list<ActionEvaluation> $actionEvaluations` onto internal `Transition`.
  - Extend `StepExecutionResult` (`ADR-017`) with optional, backwards-compatible properties (defaulting to `null`/`[]`): `?int $statusCode = null`, `?float $durationMs = null`, `int $attempt = 1`, `?StepExchange $exchange = null`, `?CriterionResultCollection $criteriaResults = null`, `?ActionEvaluation $takenAction = null`, `array $untakenActions = []`, `array $attempts = []`.
  - Extend `StepExecutedEvent` and `StepFailedEvent` with optional trailing parameters (`?float $durationMs = null`, `?StepExchange $exchange = null`, `?CriterionResultCollection $criteria = null`, `?ActionEvaluation $takenAction = null`, `array $untakenActions = []`), and add `delaySeconds` + actual `$lastError` to `StepRetriedEvent` — preserving backward compatibility while powering live CLI progress and verbose/JSON reporters solely via PSR-14 listeners (`ADR-010` Tier 3).
- **Opt-in capture policy (`ADR-010`):** Add an immutable `ExchangeCapturePolicy` (or `CapturePolicy` on `ExecutionPolicy`, default metadata-only or capped `maxBodyBytes`, opt-in full body capture for `--verbose`) so production runs do not retain multi-megabyte raw response bodies in memory or durable state stores.

---

## 3. Secret Redaction

### 3.1 Audit of Existing Secret Handling

A monorepo-wide search across `packages/{contracts,engine,cli,runner,protocol-http,sources}/src` confirms **there are currently zero redaction services, value maskers, or header/body sanitizers**. The only secret-handling code that exists today is:

1. **`Credential` (`packages/contracts/src/Policy/Credential.php:15-59`):**
   - Uses PHP `#[SensitiveParameter]` on constructor/factory secret parameters (`value`, `password`, `token`, `accessToken`).
   - Implements `__debugInfo()` (lines 50-59) replacing non-null `value` and `password` with `'[REDACTED]'`.
2. **`WorkflowContext::toArray()` (`packages/contracts/src/State/WorkflowContext.php:58-71, 386-412`):**
   - Deliberately excludes `$this->activeSourcePolicy` from `toArray()`, and `StepExecutor.php:76` clears `$context->withActiveSourcePolicy(null)` immediately after the plugin call.
3. **Cross-origin redirect header stripping (`packages/protocol-http/src/Execution/SafeHttpDispatcher.php:32-36, 172-179` & `SourcePolicyApplicator.php:84-101`):**
   - Strips `Authorization`, `Proxy-Authorization`, `Cookie`, plus API-key header names injected by `SourcePolicyApplicator` on cross-origin redirects only — not used for logging, events, or output redaction.

### 3.2 Concrete Secret Leak Vectors Identified

| # | Leak Vector | Primary Source Citation | Mechanism |
|---|---|---|---|
| **L1** | **Persisted `WorkflowContext` & `ExecutionState` contain raw injected credentials** | `DefaultOpenApiExecutor.php:98-104` → `HttpStepPipeline.php:94` → `RequestCompiler.php:146-159` → `StepExecutor.php:80` → `WorkflowContext.php:63` / `ExecutionState.php:185` | `SourcePolicyApplicator::applyToRequest()` injects `Authorization: Bearer ...`, `Basic ...`, API-key headers, cookies, and **query-string API keys** (`SourcePolicyApplicator.php:192-235`) **before** `$requestInterceptor` captures `$capturedRequest`. `RequestCompiler::requestRecord()` then writes those raw headers, query params, and full URL into `$context->steps[$stepId]['request']`, which IS serialized by `WorkflowContext::toArray()` and `ExecutionState::toArray()`! |
| **L2** | **`SourcePolicy::$headers` lacks debug redaction** | `packages/contracts/src/Policy/SourcePolicy.php:19-25` | Static headers (e.g., `Authorization`, `X-API-Key`) placed in `SourcePolicy::withHeader()` are plain public array entries with no `__debugInfo()` masking. |
| **L3** | **Logs & tracer spans emit full URLs containing query-string secrets** | `DefaultOpenApiExecutor.php:244,260,270,282`; `HttpFetcher.php:48,64,78,103` | Logs and spans record `'url' => (string) $request->getUri()` verbatim, exposing `?api_key=...` or `?access_token=...` credentials. |
| **L4** | **Failure outcomes capture raw headers and raw exception messages** | `HttpStepPipeline.php:104-112`; `StepExecutionOutcome.php:90` | Transport exceptions capture unredacted `$capturedRequest->getHeaders()` and raw client exception messages (which frequently embed full URLs with query credentials). |
| **L5** | **Events, execution results, and CLI output print unmasked inputs & outputs** | `RunStartedEvent.php:19`; `StepExecutedEvent.php:19`; `RunCompletedEvent.php:17`; `WorkflowExecutionResult.php:125-141`; `RunOutputRenderer.php:40-45` | Workflow inputs (e.g. `client_secret`, `apiKey`, `password`), step outputs (e.g. `access_token`, `sessionToken`), and JSON/terminal output undergo zero by-name or by-value masking. |

### 3.3 Required Seam for By-Value + By-Name Redaction

1. **Pure `RedactionPolicy` + `SecretRedactor` in `packages/contracts/src/Policy/` (or policy in `contracts` and engine/redactor in `contracts` or `engine`):**
   - Placing `RedactionPolicy` (`final readonly`, `DEFAULT_*`, `::default()`, `with*()` per `ADR-010`) and a pure, zero-dependency `SecretRedactor` in `packages/contracts` (or `RedactionPolicy` in `contracts` + `SecretRedactor` in `engine` — note `sources` does **not** depend on `engine` per `packages/sources/composer.json:11-13`, whereas **every** package depends on `contracts`!). Placing both `RedactionPolicy` and `RedactorInterface` (or pure `SecretRedactor` value service) in `packages/contracts` allows `sources`, `protocol-*`, `runner`, `engine`, and `cli` to share one canonical redactor without adding any package dependency.
2. **Dual-strategy masking:**
   - **By-name (structural):** Case-insensitive key/header/query-param matching against a configurable denylist (`authorization`, `proxy-authorization`, `cookie`, `set-cookie`, `x-api-key`, `api-key`, `apikey`, `x-auth-token`, `x-access-token`, plus substring/regex patterns `*secret*`, `*token*`, `*password*`, `*passwd*`, `*credential*`, `*private_key*`), applied recursively to header maps, query maps, JSON/array bodies, and URI query strings (preserving scheme/host/path/param names while replacing values with `[REDACTED]`, and preserving auth scheme prefixes like `Bearer [REDACTED]` / `Basic [REDACTED]` when helpful).
   - **By-value (content-wide):** Automatically harvest secret strings from:
     - Every `Credential` in `ExecutionPolicy::$sourcePolicies` (`value`, `password`, computed `base64(user:pass)`, `rawurlencode(value)`),
     - Any explicitly declared CLI/runtime secret inputs (e.g., `--secret` / env-sourced values / OpenAPI `securitySchemes` + JSON Schema `writeOnly: true` / `format: password` input properties).
     - Apply longest-first substring replacement across strings, raw bodies, URLs, header values, exception messages, and rendered JSON/terminal strings, guarded by a configurable `minSecretLength` (e.g., `>= 4` chars) to prevent corrupting ordinary text.
3. **Critical semantic boundary (Live Evaluation vs. Observability/Persistence):**
   - **Do NOT redact live runtime state before expression evaluation:** Arazzo workflows routinely extract an `access_token` in step 1 (`$steps.login.outputs.token`) and pass it to step 2 (`Authorization: Bearer {$steps.login.outputs.token}`). If `WorkflowContext::$steps[*]['response']` or `$outputs` were redacted in-place, step 2 would send `Bearer [REDACTED]`!
   - **DO redact at every outward boundary:**
     1. **Request snapshot / persisted step request:** Scrub `SourcePolicy`-injected credentials before storing in `StepExchange`, `StepExecutionOutcome::$request` (for observability), `WorkflowContext::toArray()` (for durable stores), and PSR-3/Tracer attributes. (If a step itself references `$request.header.*` in expressions, keep raw headers only in transient in-memory evaluation scope, or redact on `toArray()` + `StepExchange` construction.)
     2. **PSR-14 Events & `WorkflowExecutionResult` / `StepExecutionResult` snapshots:** Apply `SecretRedactor` when constructing `StepExchange`, `StepExecutedEvent`, `StepFailedEvent`, `RunStartedEvent` (inputs), `RunCompletedEvent` (outputs), and `toArray()` exports when redaction is enabled (default: enabled).
     3. **CLI Output & JSON Reports:** Apply `SecretRedactor` as a defense-in-depth final pass in `RunOutputRenderer`, verbose exchange printers, and JSON report serializers, with an explicit opt-out flag (`--no-redact` / `RedactionPolicy::disabled()`) only for local debugging if needed.

---

## 4. Document Bundling, Dereferencing & Cross-Document Workflow References

### 4.1 Existing `$ref`, JSON Schema, `$self` & Base URI Primitives

| Primitive | Location | What It Does Today | Limitations for Bundling / Dereferencing |
|---|---|---|---|
| **`UriReferenceResolver`** | `packages/sources/src/Resolver/UriReferenceResolver.php:15-79` | Full RFC 3986 relative URI resolution via `GuzzleHttp\Psr7\UriResolver`, Windows drive normalization, local `file://` canonicalization (`..`/`.` collapse) | Pure URI math only; does not split or resolve JSON Pointer fragments (`#/...`) |
| **`SourceIdentityCollection`** | `packages/sources/src/Resolver/SourceIdentityCollection.php:22-137` | Immutable O(1) index implementing Arazzo 1.1.0 §5.2: identity (`$self`) lookup first, retrieval URI fallback second; detects duplicate `$self` collisions across distinct retrieval URIs (`duplicateSelfUri`); `extractSelfUri()` resolves relative `$self` against retrieval URI | Marked `@internal`; tracks `SourceDocument`s only, not parsed `ArazzoDocument` graphs or `$ref` target maps |
| **`SourceDocument::baseUri()`** | `packages/contracts/src/Spec/SourceDocument.php:27-30` | Returns `$this->selfUri ?? $this->canonicalUri` | Exists on `SourceDocument`, missing on `ArazzoDocument` |
| **`SelfUriSyntaxRule`** | `packages/document/src/Plugins/ValidationRule/SelfUriSyntaxRule.php:17-65` | Validates `$self` is non-empty, fragment-free, whitespace-free RFC 3986 URI-reference | Validation-only |
| **`DefaultSourceResolver`** | `packages/sources/src/Resolver/DefaultSourceResolver.php:34-260` | Caches seeded & fetched `SourceDocument`s, tracks `$identities`, guards against circular source fetches via `$resolving` (`UnresolvableReferenceException::circularReference()`) | Circular guard keys on `$source->name` rather than canonical URI; no `$ref` traversal inside decoded arrays |
| **`RefHoister`** | `packages/document/src/Validator/Schema/RefHoister.php:14-70` | Rewrites draft 2020-12 sibling `$ref`s into `allOf` for `justinrainbow/json-schema` inside `OfficialSchemaRule.php:121` | Strictly a metaschema compatibility shim for `OfficialSchemaRule`; does NOT resolve external or internal `$ref` pointers |
| **`OpenApiDocumentLoader`** | `packages/protocol-http/src/Resolver/OpenApiDocumentLoader.php:45-51` | Calls `cebe\openapi\Reader::readFromJson()` + `$openapi->resolveReferences(new ReferenceContext(...))` | Lives in `protocol-http`, depends on `cebe/php-openapi` (explicitly forbidden in `document`, `sources`, and `runner` by ArchTests!), and bypasses `Sources::fetch()` / `FetchPolicy` when `cebe` chases external `$ref`s directly |
| **`ReusableParameterResolver` & `WorkflowNavigator::resolveAction()`** | `packages/engine/src/Execution/ReusableParameterResolver.php`; `packages/runner/src/Sync/WorkflowNavigator.php:127-151` | Runtime resolution of Arazzo `Reusable` objects (`$components.parameters.*`, `$components.successActions.*`, `$components.failureActions.*`) | Runtime-only, single-document `$components` lookup; does not dereference `$components.inputs.*`, JSON Schema `$ref`s inside `workflow.inputs`, or cross-document references |

**Net finding on bundling/dereferencing:** There is **no** general JSON `$ref` resolver, Arazzo `Reusable` inliner, or multi-document bundler anywhere in `packages/sources` or `packages/document`. However, `packages/sources` already holds every foundational building block (`Sources::fetch()`, `DefaultSourceResolver`, `FetchPolicy`, `UriReferenceResolver`, `SourceIdentityCollection`, `Decoders::for()`, and `arazzo-document`).

### 4.2 Existing `$sourceDescriptions.<name>.<workflowId>` Handling Across Layers

Auditing every reference site across `contracts`, `document`, `expression`, `sources`, and `runner` exposes a fragmented, inconsistent picture:

| Layer & File | Exact Line(s) | Current Behavior | Gap / Bug |
|---|---|---|---|
| **Contracts:** `SourceDescriptionCollection::hasExternalSourceFor()` | `packages/contracts/src/Spec/SourceDescriptionCollection.php:59-64` | Checks `$sourceDesc->type === SourceType::Arazzo && str_starts_with($workflowId, $sourceDesc->name.'.')` | **Spec syntax bug:** Matches bare `<name>.<workflowId>` instead of Arazzo-spec `$sourceDescriptions.<name>.<workflowId>`! |
| **Validator:** `StepNestedWorkflowExistsRule` | `packages/document/src/Plugins/ValidationRule/StepNestedWorkflowExistsRule.php:26-34` | Calls `$doc->hasExternalSourceFor($s->target->workflowId)` | Because of the `SourceDescriptionCollection` bug above, accepts `<name>.<wfId>` and **falsely rejects** spec-valid `$sourceDescriptions.<name>.<wfId>`! Also never verifies target workflow existence even when `--resolve-sources` is on. |
| **Validator:** `StepNestedWorkflowNoCycleRule` | `packages/document/src/Plugins/ValidationRule/StepNestedWorkflowNoCycleRule.php:25` | Skips any `workflowId` containing `.` | Safe locally, cannot detect cross-document cycles across bundled/resolved Arazzo sources. |
| **Validator:** `StepDependsOnNoCycleRule` | `packages/document/src/Plugins/ValidationRule/StepDependsOnNoCycleRule.php:27, 105-111` | Matches `/^\$sourceDescriptions\.[^.]+\.[^.]+\.steps\.[^.]+$/` and skips offline resolution | Accepts spec syntax, but does **not** check that the named source exists or is `type: arazzo`! |
| **Validator:** `WorkflowDependsOnExistsRule` | `packages/document/src/Plugins/ValidationRule/WorkflowDependsOnExistsRule.php:23-29` | Checks only `isset($symbols->workflows[$dep])` | **Rejects** cross-document `workflow.dependsOn` (`$sourceDescriptions.<name>.<workflowId>`). |
| **Validator:** `ActionGotoTargetResolvesRule` | `packages/document/src/Plugins/ValidationRule/ActionGotoTargetResolvesRule.php:53-55` | Checks only `isset($global->workflows[$workflowId])` | **Rejects** cross-document `onSuccess`/`onFailure` `goto`/`retry` targeting `$sourceDescriptions.<name>.<workflowId>`. |
| **Validator:** `SubWorkflowInvokeTargetResolvesRule` | `packages/document/src/Plugins/ValidationRule/SubWorkflowInvokeTargetResolvesRule.php:73-84` | Checks only `in_array($target, $localIds, true)` | **Rejects** cross-document `x-invoke` / `invoke` targets. |
| **Expression:** `ReferenceTailParser` & `ExpressionEvaluator` | `packages/expression/src/Internal/ReferenceTailParser.php:106-130`; `packages/expression/src/ExpressionEvaluator.php:101-113` | Parser parses `$sourceDescriptions.<name>.<subPath>` into `SourceRef($name, $subPath)`, **but** `ExpressionEvaluator::source()` only matches `'url'` and `'type'` (`default => null`) | Runtime expressions like `$sourceDescriptions.<name>.workflows.<id>.outputs.<x>` evaluate to `null`. |
| **Sources:** `SourceInspector` & `DefaultNormalizers` | `packages/sources/src/Inspection/SourceInspector.php:37-49,137-156`; `packages/sources/src/Normalizer/DefaultNormalizers.php:20-26` | `SourceDescription::inferFromContent()` (`SourceDescription.php:68-70`) detects `SourceType::Arazzo`, and `SourceInspector` validates reachability/type — **but** `DefaultNormalizers::make()` only registers `OpenApiSourceNormalizer` and `AsyncApiSourceNormalizer` | No `ArazzoSourceNormalizer` (or external workflow extractor); external workflow IDs are never collected during `--resolve-sources`. |
| **Runner (Sync):** `SubWorkflowStepExecutor` | `packages/runner/src/Execution/SubWorkflowStepExecutor.php:48-62, 78-80` | Calls `$document->findWorkflow($step->target->workflowId)` only | Always throws `ExecutionException::subWorkflowNotFound()` for `$sourceDescriptions.<name>.<workflowId>`. |
| **Runner (Sync):** `WorkflowExecutor` & `WorkflowEngine` | `WorkflowExecutor.php:246,335`; `WorkflowEngine.php:208,225`; `WorkflowDependencyResolver.php:31-73` | All look up workflows exclusively in `$document->findWorkflow()` / `$document->workflows` | Cross-document `workflow.dependsOn`, `goto`, and `retry` throw `UnknownWorkflowException` / `GotoTargetNotFoundException`. |
| **Runner (Async):** `SubWorkflowInvoker` & `StepExecutionWorker` | `packages/runner/src/Async/SubWorkflowInvoker.php:32-42`; `packages/runner/src/Async/StepExecutionWorker.php:294` | Look up `$document->findWorkflow()` from single `DefinitionStoreInterface` entry | Cannot dispatch or resume workflows belonging to external Arazzo documents. |
| **Runner Policy:** `SourcePolicyResolver` | `packages/runner/src/Execution/SourcePolicyResolver.php:32-45` | Rejects dotted keys (`dottedKeyReserved`) and `type: arazzo` keys (`arazzoSourceNotAddressable`) | Intentionally reserved by `ADR-009` specifically for future nested Arazzo scoping (e.g., `billingArazzo.stripeApi`)! |
| **State:** `WorkflowContext` & `ExecutionState` | `packages/contracts/src/State/WorkflowContext.php:20,110-134,178-200` | `workflowCallStack` is `list<string>` (bare workflow IDs); `$workflows` map is keyed by bare `workflowId` | Two different Arazzo documents defining a workflow with the same `workflowId` (e.g., `authenticate`) will falsely trigger `WorkflowCycleException` in `WorkflowNavigator::assertWorkflowEntry()` (`WorkflowNavigator.php:61`) and overwrite each other in `$context->workflows`! |

### 4.3 Cleanest Package Seams for Bundling, Dereferencing & Cross-Document Execution

#### Seam A: Bundling / Dereferencing / Resolution (`bundle`, `dereference`, `resolve`)

- **Primary home: `packages/sources`** (e.g. `Alama\Arazzo\Sources\Bundle\` with `DocumentBundler`, `RefDereferencer`, `BundlePolicy` per `ADR-010`, exposed on `SourcesInterface` or a dedicated `Bundler` facade in `packages/sources` and surfaced on `ArazzoFactory`):
  - **Why `packages/sources`:** `packages/sources` already depends on `arazzo-contracts`, `arazzo-document`, and `arazzo-expression`, owns `Sources::fetch()`, `FetchPolicy`, `UriReferenceResolver`, `SourceIdentityCollection`, and `DefaultSourceResolver`, and is strictly forbidden from importing `cebe\openapi` or `runner` (`packages/sources/tests/ArchTest.php:18-45`).
  - **Core capabilities to build on existing seams:**
    1. **RFC 3986 + JSON Pointer resolver:** Extend `UriReferenceResolver` with fragment splitting (`baseUri` + `#/json/pointer`) and JSON Pointer evaluation (reusing `JsonPointer` from `arazzo-expression`, which `sources` already requires!) backed by `SourceIdentityCollection` (`$self`-first, retrieval-URI-second) and a canonical-URI cycle stack (fixing `DefaultSourceResolver`'s name-keyed `$resolving` gap).
    2. **Three distinct operations:**
       - **`resolve`**: Fetch and verify the transitive graph of `ArazzoDocument` + external `sourceDescriptions` (`openapi`, `asyncapi`, `arazzo`, etc.) into an immutable `ResolvedDocumentGraph` (root doc + keyed `SourceIdentityCollection` of decoded sources and parsed child `ArazzoDocument`s).
       - **`dereference`**: Inline internal/external JSON Schema `$ref`s (e.g., inside `workflow.inputs`, `components.inputs`) and Arazzo `Reusable` `$components.*` references into a resolved raw array / `ArazzoDocument`, preserving cycle-safe handling (stopping or keeping local `$defs` anchors on recursive schemas).
       - **`bundle`**: Produce a self-contained single Arazzo document (YAML/JSON) by hoisting external `type: arazzo` workflows (with deterministic collision-free workflow ID remapping and rewritten `$sourceDescriptions.<name>.<wfId>` / `$workflows.*` / `sourceDescriptions` references) and optionally inlining external JSON Schema `$ref`s into `components.inputs` / `$defs`.
  - **Keep `packages/document` pure (`ADR-006`):** Any purely in-memory AST/raw-array normalization or serialization (`ArazzoDocument` → YAML/JSON emitter) belongs in `packages/document`, while all I/O-driven resolution/bundling stays in `packages/sources`.

#### Seam B: Cross-Document Workflow References & Execution

1. **Canonical reference VO in `packages/contracts/src/Spec/`:**
   - Add `ExternalWorkflowReference` (`final readonly class` with `sourceName`, `workflowId`, `parse(string): ?self`, `toString(): string`) recognizing canonical `$sourceDescriptions.<name>.<workflowId>` (and optionally configurable legacy `<name>.<workflowId>` if backwards-compatibility is required).
   - Fix `SourceDescriptionCollection::hasExternalSourceFor()` (`packages/contracts/src/Spec/SourceDescriptionCollection.php:59-64`) to match `$sourceDescriptions.<name>.<workflowId>` against `type: arazzo` sources.
2. **Thin resolution port in `packages/contracts/src/Interfaces/` (`ADR-009` compliance):**
   - Because `packages/runner/tests/ArchTest.php:55` forbids `Alama\Arazzo\Runner` from importing `Alama\Arazzo\Sources`, define a minimal contract in `packages/contracts/src/Interfaces/`:
     ```php
     interface ExternalDocumentResolverInterface
     {
         public function resolveWorkflowDocument(
             ArazzoDocument $parentDocument,
             string $sourceName,
         ): ArazzoDocument;
     }
     ```
   - Implement it in `packages/sources` using `Sources::resolve()` + `Document::loadFromJson()`/`loadFromYaml()` with `SourceIdentityCollection` caching and `$parentDocument->baseUri()` for relative URL resolution.
   - Wire it via `Runner::withDocumentResolver(ExternalDocumentResolverInterface)` / `AsyncRunner::withDocumentResolver(...)` and auto-wire it in `ArazzoFactory::configureRunner()` (`packages/core/src/ArazzoFactory.php:207-230`).
3. **Document-scoped child execution in `packages/runner`:**
   - When `SubWorkflowStepExecutor`, `WorkflowExecutor::executeWithDependencies()`, or `WorkflowEngine` (`goto`/`retry`/`invoke`) encounters an `ExternalWorkflowReference`:
     - Resolve `$childDocument = $resolver->resolveWorkflowDocument($document, $ref->sourceName)` and `$childWorkflow = $childDocument->findWorkflow($ref->workflowId)`.
     - Execute `$childWorkflow` against **`$childDocument`** (so its `sourceDescriptions`, `components`, `$self`, and relative source URLs evaluate in the child document's scope, NOT the parent's!).
     - Qualify call-stack entries by document identity (`<docBaseUri>#<workflowId>`) to prevent false-positive `WorkflowCycleException` collisions when parent and child define identical local `workflowId`s, while still enforcing `maxWorkflowDepth` and shared `maxSteps` budget (`ADR-003`).
     - Unlock `ADR-009`'s reserved dotted `SourcePolicy` keys in `SourcePolicyResolver` (`packages/runner/src/Execution/SourcePolicyResolver.php:33-44`): when executing inside child source `billingArazzo`, slice `$policy->sourcePolicies` prefixed with `billingArazzo.` (re-keying `billingArazzo.stripeApi` → `stripeApi` for the child run) so credentials never cross document boundaries.
4. **Offline-pure validation parity in `packages/document` (`ADR-005`, `ADR-006`, `ADR-014`):**
   - Update `StepNestedWorkflowExistsRule`, `WorkflowDependsOnExistsRule`, `ActionGotoTargetResolvesRule`, and `SubWorkflowInvokeTargetResolvesRule` to accept `$sourceDescriptions.<name>.<workflowId>` whenever `<name>` is a declared `type: arazzo` source (and check source existence in `StepDependsOnNoCycleRule`).
   - Mirror `KnownOperations` (`ADR-006`) / `SourceResolutionCollection` (`ADR-014`): add an immutable `KnownExternalWorkflows` carrier (or extend `SourceInspectionResult` + `SymbolTable`) populated by `SourceInspector` when `--resolve-sources` fetches `type: arazzo` sources. Base validation remains 100% offline; `--resolve-sources` additionally verifies that the referenced external `workflowId` actually exists in the fetched child Arazzo document.

---

## Suggested Implementation Order (Epic #585)

1. **Foundation (`contracts` + `sources`):** `ArazzoDocument::$retrievalUri` + `baseUri()`; `ExternalWorkflowReference` + `SourceDescriptionCollection::hasExternalSourceFor()` fix; `RedactionPolicy` + `SecretRedactor`.
2. **Remote URL loading (`sources` + `protocol-*` + `cli`):** `Sources::loadDocument()`; fix `getcwd()` hardcoding in OpenAPI/WSDL/Protobuf resolvers; harden `HttpFetcher` streaming byte cap + safety policy; remove `chdir()` from `RunPreflight` and unify CLI loading across `run`/`validate`/`explain`/`list-workflows`/`render`.
3. **Observability, Exchange Capture & Redaction (`contracts` + `expression` + `protocol-*` + `runner` + `cli`):** `StepExchange` + promoted `CriterionResult` + `ActionEvaluation`; fix SOAP/RPC/AsyncAPI exchange capture & ADR-018 synthetic-500 drift; thread exchanges/criteria/untaken actions/timing into `StepExecutionResult` & PSR-14 events; wire `SecretRedactor` at all outward boundaries; attach live PSR-14 listener + `--verbose` / JSON renderers in `cli`.
4. **Bundling & Cross-Document Workflows (`sources` + `document` + `runner` + `core` + `cli`):** `DocumentBundler` / `RefDereferencer` in `packages/sources`; `ExternalDocumentResolverInterface` wired into `Runner`/`AsyncRunner` via `ArazzoFactory`; document-scoped call stack + dotted `SourcePolicy` slicing; offline + `--resolve-sources` validator rules for cross-document workflows.
