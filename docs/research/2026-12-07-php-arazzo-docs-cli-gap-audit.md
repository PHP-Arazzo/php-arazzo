# Audit: `php-arazzo-docs` Script Examples & CLI Coverage Gap Matrix

- **Issue:** #587 (`chore(cli): audit php-arazzo-docs script examples to map CLI coverage gaps`)
- **Parent Epic:** #585
- **Audit Date:** 2026-12-07
- **Primary Sources Audited:**
  - Every `.md` and `.mdx` file under `/Users/mohammedalama/Code/PHPArazzo/php-arazzo-docs/website/docs/` (**32 files**)
  - `packages/cli/src/` (`Application`, `ValidateCommand`, `RunCommand`, `ExplainCommand`, `ListWorkflowsCommand`, `RenderCommand`, `ValidateConfigLoader`, `DocumentLoader`, `RunExecutor`, `RunPreflight`, `RunHttpPolicyBuilder`, `RunOutputRenderer`, `CliRunner`)
  - Policy & credential definitions across `packages/contracts`, `packages/document`, `packages/engine`, `packages/protocol-http`, `packages/runner`, and `packages/sources`

---

## 1. Executive Summary

Every documentation page in `php-arazzo-docs` (**32 files**) was read directly and audited for PHP code blocks and `php -r` snippets.

| Metric | Count | Notes |
|---|---:|---|
| Docs files scanned (`.md` / `.mdx`) | **32** | 100% of `website/docs/` |
| Total PHP code examples cataloged | **43** | 39 substantive scripts + 4 `php -r "class_exists(...)"` install checks |
| **Operational (CLI-targetable)** | **23** | 53.5% of all snippets (59.0% of the 39 substantive scripts) |
| **SDK-only (Out of scope)** | **20** | 16 substantive SDK scripts + 4 `class_exists()` install smoke checks |

### CLI Coverage of the 23 Operational Examples

| Coverage Tier | Count | Share of Operational | Examples |
|---|---:|---:|---|
| **Already supported** by `vendor/bin/arazzo` today | **8** | 34.8% | EX-01, EX-05, EX-07, EX-10, EX-12, EX-28, EX-36, EX-37 |
| **Partially supported** (gaps in flags, diagnostics, or dry-run) | **8** | 34.8% | EX-04, EX-06, EX-08, EX-23, EX-25, EX-32, EX-33, EX-43 |
| **Currently impossible** without writing a PHP script | **7** | 30.4% | EX-09, EX-11, EX-26, EX-29, EX-35, EX-38, EX-40 |

### Key Takeaways

1. **Zero authentication, server-override, or runtime policy support in `arazzo run`:** Today `vendor/bin/arazzo run` cannot pass `SourcePolicy` (`server`, `headers`, `timeoutSeconds`, `strictValidation`), `Credential` (`apiKey`, `bearer`, `basic`, `oauth2`), `ExecutionPolicy` budgets (`maxSteps`, `maxWorkflowDepth`, `executionTimeout`, `preflight`), `RetryPolicy` (`maxAttempts`, `backoffMultiplier`), `HttpPolicy` (`strictValidation`, `IdempotencyPolicy`, `OutboundSafetyPolicy`, `sourceOverrides`), or any runtime config file. Any real authenticated API workflow currently requires writing a PHP script.
2. **No preflight / dry-run or standalone input validation:** Users cannot run `Document::validateInputs()` or `Runner::preflight()` from the CLI without firing real HTTP requests (`EX-11`, `EX-25`).
3. **No source / operation inspection command:** Users cannot list normalized operations, resolved server URLs, HTTP methods/paths, or path/query parameters from declared `sourceDescriptions` (`EX-35`, `EX-40`).
4. **No `DecodePolicy` / `YamlPolicy` or `FetchPolicy` hardening controls:** Neither `validate` nor `run` exposes payload/depth/node/alias decode caps (`EX-09`) or source fetch timeouts, max bytes, allowed schemes, or strict reachability (`EX-38`, `EX-43`).
5. **Diagnostics & scripting ergonomics gap:** `RunOutputRenderer` omits `$stepResult->errorMessage()` on failed steps (`EX-23`, `EX-29`, `EX-33`), and no command supports `--format=json` (or stdin `-`) for CI pipelines and shell scripting.
6. **Existing CLI/docs defects uncovered:**
   - `RunExecutor.php` never forwards `--parallel` to `Runner` or `ExecutionPolicy` — the flag only toggles a notice in `RunOutputRenderer`.
   - `RunHttpPolicyBuilder.php` silently ignores `--rate-burst` unless `--rate-limit` is also set.
   - `RunOutputRenderer.php` never renders `$stepResult->errorMessage()` when a step fails.
   - `packages/cli/commands.md` documents `"severities"` in `arazzo.json`, whereas `ValidateConfigLoader.php:81` reads `$data['severity']`.

---

## 2. Corpus Inventory (All 32 Docs Files)

| # | Relative Path (`website/docs/...`) | PHP Snippets | Operational | SDK-only |
|---|---|---:|---:|---:|
| 1 | `contributing.md` | 0 | 0 | 0 |
| 2 | `overview.md` | 1 | 1 | 0 |
| 3 | `versioning.md` | 0 | 0 | 0 |
| 4 | `packages/cli/commands.md` | 1 | 0 | 1 |
| 5 | `packages/cli/installation.md` | 0 | 0 | 0 |
| 6 | `packages/cli/quickstart.md` | 0 | 0 | 0 |
| 7 | `packages/document/arazzo-file-reference.md` | 0 | 0 | 0 |
| 8 | `packages/document/ci-integration.md` | 1 | 1 | 0 |
| 9 | `packages/document/examples.md` | 2 | 2 | 0 |
| 10 | `packages/document/installation.md` | 1 | 0 | 1 |
| 11 | `packages/document/playground.mdx` | 0 | 0 | 0 |
| 12 | `packages/document/quickstart.md` | 1 | 1 | 0 |
| 13 | `packages/document/usage.md` | 5 | 5 | 0 |
| 14 | `packages/document/validation-rules.md` | 0 | 0 | 0 |
| 15 | `packages/expression/examples.md` | 3 | 0 | 3 |
| 16 | `packages/expression/expression-syntax.md` | 0 | 0 | 0 |
| 17 | `packages/expression/installation.md` | 1 | 0 | 1 |
| 18 | `packages/expression/openapi-interop.md` | 0 | 0 | 0 |
| 19 | `packages/expression/quickstart.md` | 1 | 0 | 1 |
| 20 | `packages/expression/usage.md` | 4 | 0 | 4 |
| 21 | `packages/runner/execution-examples.md` | 3 | 2 | 1 |
| 22 | `packages/runner/installation.md` | 1 | 0 | 1 |
| 23 | `packages/runner/protocol-setup.md` | 2 | 1 | 1 |
| 24 | `packages/runner/quickstart.md` | 2 | 1 | 1 |
| 25 | `packages/runner/step-lifecycle.md` | 1 | 1 | 0 |
| 26 | `packages/runner/usage.md` | 3 | 2 | 1 |
| 27 | `packages/sources/http-client-setup.md` | 3 | 1 | 2 |
| 28 | `packages/sources/installation.md` | 1 | 0 | 1 |
| 29 | `packages/sources/operation-resolution.md` | 1 | 1 | 0 |
| 30 | `packages/sources/quickstart.md` | 1 | 1 | 0 |
| 31 | `packages/sources/supported-formats.md` | 0 | 0 | 0 |
| 32 | `packages/sources/usage.md` | 4 | 3 | 1 |
| **Total** | **32 files** | **43** | **23** | **20** |

