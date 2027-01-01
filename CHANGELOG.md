# Changelog

All notable changes to the `php-arazzo/*` monorepo packages will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and all packages in this monorepo follow [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## Packages

This monorepo publishes 13 framework-agnostic PHP 8.4+ packages:

- [`php-arazzo/arazzo-contracts`](packages/contracts) — shared contracts, DTOs, port interfaces, plugin attributes, and parsed specification model
- [`php-arazzo/arazzo-document`](packages/document) — JSON/YAML loading, JSON Schema 2020-12 input validation, and plugin-extensible specification validation
- [`php-arazzo/arazzo-expression`](packages/expression) — unified runtime expression and criteria evaluation (RFC 9535 JSONPath, XPath, JSON Pointer, interpolation, payload replacement)
- [`php-arazzo/arazzo-sources`](packages/sources) — external source fetching, SSRF/scheme policies, and OpenAPI/WSDL/Protobuf/Arazzo normalization
- [`php-arazzo/arazzo-engine`](packages/engine) — workflow step state machine, execution pipeline, retry policies, locks, state stores, and OpenTelemetry adapter
- [`php-arazzo/arazzo-runner`](packages/runner) — synchronous (`Runner`) and durable queue-driven (`AsyncRunner`) workflow execution, preflight validation, and PSR-14 lifecycle events
- [`php-arazzo/arazzo-protocol-asyncapi`](packages/protocol-asyncapi) — multi-transport AsyncAPI execution domain (`AsyncApiProtocol`), dual-mode `send`/`receive`, `AsyncTransportRegistry`, and `AsyncApiPolicy`
- [`php-arazzo/arazzo-protocol-http`](packages/protocol-http) — HTTP/OpenAPI protocol slice (`HttpProtocol`) and `HttpAsyncTransport`
- [`php-arazzo/arazzo-protocol-mqtt`](packages/protocol-mqtt) — zero-vendor pure-PHP MQTT 3.1.1 AsyncAPI transport (`MqttProtocol`, `MqttAsyncTransport`) with SSRF IP pinning and bounded receive timeouts
- [`php-arazzo/arazzo-protocol-soap`](packages/protocol-soap) — WSDL/SOAP protocol slice and XSD response validation
- [`php-arazzo/arazzo-protocol-rpc`](packages/protocol-rpc) — Protobuf/gRPC, gRPC-Web, Twirp, and Connect protocol slice with vendored `.proto` parser
- [`php-arazzo/arazzo-cli`](packages/cli) — standalone Symfony Console CLI (`vendor/bin/arazzo`)
- [`php-arazzo/arazzo-core`](packages/core) — umbrella composition root (`Arazzo`, `ArazzoFactory`, `arazzo()`)

> Laravel integration is maintained separately in [`php-arazzo/laravel-arazzo`](https://github.com/PHP-Arazzo/laravel-arazzo).

## [Unreleased]

### Added
- **11-package `php-arazzo/*` monorepo architecture**: split the framework-agnostic engine into modular packages with `::make()` entry-point facades, `extra.arazzo.plugins` auto-discovery, and `php-arazzo/arazzo-core` as the umbrella composition root.
- **Arazzo 1.0, 1.1, and 1.2 specification support**: full parsing, validation, and execution across `1.0.x`, `1.1.x`, and `1.2.x` documents, including `dependsOn` topological graphs, sub-workflow invocation, actor-in-the-loop interaction targets, and ISO-8601 step timeout durations.
- **Unified expression & criteria engine**: consolidated expression parsing and criteria evaluation into `php-arazzo/arazzo-expression` with native RFC 9535 JSONPath, XPath, JSON Pointer, string interpolation, payload replacement, and JSONPath criterion version validation across steps and actions.
- **Multi-protocol execution slices**: added dedicated vertical slices for HTTP/OpenAPI + AsyncAPI (`php-arazzo/arazzo-protocol-http`), WSDL/SOAP with XSD validation (`php-arazzo/arazzo-protocol-soap`), and Protobuf/gRPC/gRPC-Web/Twirp/Connect (`php-arazzo/arazzo-protocol-rpc`), backed by `php-arazzo/arazzo-sources`.
- **Standalone CLI (`php-arazzo/arazzo-cli`)**: shipped `vendor/bin/arazzo` with `validate`, `run`, `list-workflows`, `explain`, and `render` commands wired to the real multi-protocol execution graph.
- **Community health & upgrade documentation**: added [`SECURITY.md`](SECURITY.md), [`CONTRIBUTING.md`](CONTRIBUTING.md), [`CODE_OF_CONDUCT.md`](CODE_OF_CONDUCT.md), and updated [`packages/core/UPGRADING.md`](packages/core/UPGRADING.md).

### Changed
- Renamed packages from the pre-release `alama/*` vendor prefix to `php-arazzo/*` and extracted Laravel integration to its own repository ([`php-arazzo/laravel-arazzo`](https://github.com/PHP-Arazzo/laravel-arazzo)).
- Merged evaluation responsibilities into `php-arazzo/arazzo-expression` so runtime expression parsing, interpolation, and criteria evaluation share a single package boundary.

### Security
- **SSRF & outbound transport hardening**: added strict `NetworkPolicy`, `OutboundSafetyGuard`, and `FetchPolicy` enforcement across HTTP, SOAP, RPC, and source fetchers, including IPv6 zone-ID stripping and octal IPv4 rejection.
- **YAML & XML/XXE hardening**: enforced bounded YAML decoding (`YamlPolicy`, `YamlSecurityScanner`) to mitigate alias-expansion DoS and disabled XML external entity / network resolution (`LIBXML_NONET`) with bounded `XpathBudget` limits.
- **ReDoS & execution budgets**: added `RegexBudgetGuard` (forcing `(*NO_JIT)` so `pcre.recursion_limit` applies), `JsonPathBudget`, `XpathBudget`, and workflow cycle/depth/step budgets (`ExecutionBudgets`, `ExecutionPolicy`).

## [1.0.0-alpha.1] - 2026-11-19

### Added
- **Initial framework-agnostic Arazzo core (`php-arazzo/arazzo-core`)**: YAML/JSON loader, parser into readonly DTOs, validator pipeline with severity levels (`Severity` enum), synchronous and queued workflow executors, expression resolver, JSON Schema validator, and official OAI conformance harness with sync/queue parity assertions.
- **Arazzo 1.1.0 specification support**: `SpecVersion`, `Selector`, `ExpressionType`, `SubWorkflowInvoker`, `DependencyGraph` topological step ordering with cycle detection, AsyncAPI `receive` step default success criteria, and `XpathEvaluator` (`DomXpathEvaluator` built-in via `ext-dom`).
- **Execution preflight & budgets**: side-effect-free `PreflightValidator` (`PreflightFailureException`), shared step budget across nested sub-workflows and queue jobs (`stepsSpent` and call stack tracking), raw response retention on `StepExecutionOutcome`, and categorized failure events (`criteria`, `schema`, `transport`, `authoring`, `execution`).
- **PSR-14 lifecycle event bus**: 9 canonical events (`RunStarted`, `RunCompleted`, `RunFailed`, `StepStarted`, `StepExecuted`, `StepRetried`, `StepFailed`, `CorrelationPending`, `CorrelationResumed`) with `SimpleEventDispatcher`, `NullEventDispatcher`, and `LedgerAppendingListener`.
- **Idempotency & replay safeguards**: `IdempotencyKeyInjector` with deterministic key computation and per-step `x-idempotency-key` / `x-idempotency-header` support.

### Changed
- **BREAKING**: response-schema validation is enabled by default across synchronous, queued, and CLI execution paths unless a step opts out via `x-strict-validation: false` or the caller disables strict validation globally.
- **BREAKING**: unified workflow control-flow transitions around a single engine decision point and required explicit engine wiring in `WorkflowExecutor` and `StepExecutionWorker`.
- Executed workflow steps in topological `dependsOn` order rather than raw document array order.
- Converted transport-level HTTP failures into retryable synthetic-500 step outcomes (`transport` category) so `onFailure` retry actions apply consistently across sync and async adapters, persisting step `attempts` across job boundaries.
- Normalized both `${...}` and `{$...}` runtime-expression spellings and resolved bare `$expr` parameter and payload values.
- Strictly validated `arazzo` specification version headers and rejected AsyncAPI-only step fields (`action`, `channelPath`, `correlationId`) on `1.0.0` documents.

### Fixed
- Wired `arazzo run` to the real PSR-18/PSR-17 HTTP execution graph, output extraction, and response-schema validation.
- Eliminated duplicate `transition()` calls in the synchronous execution loop that double-counted retry attempts.
- Emitted `execution.workflow_missing` ledger entries and terminal `RunCompleted` / `RunFailed` events reliably on queued executions targeting unknown workflows.

### Migration
- See [`packages/core/UPGRADING.md`](packages/core/UPGRADING.md) for installation and upgrade notes.