---

## 3. Complete Catalog of PHP Examples (`EX-01`–`EX-43`)

All file paths are relative to `/Users/mohammedalama/Code/PHPArazzo/php-arazzo-docs/website/docs/`.

### 3.1 Root & CLI Docs

| ID | File & Section (Lines) | What It Demonstrates | `php-arazzo` Classes, Facades, Policies & Options Used | Classification |
|---|---|---|---|---|
| **EX-01** | `overview.md` — `## Zero-config Entry Point (arazzo-core)` (L83–105) | Loads `workflow.arazzo.yaml` and runs `loginFlow` with `username`/`password` inputs via zero-config `Arazzo::make()`, printing final workflow status. | `Arazzo::make()`, `ArazzoFactory::document()->load()`, `ArazzoFactory::runner()->run()`, `WorkflowExecutionResult::$status` | **Operational** |
| **EX-02** | `packages/cli/commands.md` — `## Programmatic Usage` (L158–176) | Embeds `Application` with a custom `ArazzoFactory` inside a user-owned PHP console entrypoint. | `Arazzo::make()`, `Alama\Arazzo\Cli\Console\Application` | **SDK-only** (programmatic CLI embedding) |

### 3.2 `packages/document/`

| ID | File & Section (Lines) | What It Demonstrates | `php-arazzo` Classes, Facades, Policies & Options Used | Classification |
|---|---|---|---|---|
| **EX-03** | `packages/document/installation.md` — `## Install` (L25) | One-line `php -r` autoload smoke test checking `Document` class existence. | `Alama\Arazzo\Document\Document` | **SDK-only** (install check) |
| **EX-04** | `packages/document/quickstart.md` — `# Quickstart` (L10–71) | Loads an inline Arazzo 1.0.0 YAML document, prints document `info.title` and `arazzo` version, runs validation, prints errors `[code] path: message`, and prints workflow count. | `Document::make()`, `loadFromYaml()`, `validate()`, `ArazzoDocument::$info`, `$arazzo`, `$workflows`, `ValidationResult::isValid()`, `$errors` | **Operational** |
| **EX-05** | `packages/document/ci-integration.md` — `## Option 2: Standalone PHP Script (arazzo-document)` (L49–66) | CI `php -r` script that loads and validates `workflow.arazzo.yaml`, writes `[code] path: message` errors to `STDERR`, and exits `1` on failure. | `Document::make()`, `load()`, `validate()`, `ValidationResult::isValid()`, `$errors` | **Operational** |
| **EX-06** | `packages/document/examples.md` — `## Example 2: Parse, Validate & Inspect in PHP` (L58–90) | Loads and validates `workflow.arazzo.yaml`, prints title + spec version, looks up workflow `login-and-fetch`, and lists its steps and `operationReference()`. | `Document::make()`, `load()`, `validate()`, `ArazzoDocument::$info->title`, `$arazzo`, `workflows->findWorkflow()`, `Step::$stepId`, `Step::operationReference()` | **Operational** |
| **EX-07** | `packages/document/examples.md` — `## Example 3: Custom Validation Policy` (L96–121) | Applies `ValidatorPolicy` with strict spec conformance enabled and overrides `step.http_missing_success_criteria` to `Severity::Error`. | `Document::make()->withValidatorPolicy()`, `ValidatorPolicy::default()->withConformance(true)->withSeverity(..., Severity::Error)`, `load()`, `validate()` | **Operational** |
| **EX-08** | `packages/document/usage.md` — `## Loading Documents` (L24–54) | Loads Arazzo documents from disk (`.yaml`/`.yml`/`.json`) and inline YAML/JSON strings, iterating all workflows, steps, and `operationReference()`, catching `LoaderException`/`ParserException`. | `Document::make()`, `load()`, `loadFromYaml()`, `loadFromJson()`, `LoaderException`, `ParserException`, `Step::operationReference()` | **Operational** (disk/stdin inspection; inline PHP string loading is SDK-only) |
| **EX-09** | `packages/document/usage.md` — `## Hardening Decoding with DecodePolicy & YamlPolicy` (L64–94) | Configures `YamlPolicy` (`maxAliases`, `allowCustomTags`, `allowObjectDeserialization`) and `DecodePolicy` (`maxBytes`, `maxDepth`, `maxNodes`) to protect against YAML bombs and oversized payloads. | `Document::make()->withDecodePolicy()`, `DecodePolicy::default()->withMaxBytes()->withMaxDepth()->withMaxNodes()->withYamlPolicy()`, `YamlPolicy::default()->withMaxAliases()->withAllowCustomTags()->withAllowObjectDeserialization()`, `DecodeLimitException`, `LoaderException` | **Operational** |
| **EX-10** | `packages/document/usage.md` — `## Configuring Validation with ValidatorPolicy` (L104–136) | Configures `ValidatorPolicy` with `strict`, `conformance`, per-rule `severity`, and `disabled` rules, then prints separated error and warning lists. | `Document::make()->withValidatorPolicy()`, `ValidatorPolicy::default()->withStrict(true)->withConformance(true)->withSeverity(..., Severity::Warning)->withDisabled('doc.unknown_field')`, `load()`, `validate()` | **Operational** |
| **EX-11** | `packages/document/usage.md` — `## Validating Workflow Runtime Inputs` (L142–170) | Validates a JSON input payload against workflow `get-user`'s JSON Schema `inputs` definition without executing any step. | `Document::make()`, `load()`, `validateInputs()`, `InputValidationResult::isValid()`, `$errors`, `$inputs` | **Operational** |
| **EX-12** | `packages/document/usage.md` — `## Validating Against Known Source Operations` (L176–200) | Fetches and indexes all `sourceDescriptions` into `KnownOperations` via `Sources` (with PSR-18 client) and validates step `operationId`/`operationPath` references. | `Document::make()`, `Sources::make()->withHttpClient()`, `knownOperations()`, `validate($document, $knownOperations)`, Guzzle `Client`, `HttpFactory` | **Operational** |

### 3.3 `packages/expression/`

| ID | File & Section (Lines) | What It Demonstrates | `php-arazzo` Classes, Facades, Policies & Options Used | Classification |
|---|---|---|---|---|
| **EX-13** | `packages/expression/installation.md` — `## Install` (L24) | One-line `php -r` autoload smoke test checking `Expression` class existence. | `Alama\Arazzo\Expression\Expression` | **SDK-only** (install check) |
| **EX-14** | `packages/expression/quickstart.md` — `# Quickstart` (L10–61) | Evaluates `$inputs.userId`, interpolates `'Bearer {$steps.login.outputs.token}'`, and runs JSON Pointer + RFC 9535 JSONPath against in-memory arrays and a constructed `WorkflowContext`. | `Expression::make()`, `EvaluationContext`, `WorkflowContext`, `SpecExpression`, `evaluate()`, `interpolate()`, `jsonPointer()`, `jsonPath()` | **SDK-only** (library evaluation API) |
| **EX-15** | `packages/expression/examples.md` — `## Example 1: JSON Pointer & JSONPath Extraction` (L10–42) | Runs RFC 6901 JSON Pointer and RFC 9535 JSONPath filter expressions against a PHP array. | `Expression::make()`, `jsonPointer()`, `jsonPath()` | **SDK-only** (standalone selector library API) |
| **EX-16** | `packages/expression/examples.md` — `## Example 2: XPath Evaluation on XML / SOAP Payloads` (L46–80) | Evaluates namespaced XPath 1.0 (`xpath-10`) against an inline XML SOAP envelope string. | `Expression::make()`, `xpath()` | **SDK-only** (standalone XPath library API) |
| **EX-17** | `packages/expression/examples.md` — `## Example 3: Evaluating Workflow Expressions & Catching Syntax Errors` (L86–122) | Evaluates runtime expressions & template interpolation against a `WorkflowContext`, catching `ExpressionSyntaxException`. | `Expression::make()`, `EvaluationContext`, `WorkflowContext`, `SpecExpression`, `ExpressionSyntaxException`, `evaluate()`, `interpolate()` | **SDK-only** (library evaluation API) |
| **EX-18** | `packages/expression/usage.md` — `## Resolving Arbitrary Values (resolveValue)` (L14–42) | Resolves bare expressions, embedded templates, and literal strings via `resolveValue()` against `EvaluationContext`. | `Expression::make()`, `EvaluationContext`, `WorkflowContext`, `resolveValue()` | **SDK-only** (runtime engine API) |
| **EX-19** | `packages/expression/usage.md` — `## Parsing & Static Inspection` (L48–81) | Checks expression syntax (`test()`, `parseExpression()`), extracts embedded expressions (`extract()`), parses versioned templates (`parseEmbedded(..., SpecVersion::V1_1)`), and inspects references (`expressionReferences()`). | `Expression::make()`, `SpecVersion::V1_1`, `test()`, `parseExpression()`, `extract()`, `parseEmbedded()`, `expressionReferences()` | **SDK-only** (static parser API; document-level expression checks already run inside `arazzo validate`) |
| **EX-20** | `packages/expression/usage.md` — `## Selectors (jsonPointer, jsonPath, xpath, evaluateSelector)` (L91–123) | Evaluates JSON Pointer, JSONPath, XPath, and queries `supportedSelectorVersions(ExpressionType::XPath)`. | `Expression::make()`, `ExpressionType::XPath`, `jsonPointer()`, `jsonPath()`, `xpath()`, `supportedSelectorVersions()` | **SDK-only** (selector library API) |
| **EX-21** | `packages/expression/usage.md` — `## Evaluating Success Criteria` (L133–181) | Loads a YAML workflow, builds a synthetic `WorkflowContext` with mock step response state, and evaluates a step's `successCriteria`. | `Document::make()->loadFromYaml()`, `WorkflowContext`, `Expression::make()`, `evaluateCriteria()`, `CriteriaEvaluationResult::criteriaMet()` | **SDK-only** (unit-level criteria evaluation against synthetic state) |

*(Note: `packages/expression/usage.md#extending-with-custom-plugins` also lists `withSelectorPlugin()`, `withExpressionPlugin()`, and `withCriterionPlugin()` in prose — all SDK-only.)*

### 3.4 `packages/runner/`

| ID | File & Section (Lines) | What It Demonstrates | `php-arazzo` Classes, Facades, Policies & Options Used | Classification |
|---|---|---|---|---|
| **EX-22** | `packages/runner/installation.md` — `## Option 2: Standalone Runner + Explicit Protocols` (L41) | One-line `php -r` autoload smoke test checking `Runner` class existence. | `Alama\Arazzo\Runner\Runner` | **SDK-only** (install check) |
| **EX-23** | `packages/runner/quickstart.md` — `## Zero-Config Execution (arazzo-core)` (L27–57) | Executes `loginFlow` via `Arazzo::make()->runner()`, printing status, `stepsSpent`, JSON-encoded outputs on success, or `failedStep()->stepId` + `errorMessage()` on failure. | `Arazzo::make()`, `document()->load()`, `runner()->run()`, `WorkflowExecutionResult` (`$status`, `$stepsSpent`, `isSucceeded()`, `$outputs`, `failedStep()`), `StepExecutionResult::errorMessage()` | **Operational** |
| **EX-24** | `packages/runner/quickstart.md` — `## Standalone Runner Wiring (arazzo-runner + arazzo-protocol-http)` (L67–98) | Manually wires `Runner::make()->withExecutor($http->executor())` without `arazzo-core`. | `Document::make()`, `HttpProtocol::make()`, `Runner::make()->withExecutor()`, `run()`, Guzzle `Client`, `HttpFactory` | **SDK-only** (manual DI composition without `arazzo-core`) |
| **EX-25** | `packages/runner/usage.md` — `## Running a Single Step (runStep) & Preflight Checks` (L12–52) | (1) Runs standalone `Runner::preflight()` without side effects; (2) runs a single step with transitive dependencies (`runStep()`); (3) runs an isolated step skipping dependencies (`ExecutionPolicy::default()->withNoDeps(true)`). | `Arazzo::make()`, `document()->load()`, `runner()`, `Runner::preflight()`, `Runner::runStep()`, `ExecutionPolicy::default()->withNoDeps(true)`, `WorkflowExecutionResult::targetStepResult()` | **Operational** |
| **EX-26** | `packages/runner/usage.md` — `## Execution Budgets, Credentials & SourcePolicy` (L62–106) | Configures per-source `SourcePolicy` (`server`, `Credential::bearer()`, `header`, `timeoutSeconds`, `strictValidation`), `ExecutionPolicy` budgets (`maxSteps`, `maxWorkflowDepth`, `executionTimeout`, `preflight`), and `RetryPolicy` (`maxAttempts`, `backoffMultiplier`), then executes `loginFlow`. Also lists `Credential::apiKey()`, `basic()`, `oauth2()`. | `Arazzo::make()`, `SourcePolicy` (`withServer`, `withCredential`, `withHeader`, `withTimeoutSeconds`, `withStrictValidation`), `Credential` (`bearer`, `apiKey`, `basic`, `oauth2`), `ExecutionPolicy` (`withMaxSteps`, `withMaxWorkflowDepth`, `withExecutionTimeout`, `withPreflight`, `withRetryPolicy`, `withSourcePolicy`), `RetryPolicy` (`withMaxAttempts`, `withBackoffMultiplier`), `Runner::withPolicy()->run()` | **Operational** |
| **EX-27** | `packages/runner/usage.md` — `## Durable & Correlated Execution (AsyncRunner)` (L122–149) | Starts a durable queued execution (`AsyncRunner::start()`) and resumes suspended correlation steps (`resumeCorrelation()`), referencing custom `ExecutionStoreInterface`, `DefinitionStoreInterface`, `QueueDriverInterface`, `LockManagerInterface`. | `Arazzo::make()->asyncRunner()`, `AsyncRunner::start()`, `resumeCorrelation()`, `withStore()`, `withDefinitions()`, `withQueueDriver()`, `withLockManager()` | **SDK-only** (durable queue workers & async webhook correlation) |
| **EX-28** | `packages/runner/execution-examples.md` — `## Example 1: Complete Workflow Execution with Arazzo::make()` (L10–42) | Runs `loginFlow` with inputs, prints workflow ID, status, executed step IDs, and specific output `userEmail`, distinguishing `PreflightFailureException` and `RunnerException`. | `Arazzo::make()`, `document()->load()`, `runner()->run()`, `WorkflowExecutionResult` (`$workflowId`, `$status`, `executedStepIds()`, `hasOutput()`, `output()`), `PreflightFailureException`, `RunnerException` | **Operational** |
| **EX-29** | `packages/runner/execution-examples.md` — `## Example 2: Custom Transport, Credentials & Error Recovery` (L46–94) | Configures a 10s HTTP client timeout (`TransportContext`), `ExecutionPolicy::withMaxSteps(50)`, `SourcePolicy` with `Credential::apiKey()` and `Accept: application/json` header, runs `place-order`, and prints failed step ID + error message. | `Arazzo::make()->withTransport()`, `TransportContext::fromPsrClient()`, `ExecutionPolicy::default()->withMaxSteps()->withSourcePolicy()`, `SourcePolicy::default()->withCredential()->withHeader()`, `Credential::apiKey()`, `Runner::withPolicy()->run()`, `isFailed()`, `failedStep()`, `errorMessage()`, `UnknownWorkflowException`, `StepBudgetExceededException` | **Operational** |
| **EX-30** | `packages/runner/execution-examples.md` — `## Example 3: Mocking HTTP in Tests with HttpProtocol::make()` (L100–136) | Uses Guzzle `MockHandler` + `HandlerStack` with `HttpProtocol::make()` and `Runner::make()->withExecutor()` for deterministic offline unit tests. | `Document::make()`, `HttpProtocol::make()`, `Runner::make()->withExecutor()`, Guzzle `MockHandler`, `HandlerStack`, `Response` | **SDK-only** (automated test mocking) |
| **EX-31** | `packages/runner/protocol-setup.md` — `## Explicit Composition (ArazzoFactory)` (L33–67) | Manually constructs `ArazzoFactory` with `TransportContext`, `ObservabilityContext`, and explicit `[HttpProtocolExtension, SoapProtocolExtension, RpcProtocolExtension]`. | `ArazzoFactory`, `TransportContext::fromPsrClient()`, `ObservabilityContext::make()`, `HttpProtocolExtension`, `SoapProtocolExtension`, `RpcProtocolExtension` | **SDK-only** (manual composition root wiring; CLI already auto-discovers plugins via `Arazzo::make()`) |
| **EX-32** | `packages/runner/protocol-setup.md` — `## HTTP Policy: Rate Limiting, Idempotency & Strict Schema Validation` (L73–104) | Configures `HttpPolicy` with `strictValidation(true)`, `IdempotencyPolicy::enabled('Idempotency-Key')`, and `RateLimitPolicy` (`requestsPerSecond`, `burst`, `maxConcurrent`, `scope: Host`) via `Arazzo::withProtocolPolicy()`. | `Arazzo::make()->withProtocolPolicy()`, `HttpPolicy::default()->withStrictValidation()->withIdempotency()->withRateLimit()`, `IdempotencyPolicy::enabled()`, `RateLimitPolicy` (`withRateLimit`, `withMaxConcurrent`, `withScope`), `RateLimitScope::Host` | **Operational** |
| **EX-33** | `packages/runner/step-lifecycle.md` — `## Inspecting Step Results in PHP` (L69–94) | Runs `checkout` and iterates `$result->stepResults` to print per-step `SUCCEEDED`/`FAILED` verdicts plus `$stepResult->errorMessage()` for each failed step. | `Arazzo::make()`, `document()->load()`, `runner()->run()`, `WorkflowExecutionResult::$stepResults`, `StepExecutionResult::isSucceeded()`, `hasError()`, `errorMessage()` | **Operational** |

*(Note: `packages/runner/usage.md#psr-14-lifecycle-events--observability` also mentions `ObservabilityContext`, PSR-14 `EventDispatcherInterface`, PSR-3 `LoggerInterface`, PSR-20 `ClockInterface`, and OpenTelemetry `TracerInterface` in prose — programmatic listeners/clocks are SDK-only, while CLI log verbosity / OTEL tracing / JSON event stream are optional CLI observability enhancements.)*

### 3.5 `packages/sources/`

| ID | File & Section (Lines) | What It Demonstrates | `php-arazzo` Classes, Facades, Policies & Options Used | Classification |
|---|---|---|---|---|
| **EX-34** | `packages/sources/installation.md` — `## Install` (L25) | One-line `php -r` autoload smoke test checking `Sources` class existence. | `Alama\Arazzo\Sources\Sources` | **SDK-only** (install check) |
| **EX-35** | `packages/sources/quickstart.md` — `# Quickstart` (L14–54) | Resolves a `SourceDescription` into a `SourceDocument` (printing canonical URI), then normalizes all `sourceDescriptions` in `workflow.arazzo.yaml` and prints `reference: METHOD /path` for every operation. | `Sources::make()->withHttpClient()`, `SourceDescription`, `SourceType::Openapi`, `resolve()`, `Document::make()->load()`, `normalizeSources()`, `ResolvedOperation`, `NormalizedOpenApiOperation` | **Operational** |
| **EX-36** | `packages/sources/usage.md` — `## Indexing KnownOperations for Semantic Validation` (L29–61) | Loads `workflow.arazzo.yaml`, builds `knownOperations($document, __DIR__)` with HTTP client support, validates operation references, and prints errors. | `Document::make()`, `Sources::make()->withHttpClient()`, `knownOperations()`, `validate($document, $knownOperations)` | **Operational** |
| **EX-37** | `packages/sources/usage.md` — `## Inspecting Source Health (inspectSources)` (L67–91) | Runs `Sources::inspectSources($document, __DIR__)` to check reachability, parseability, and declared `type` across all sources, passing both `knownOperations` and `resolutions` to `Document::validate()`. | `Document::make()`, `Sources::make()->inspectSources()`, `SourceInspectionResult` (`$knownOperations`, `$resolutions`), `Document::validate()` | **Operational** |
| **EX-38** | `packages/sources/usage.md` — `## Hardening Fetches with FetchPolicy` (L101–126) | Configures `FetchPolicy` (`connectTimeout`, `timeout`, `maxBytes`, `allowedSchemes: ['https', 'file']`, `strictReachability: true`) on `Sources`. | `FetchPolicy::default()->withConnectTimeout()->withTimeout()->withMaxBytes()->withAllowedSchemes()->withStrictReachability()`, `Sources::make()->withPolicy()`, `fetch()` | **Operational** |
| **EX-39** | `packages/sources/usage.md` — `## Pre-registering In-Memory Documents & Custom Normalizers` (L132–164) | Registers an in-memory `SourceDocument` via `Sources::withDocument()` for tests/custom registries. | `SourceDocument`, `SourceType::Openapi`, `Sources::make()->withDocument()` | **SDK-only** (in-memory test fixtures & custom normalizers) |
| **EX-40** | `packages/sources/operation-resolution.md` — `## Inspecting Resolved Operations` (L23–64) | Normalizes all sources in an Arazzo document, filters operations by source (`forSource('petstore')`), prints `[binding] ref => METHOD /path` with path/query parameter names, inspects `resolvedServerUrl` for a specific operation, and checks `KnownOperations::covers()`. | `Document::make()->load()`, `Sources::make()->normalizeSources()`, `ResolvedOperationCollection` (`forSource`, `has`, `get`, `toKnownOperations`), `ResolvedOperation::binding()`, `NormalizedOpenApiOperation` (`$method`, `$path`, `$pathParameters`, `$queryParameters`, `$resolvedServerUrl`), `KnownOperations::covers()` | **Operational** |
| **EX-41** | `packages/sources/http-client-setup.md` — `## Using Guzzle (Included with arazzo-sources)` (L16–45) | Wires a custom Guzzle `Client` (`timeout`, `Accept` header) and `FetchPolicy::withTimeout(10.0)` into `Sources::withHttpClient()`. | `Sources::make()->withHttpClient()->withPolicy()`, `FetchPolicy::default()->withTimeout()`, `fetch()`, Guzzle `Client`, `HttpFactory` | **SDK-only** (PSR-18 Guzzle wiring; `FetchPolicy::withTimeout` overlap tracked under EX-38) |
| **EX-42** | `packages/sources/http-client-setup.md` — `## Using Any PSR-18 Client (Symfony HTTP Client, Buzz, etc.)` (L51–66) | Factory helper passing any PSR-18 `ClientInterface` and PSR-17 `RequestFactoryInterface` to `Sources::withHttpClient()`. | `Sources::make()->withHttpClient()`, `ClientInterface`, `RequestFactoryInterface` | **SDK-only** (PSR-18 DI wiring) |
| **EX-43** | `packages/sources/http-client-setup.md` — `## Offline & Local File Fixtures (file://)` (L72–93) | Restricts `FetchPolicy` to `allowedSchemes: ['file']` (disabling outbound HTTP/HTTPS) and resolves relative paths against a base directory. | `FetchPolicy::default()->withAllowedSchemes(['file'])`, `Sources::make()->withPolicy()`, `fetch($url, $basePath)` | **Operational** |

*(Note: `packages/sources/http-client-setup.md#custom-scheme-fetchers-withfetcher` also mentions `SourceFetcherInterface` + `withFetcher()` in prose — SDK-only.)*

---

## 4. Current `packages/cli/src/` Capability Baseline & Defects Found

### 4.1 Commands Registered in `Application.php`

| Command | Source File | Arguments & Options Currently Implemented |
|---|---|---|
| *(global)* | `Console/Application.php` | `-d, --working-dir=DIR` (calls `chdir()`) plus Symfony Console `-v/-vv/-vvv`, `-q`, `-V`, `-h` |
| `validate` | `Command/ValidateCommand.php` | `<file>`, `-s/--severity=CODE:LEVEL` (repeatable), `--disable-rule=CODE` (repeatable), `--enable-rule=CODE` (repeatable), `--strict`, `--no-strict`, `--conformance`, `-c/--config=PATH` (`arazzo.validate.php` or `arazzo.json`), `--resolve-sources` |
| `run` | `Command/RunCommand.php` + `Run/*` | `<file>`, `-w/--workflow=ID`, `-s/--step=ID`, `--no-deps`, `--parallel`, `-i/--input=JSON\|@file`, `--rate-limit=RPS`, `--rate-burst=N`, `--max-concurrency=N`, `--rate-limit-scope=host\|run`, `--rate-limit-fail-fast` |
| `list-workflows` | `Command/ListWorkflowsCommand.php` | `<file>` (no options) |
| `explain` | `Command/ExplainCommand.php` | `<file>`, `-w/--workflow=ID` |
| `render` | `Command/RenderCommand.php` | `<file>`, `-f/--format=markdown\|mermaid`, `-w/--workflow=ID`, `-o/--output=PATH` |

*(Note: `CliRunner.php` and `ArazzoGenerator.php` exist in `packages/cli/src/` marked `@internal` and are not exposed as console commands in `Application.php`.)*

### 4.2 Config File Support (`ValidateConfigLoader.php`)

- **Only `validate` reads config files.** `run`, `list-workflows`, `explain`, and `render` do not load any configuration file.
- Auto-discovers `arazzo.validate.php` (priority 1) or `arazzo.json` (priority 2) in `dirname($file)`.
- Already anticipates a sectioned `arazzo.json` schema (`ValidateConfigLoader.php:70`: `$section = isset($data['validator']) && is_array($data['validator']) ? $data['validator'] : $data;`), which provides a clean backwards-compatible foundation for adding `decode`, `fetch`, `execution`, `sources`, and `http` sections to `arazzo.json` / `arazzo.php`.

### 4.3 Concrete Defects Uncovered During Primary-Source Audit

1. **`--parallel` is a no-op during execution (`RunExecutor.php:70-86`):** `RunCommand` advertises `--parallel` ("Execute independent steps in parallel"), but `RunExecutor` only passes `(bool) $input->getOption('parallel')` into `RunOutputRenderer::render()` — it never configures `Runner` or `ExecutionPolicy` for parallel execution.
2. **Failed step error messages are hidden (`RunOutputRenderer.php:24-32`):** `RunOutputRenderer` prints only `  ✘ <stepId>` without `$stepResult->errorMessage()`, forcing operators to write a PHP script (`EX-23`, `EX-29`, `EX-33`) to find out why a step failed.
3. **`--rate-burst` is silently ignored without `--rate-limit` (`RunHttpPolicyBuilder.php:63-66`):** `withRateLimit()` is only called when `$rateLimit !== null`, so passing `--rate-burst` alone has no effect and emits no warning/error.
4. **Docs vs code mismatch on `arazzo.json` key (`commands.md:64` vs `ValidateConfigLoader.php:81`):** `packages/cli/commands.md` documents `"severities": { ... }` in `arazzo.json`, whereas `ValidateConfigLoader::buildFromArray()` reads `$data['severity']`.
5. **Silent `catch (Throwable)` around source resolution in `ValidateCommand.php:115,122`:** Errors thrown by `inspectSources()` / `knownOperations()` are silently swallowed ("Degrade gracefully"), making fetch/network misconfigurations invisible unless strict reachability or explicit error reporting is added.

---

## 5. CLI Coverage Gap Matrix (All 23 Operational Examples)

### Tier A — Already Supported by `vendor/bin/arazzo` Today (8 Examples)

| ID | Docs Source | Today's `vendor/bin/arazzo` Equivalent | Minor Ergonomics / Caveats |
|---|---|---|---|
| **EX-01** | `overview.md` — Zero-config Entry Point | `vendor/bin/arazzo run workflow.arazzo.yaml -w loginFlow -i '{"username":"alice","password":"secret"}'` | None for happy path. |
| **EX-05** | `packages/document/ci-integration.md` — Option 2: Standalone PHP Script | `vendor/bin/arazzo validate workflow.arazzo.yaml` (already shown in Option 1) | Errors print to stdout rather than stderr; no `--format=json` / SARIF for CI annotations. |
| **EX-07** | `packages/document/examples.md` — Example 3: Custom Validation Policy | `vendor/bin/arazzo validate --conformance -s step.http_missing_success_criteria:error workflow.arazzo.yaml` | Full parity. |
| **EX-10** | `packages/document/usage.md` — Configuring Validation with `ValidatorPolicy` | `vendor/bin/arazzo validate --strict --conformance -s step.http_missing_success_criteria:warning --disable-rule=doc.unknown_field workflow.arazzo.yaml` (or `arazzo.json` / `arazzo.validate.php`) | Fix `commands.md` `"severities"` → `"severity"` bug. |
| **EX-12** | `packages/document/usage.md` — Validating Against Known Source Operations | `vendor/bin/arazzo validate --resolve-sources workflow.arazzo.yaml` | Uses default `FetchPolicy` only; silent `catch (Throwable)` swallows unexpected fetch failures. |
| **EX-28** | `packages/runner/execution-examples.md` — Example 1: Complete Workflow Execution | `vendor/bin/arazzo run workflow.arazzo.yaml -w loginFlow -i '{"username":"alice","password":"secret"}'` | Human-only output (no `--format=json` for `jq` extraction of `outputs.userEmail`). |
| **EX-36** | `packages/sources/usage.md` — Indexing `KnownOperations` for Semantic Validation | `vendor/bin/arazzo validate --resolve-sources workflow.arazzo.yaml` | Same `FetchPolicy` caveat as EX-12. |
| **EX-37** | `packages/sources/usage.md` — Inspecting Source Health (`inspectSources`) | `vendor/bin/arazzo validate --resolve-sources workflow.arazzo.yaml` | `ValidateCommand` executes the exact `inspectSources()` path, though it doesn't print per-source summary/coverage metrics. |

### Tier B — Partially Supported (8 Examples)

| ID | Docs Source | What Works Today | What Is Missing (Concrete CLI Flag / Config / Command Needed) |
|---|---|---|---|
| **EX-04** | `packages/document/quickstart.md` — Quickstart | `arazzo validate <file>` validates and prints errors; `arazzo list-workflows <file>` counts workflows. | 1. **Stdin (`-`)** support on `validate` / `list-workflows` for piped YAML/JSON.<br/>2. Print document metadata (`info.title`, `arazzo` version, workflow count) in `list-workflows` or a `--format=json` output mode. |
| **EX-06** | `packages/document/examples.md` — Example 2: Parse, Validate & Inspect | `arazzo validate <file>` + `arazzo list-workflows <file>` cover validation and step listing separately. | 1. Add `-w, --workflow=ID` filter to `list-workflows`.<br/>2. Print document header (`info.title`, `arazzo` version) and optional `--format=json` on `list-workflows`. |
| **EX-08** | `packages/document/usage.md` — Loading Documents | `arazzo list-workflows <file>` loads `.yaml`, `.yml`, and `.json` files from disk and lists workflows/steps. | 1. Support reading YAML/JSON from **stdin (`-`)** (with optional `--input-format=yaml\|json`).<br/>2. Structured `--format=json` output. |
| **EX-23** | `packages/runner/quickstart.md` — Zero-Config Execution | `arazzo run <file> -w loginFlow -i '...'` executes and prints status + outputs. | 1. Render **`$stepResult->errorMessage()`** (and HTTP status / error code) in `RunOutputRenderer` on failed steps.<br/>2. Print `$result->stepsSpent` (and optionally duration) and add `--format=json` for machine-readable results. |
| **EX-25** | `packages/runner/usage.md` — Running a Single Step & Preflight Checks | `arazzo run -w loginFlow -s fetchProfile -i '...'` and `--no-deps` cover `runStep()` both with and without deps. | **Standalone preflight without execution (`Runner::preflight()`):** add `arazzo run --dry-run` (or `--preflight-only`) and/or a dedicated `arazzo preflight <file> [-w ID] [-s ID] [-i JSON]` command that runs document + input + step dependency checks with zero network side effects. |
| **EX-32** | `packages/runner/protocol-setup.md` — HTTP Policy | `RunHttpPolicyBuilder` supports `RateLimitPolicy` (`--rate-limit`, `--rate-burst`, `--max-concurrency`, `--rate-limit-scope`, `--rate-limit-fail-fast`). | 1. **`HttpPolicy::$strictValidation`:** `--strict-http-validation` / `--no-strict-http-validation` and `http.strictValidation` config.<br/>2. **`IdempotencyPolicy`:** `--idempotency` and `--idempotency-header=NAME` and `http.idempotency` config.<br/>3. **`OutboundSafetyPolicy`:** `http.safety` config (`redirects`, `network` SSRF allow/deny/blockPrivate, `transfer` maxResponseBytes/connectTimeout).<br/>4. Per-source `http.sourceOverrides.<sourceName>` config.<br/>5. Fix `--rate-burst` silently ignored without `--rate-limit`. |
| **EX-33** | `packages/runner/step-lifecycle.md` — Inspecting Step Results | `arazzo run` prints per-step `✔`/`✘` ticks. | Print **`$stepResult->errorMessage()`** under failed steps in `RunOutputRenderer`, plus verbose (`-v`) step details (status code, retry count, extracted outputs) and `--format=json`. |
| **EX-43** | `packages/sources/http-client-setup.md` — Offline & Local File Fixtures (`file://`) | `validate` (without `--resolve-sources`) already restricts to `file://`; global `-d/--working-dir` sets base path. | 1. Add **`--offline`** (or `--fetch-allowed-schemes=file`) on both `validate` and `run` (currently `run` always allows `http`/`https`/`file` with no way to enforce offline-only source resolution).<br/>2. Config key `fetch.allowedSchemes`. |

### Tier C — Currently Impossible Without a PHP Script (7 Examples)

| ID | Docs Source | Why It Is Impossible Today | Exact CLI Flag(s), Config Section, or Command Needed |
|---|---|---|---|
| **EX-09** | `packages/document/usage.md` — Hardening Decoding (`DecodePolicy` & `YamlPolicy`) | `DocumentLoader` and `ValidateCommand` always use `DecodePolicy::default()` and `YamlPolicy::default()`. | **Config section `decode`** in `arazzo.json`/`arazzo.php` (`maxBytes`, `maxDepth`, `maxNodes`, `yaml.maxAliases`, `yaml.allowCustomTags`, `yaml.allowObjectDeserialization`) + optional CLI flags (`--max-bytes`, `--max-depth`, `--max-nodes`, `--yaml-max-aliases`) applied across all commands that load documents. |
| **EX-11** | `packages/document/usage.md` — Validating Workflow Runtime Inputs | `validateInputs()` only runs inside `arazzo run` right before dispatching live requests; no dry-run or input-validation-only mode exists. | **`arazzo validate --workflow=ID --input=JSON\|@file`** (or **`arazzo preflight`** / **`arazzo run --dry-run`**) calling `Document::validateInputs()` and exiting `0`/`1` with structured schema violation output and zero network traffic. |
| **EX-26** | `packages/runner/usage.md` — Execution Budgets, Credentials & `SourcePolicy` | `RunCommand` / `RunExecutor` has **zero** support for `SourcePolicy`, `Credential`, `ExecutionPolicy` budgets, `RetryPolicy`, or any config file (`-c/--config`). | 1. **Unified config (`-c, --config=arazzo.json\|arazzo.php`)** supporting sections:<br/>   - `sources.<name>`: `server`, `serverVariables`, `headers`, `timeoutSeconds`, `strictValidation`, `credentials.<scheme>` (`type`: `apiKey\|bearer\|basic\|oauth2`, supporting `${ENV_VAR}` interpolation so secrets never need to be hardcoded)<br/>   - `execution`: `maxSteps`, `maxWorkflowDepth`, `executionTimeout`, `preflight`, `retry.maxAttempts`, `retry.backoffMultiplier`<br/>2. **High-frequency CLI flags on `run`:**<br/>   - `--config=PATH` / `-c`<br/>   - `--source-server=SOURCE=URL` (repeatable)<br/>   - `--source-header=SOURCE:Name=Value` (repeatable)<br/>   - `--credential=SOURCE.SCHEME=TYPE:VALUE_OR_ENV` (or `--env-file=.env` + config)<br/>   - `--max-steps=N`, `--max-workflow-depth=N`, `--execution-timeout=SECONDS`, `--no-preflight`<br/>   - `--retry-max-attempts=N`, `--retry-backoff-multiplier=FLOAT` |
| **EX-29** | `packages/runner/execution-examples.md` — Example 2: Custom Transport, Credentials & Error Recovery | Combines `TransportContext` timeout, `ExecutionPolicy::withMaxSteps()`, `SourcePolicy` (`Credential::apiKey()`, custom `Accept` header), and failed-step error inspection — all missing from `run`. | Covered by `EX-26` config/flags (`sources.<name>.credentials`, `sources.<name>.headers`, `sources.<name>.timeoutSeconds`, `execution.maxSteps`), plus global `--http-timeout=SECONDS` (or `http.safety.transfer.connectTimeout`) and failed-step error rendering (`EX-23`/`EX-33`). |
| **EX-35** | `packages/sources/quickstart.md` — Quickstart: Resolve & Normalize Sources | No command exists to resolve `sourceDescriptions` or list normalized operations from an Arazzo document. | New command **`arazzo sources <file>`** (or `arazzo inspect-sources <file>` / `arazzo list-operations <file>`) showing each `sourceDescription` (name, type, canonical URI, reachability status) and normalized operations (`ref`, protocol binding, `METHOD /path`), with `--format=table\|json` and `--offline` / `FetchPolicy` support. |
| **EX-38** | `packages/sources/usage.md` — Hardening Fetches with `FetchPolicy` | `FetchPolicy` is hardcoded (`['file']` offline or default online in `ValidateCommand`; default in `RunCommand`) with no user knobs. | **Config section `fetch`** (`connectTimeout`, `timeout`, `maxBytes`, `allowedSchemes`, `strictReachability`) + CLI flags on `validate`, `run`, and `sources` (`--fetch-timeout=S`, `--fetch-connect-timeout=S`, `--fetch-max-bytes=N`, `--fetch-allowed-schemes=LIST`, `--strict-reachability`). Also remove silent `catch (Throwable)` in `ValidateCommand` when strict reachability is requested. |
| **EX-40** | `packages/sources/operation-resolution.md` — Inspecting Resolved Operations | No CLI command can inspect `ResolvedOperationCollection`, filter by source, show path/query/header/cookie parameters, or print `resolvedServerUrl`. | New command **`arazzo list-operations <file>`** (or subcommand **`arazzo sources operations <file>`**) with `--source=NAME`, `--operation=REF`, `--show-params`, and `--format=table\|json`, printing binding, `METHOD /path`, `resolvedServerUrl`, parameter names, and `KnownOperations` source coverage. |

---

## 6. Policy & Configuration Surface Matrix (All 12 Policies / Value Objects)

| Policy / Value Object | Package | Referenced in Docs? | Current CLI Coverage | Target `arazzo.json` / `arazzo.php` Section | Recommended CLI Flags |
|---|---|---|---|---|---|
| **`ValidatorPolicy`** | `arazzo-contracts` | Yes (EX-07, EX-10) | **Full** (`validate` flags + `arazzo.validate.php` / `arazzo.json`) | `validator` *(existing)* | Already complete (`--strict`, `--no-strict`, `--conformance`, `-s/--severity`, `--disable-rule`, `--enable-rule`, `-c/--config`) |
| **`RateLimitPolicy`** | `arazzo-protocol-http` | Yes (EX-32) | **Full** *(1 bug: `--rate-burst` ignored without `--rate-limit`)* | `http.rateLimit` | Already on `run` (`--rate-limit`, `--rate-burst`, `--max-concurrency`, `--rate-limit-scope`, `--rate-limit-fail-fast`) |
| **`ExecutionPolicy`** | `arazzo-runner` | Yes (EX-25, EX-26, EX-29) | **Minimal** (`--no-deps` only, only with `--step`) | `execution` (`maxSteps`, `maxWorkflowDepth`, `executionTimeout`, `preflight`, `noDeps`) | `--max-steps`, `--max-workflow-depth`, `--execution-timeout`, `--no-preflight`, `--dry-run` (plus existing `--no-deps`) |
| **`SourcePolicy`** | `arazzo-contracts` | Yes (EX-26, EX-29) | **None (0%)** | `sources.<name>` (`server`, `serverVariables`, `headers`, `timeoutSeconds`, `strictValidation`, `credentials`, `extensions`) | `--source-server=SRC=URL`, `--source-header=SRC:K=V`, `--source-timeout=SRC=S` (config-primary for complex multi-source maps) |
| **`Credential`** | `arazzo-contracts` | Yes (EX-26, EX-29) | **None (0%)** | `sources.<name>.credentials.<scheme>` (`type`: `apiKey\|bearer\|basic\|oauth2`, `${ENV_VAR}` expansion) | `--env-file=PATH` + env-backed config; optional `--credential=SRC.SCHEME=bearer:$ENV_VAR` (never echo secrets; rely on `Credential::__debugInfo()` redaction) |
| **`RetryPolicy`** | `arazzo-engine` | Yes (EX-26) | **None (0%)** | `execution.retry` (`maxAttempts`, `backoffMultiplier`) | `--retry-max-attempts=N`, `--retry-backoff-multiplier=F` |
| **`HttpPolicy`** | `arazzo-protocol-http` | Yes (EX-32) | **Partial** (`rateLimit` only) | `http` (`strictValidation`, `idempotency`, `rateLimit`, `safety`, `sourceOverrides`) | `--strict-http-validation` / `--no-strict-http-validation` (plus sub-policy flags) |
| **`IdempotencyPolicy`** | `arazzo-protocol-http` | Yes (EX-32) | **None (0%)** | `http.idempotency` (`enabled`, `headerName`) | `--idempotency`, `--idempotency-header=NAME` |
| **`OutboundSafetyPolicy`** (`RedirectPolicy`, `NetworkPolicy`, `TransferPolicy`) | `arazzo-protocol-http` | Not yet in docs *(exists in codebase)* | **None (0%)** | `http.safety` (`redirects.maxRedirects`, `redirects.allowDowngrade`, `network.allowedSchemes`, `network.allowedHosts`, `network.deniedHosts`, `network.blockLinkLocal`, `network.blockPrivateNetworks`, `transfer.maxResponseBytes`, `transfer.connectTimeout`) | Config-primary (with optional `--block-private-networks`, `--max-redirects=N`, `--max-response-bytes=N`, `--connect-timeout=S`) |
| **`DecodePolicy`** | `arazzo-document` | Yes (EX-09) | **None (0%)** | `decode` (`maxBytes`, `maxDepth`, `maxNodes`) | `--decode-max-bytes=N`, `--decode-max-depth=N`, `--decode-max-nodes=N` |
| **`YamlPolicy`** | `arazzo-document` | Yes (EX-09) | **None (0%)** | `decode.yaml` (`maxAliases`, `allowCustomTags`, `allowObjectDeserialization`) | Config-primary (`decode.yaml.*`) + optional `--yaml-max-aliases=N` |
| **`FetchPolicy`** | `arazzo-sources` | Yes (EX-38, EX-41, EX-43) | **Hardcoded only** (`['file']` offline in `validate`) | `fetch` (`connectTimeout`, `timeout`, `maxBytes`, `allowedSchemes`, `strictReachability`) | `--offline`, `--fetch-timeout=S`, `--fetch-connect-timeout=S`, `--fetch-max-bytes=N`, `--fetch-allowed-schemes=LIST`, `--strict-reachability` |

---

## 7. Prioritized Recommendations for Epic #585

### P0 — Unblocks Real-World Production Workflows & Fixes Broken CLI Contracts
1. **Unified Project Config Loader (`arazzo.json` / `arazzo.php` + `-c/--config` across commands):** Generalize `ValidateConfigLoader` into a root config loader supporting sections `validator`, `decode`, `fetch`, `execution`, `sources`, and `http` (with `${ENV_VAR}` secret substitution and optional `--env-file`), preserving 100% backwards compatibility with existing `arazzo.validate.php` and `arazzo.json`.
2. **Wire `SourcePolicy` + `Credential` + `ExecutionPolicy` + `RetryPolicy` into `RunCommand` / `RunExecutor`:** Enables authenticated workflows, staging/prod server overrides, custom headers, timeouts, step/depth/time budgets, and retry ceilings without PHP scripts (closes `EX-26`, `EX-29`).
3. **Fix Existing Defects & Failure Diagnostics:**
   - Render `$stepResult->errorMessage()` (and status/code when present) in `RunOutputRenderer` (closes `EX-23`, `EX-29`, `EX-33`).
   - Either wire `--parallel` to real parallel step execution or remove/error clearly instead of silently running sequentially.
   - Fix `RunHttpPolicyBuilder` so `--rate-burst` without `--rate-limit` is validated/applied properly.
   - Align `commands.md` with `ValidateConfigLoader` (`severity` vs `severities`).

### P1 — Completes Operational Parity Across Document, Runner & Sources
4. **Preflight / Dry-Run & Standalone Input Validation:** Add `arazzo run --dry-run` (or `arazzo preflight <file> [-w ID] [-s ID] [-i JSON]`) and/or `arazzo validate --workflow=ID --input=JSON` so operators can verify inputs and step dependencies with zero HTTP side effects (closes `EX-11`, `EX-25`).
5. **Expand `RunHttpPolicyBuilder` to Full `HttpPolicy`:** Add `strictValidation`, `IdempotencyPolicy`, `OutboundSafetyPolicy` (`redirects`, `network` SSRF guards, `transfer`), and per-source overrides (closes `EX-32` and exposes `OutboundSafetyPolicy`).
6. **Wire `DecodePolicy` / `YamlPolicy` & `FetchPolicy`:** Apply `decode` config/flags in `DocumentLoader`/`ValidateCommand` and `fetch` config/flags (`--offline`, timeouts, `maxBytes`, `allowedSchemes`, `--strict-reachability`) across `validate`, `run`, and `sources` (closes `EX-09`, `EX-38`, `EX-43`).
7. **Add Source & Operation Inspection Command (`sources` / `list-operations`):** Expose `Sources::inspectSources()` and `Sources::normalizeSources()` with `--source=NAME`, `--operation=REF`, and `--format=table|json` (closes `EX-35`, `EX-40`).

### P2 — Scripting & CI Polish
8. **Machine-Readable Output (`--format=json`) & Stdin (`-`):** Add `--format=json` across `validate`, `run`, `list-workflows`, `explain`, and `sources`, add `-w/--workflow` filtering + document metadata header to `list-workflows`, and allow `-` (stdin) for piped documents (closes `EX-04`, `EX-06`, `EX-08`, and improves `EX-05`, `EX-28`).

---

## 8. Candidate `php-arazzo-docs` Pages for CLI Tabs / Examples

Once the upgraded CLI ships (and for Tier-A pages, even immediately), the following `php-arazzo-docs` pages should gain **CLI / PHP** tabbed examples (using Docusaurus `<Tabs>`):

### Wave 1 — Ready Immediately (Backed by Existing `vendor/bin/arazzo`)

| Priority | Docs Page (`website/docs/...`) | Sections Ready for CLI Tabs Today |
|---|---|---|
| 1 | `overview.md` | `## Zero-config Entry Point (arazzo-core)` — add a `CLI` tab next to `PHP` showing `vendor/bin/arazzo run` (`EX-01`). |
| 2 | `packages/document/examples.md` | `## Example 3: Custom Validation Policy` (`EX-07`) — add `arazzo validate --conformance -s ...` tab. |
| 3 | `packages/document/usage.md` | `## Configuring Validation with ValidatorPolicy` (`EX-10`) and `## Validating Against Known Source Operations` (`EX-12`) — add `arazzo validate` tabs. |
| 4 | `packages/runner/execution-examples.md` | `## Example 1: Complete Workflow Execution` (`EX-28`) — add `arazzo run` tab. |
| 5 | `packages/sources/usage.md` | `## Indexing KnownOperations` (`EX-36`) and `## Inspecting Source Health` (`EX-37`) — add `arazzo validate --resolve-sources` tabs. |
| 6 | `packages/cli/commands.md` | Fix `"severities"` → `"severity"` in `arazzo.json` snippet (L64). |

### Wave 2 — Add After Epic #585 Ships New CLI Capabilities

| Priority | Docs Page (`website/docs/...`) | Target Sections & Prerequisite CLI Capability |
|---|---|---|
| 1 | `packages/runner/usage.md` | `## Execution Budgets, Credentials & SourcePolicy` (`EX-26`) and `## Running a Single Step & Preflight Checks` (`EX-25`) — once `arazzo.json` `sources`/`execution`/`retry` config, credentials, and `--dry-run`/`preflight` ship. |
| 2 | `packages/runner/quickstart.md` | `## Zero-Config Execution` (`EX-23`) — once `RunOutputRenderer` shows failed-step error messages, `stepsSpent`, and `--format=json`. |
| 3 | `packages/runner/execution-examples.md` | `## Example 2: Custom Transport, Credentials & Error Recovery` (`EX-29`) — once `SourcePolicy`/`Credential`/`max-steps`/error messages ship. |
| 4 | `packages/runner/protocol-setup.md` | `## HTTP Policy: Rate Limiting, Idempotency & Strict Schema Validation` (`EX-32`) — once `--idempotency`, `--strict-http-validation`, and `http` config (including `OutboundSafetyPolicy`) ship. |
| 5 | `packages/runner/step-lifecycle.md` | `## Inspecting Step Results in PHP` (`EX-33`) — once `RunOutputRenderer` renders per-step error messages and `--format=json`. |
| 6 | `packages/document/usage.md` | `## Hardening Decoding` (`EX-09`), `## Validating Workflow Runtime Inputs` (`EX-11`), and `## Loading Documents` (`EX-08`) — once `decode` config/flags, input preflight validation, and stdin (`-`) ship. |
| 7 | `packages/document/quickstart.md` & `examples.md` | Quickstart (`EX-04`) and Example 2 (`EX-06`) — once `list-workflows -w` + metadata header + `--format=json` ship. |
| 8 | `packages/sources/quickstart.md`, `operation-resolution.md`, `usage.md`, `http-client-setup.md` | Source resolution (`EX-35`), operation inspection (`EX-40`), `FetchPolicy` hardening (`EX-38`), and offline mode (`EX-43`) — once `arazzo sources` / `list-operations` and `fetch` config/`--offline` flags ship. |
| 9 | `packages/cli/commands.md` & `quickstart.md` | Document the unified `arazzo.json` / `arazzo.php` config schema, secret env interpolation, new commands (`preflight`, `sources` / `list-operations`), new flags, and `--format=json`. |

### Pages That Should Remain SDK-Only (No CLI Tabs Needed)

- All `packages/expression/*` pages (`quickstart.md`, `usage.md`, `examples.md`, `expression-syntax.md`, `openapi-interop.md`, `installation.md`) — library evaluation APIs (document-level expression validation is already noted via `arazzo validate`).
- `packages/runner/usage.md#durable--correlated-execution-asyncrunner` (`EX-27`), `packages/runner/execution-examples.md#example-3-mocking-http-in-tests` (`EX-30`), `packages/runner/protocol-setup.md#explicit-composition-arazzofactory` (`EX-31`), `packages/runner/quickstart.md#standalone-runner-wiring` (`EX-24`).
- `packages/sources/usage.md#pre-registering-in-memory-documents--custom-normalizers` (`EX-39`), `packages/sources/http-client-setup.md` PSR-18 client wiring (`EX-41`, `EX-42`).
- `packages/cli/commands.md#programmatic-usage` (`EX-02`).
