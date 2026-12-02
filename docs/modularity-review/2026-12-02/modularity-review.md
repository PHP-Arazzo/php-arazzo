# Modularity Review

**Scope**: Protocol wiring changes across `contracts`, `engine`, `core`, `runner`, `sources`, `protocol-http`, `protocol-soap`, `protocol-rpc`, and `cli` (evaluated at the cross-package level of abstraction)
**Date**: 2026-12-02

## Executive Summary

`php-arazzo` is a modular PHP 8.4 implementation of the Arazzo 1.0/1.1 workflow specification that orchestrates multi-step API workflows across HTTP/OpenAPI, AsyncAPI, SOAP/WSDL, and Protobuf/RPC protocols through independently installable Composer packages. The recent protocol wiring refactor moves the codebase substantially toward [modularity](https://coupling.dev/posts/core-concepts/modularity/) by replacing an untyped DI container and dual plugin discovery paths with a statically typed composition root (`Arazzo`), a single `#[AsProtocolPlugin]` discovery seam, and clean [contract coupling](https://coupling.dev/posts/dimensions-of-coupling/integration-strength/) into `Runner` and `Sources`. Overall modularity status **needs attention**: because packages are intended to be installed and versioned independently and the protocol set is expected to grow rapidly, five cross-package integrations violate the [balance rule](https://coupling.dev/posts/core-concepts/balance/) in high-[volatility](https://coupling.dev/posts/dimensions-of-coupling/volatility/) areas. The most urgent finding is that `Arazzo` (`core`) still hardcodes concrete `HttpProtocolExtension` and `HttpPolicy` (`protocol-http`) while `OperationProtocol` (`contracts`) and `OperationExecutorRegistry` (`runner`) encode dispatch precedence inside a closed central enum, creating [tight coupling](https://coupling.dev/posts/core-concepts/balance/) across high-[distance](https://coupling.dev/posts/dimensions-of-coupling/distance/) package boundaries.

## Coupling Overview

| Integration | [Strength](https://coupling.dev/posts/dimensions-of-coupling/integration-strength/) | [Distance](https://coupling.dev/posts/dimensions-of-coupling/distance/) | [Volatility](https://coupling.dev/posts/dimensions-of-coupling/volatility/) | [Balanced?](https://coupling.dev/posts/core-concepts/balance/) |
| ----------- | ----------------------------------------------------------------------------------- | ----------------------------------------------------------------------- | --------------------------------------------------------------------------- | -------------------------------------------------------------- |
| `core (Arazzo)` -> `protocol-http (HttpProtocolExtension, HttpPolicy)` | [Intrusive](https://coupling.dev/posts/dimensions-of-coupling/integration-strength/) / [Functional](https://coupling.dev/posts/dimensions-of-coupling/integration-strength/) | High (separate split packages; `core` hard-requires `protocol-http`) | High ([core subdomain](https://coupling.dev/posts/dimensions-of-coupling/volatility/)) | No — Critical |
| `protocol-* / third-party` -> `contracts (OperationProtocol)` & `runner (OperationExecutorRegistry)` | [Functional](https://coupling.dev/posts/dimensions-of-coupling/integration-strength/) (implicit precedence via enum order) | High (separate packages + external plugin authors) | High ([core subdomain](https://coupling.dev/posts/dimensions-of-coupling/volatility/)) | No — Critical |
| `protocol-* / core` -> `contracts (AsProtocolPlugin)` + `engine (ProtocolExtensionInterface, ProtocolContext)` | [Model](https://coupling.dev/posts/dimensions-of-coupling/integration-strength/) (split wiring contract across two packages) | High (separate packages; 3 mandatory deps per plugin) | High ([core subdomain](https://coupling.dev/posts/dimensions-of-coupling/volatility/)) | No — Significant |
| `core (Arazzo)` / `runner (graph assemblers)` -> `runner (OperationExecutorRegistry singleton)` | [Functional](https://coupling.dev/posts/dimensions-of-coupling/integration-strength/) (implicit process-global mutable state) | Medium–High (cross-package + shared runtime state) | Moderate–High ([core subdomain](https://coupling.dev/posts/dimensions-of-coupling/volatility/)) | No — Significant |
| `core / protocol-* / sources` -> `contracts (TransportContext)` | [Functional](https://coupling.dev/posts/dimensions-of-coupling/integration-strength/) (dual HTTP clients + implicit `UriFactoryInterface` downcast) | High (separate packages + host applications) | Moderate ([generic subdomain](https://coupling.dev/posts/dimensions-of-coupling/volatility/), implementation volatility) | No — Significant |
| `protocol-soap` & `protocol-rpc` -> `sources (composer.json)` | [Contract](https://coupling.dev/posts/dimensions-of-coupling/integration-strength/) in code, residual [lifecycle coupling](https://coupling.dev/posts/dimensions-of-coupling/distance/) in manifest | High (independent split packages) | Low–Moderate ([supporting subdomain](https://coupling.dev/posts/dimensions-of-coupling/volatility/)) | No — Minor |
| `cli (ValidateCommand)` -> `document (Document)` | [Intrusive](https://coupling.dev/posts/dimensions-of-coupling/integration-strength/) (`instanceof Document` downcast bypassing `DocumentInterface`) | High (separate packages) | Low–Moderate ([supporting subdomain](https://coupling.dev/posts/dimensions-of-coupling/volatility/)) | No — Minor |
| `core (ArazzoRunnerBuilder)` -> `runner (RunnerInterface, AsyncRunnerInterface)` | [Contract](https://coupling.dev/posts/dimensions-of-coupling/integration-strength/) | High (separate packages) | Moderate | Yes ([loose coupling](https://coupling.dev/posts/core-concepts/balance/)) |
| `core (ArazzoCoreFactory)` -> `sources (SourcesInterface)` & `document (DocumentInterface)` | [Contract](https://coupling.dev/posts/dimensions-of-coupling/integration-strength/) | High (separate packages) | Low–Moderate | Yes ([loose coupling](https://coupling.dev/posts/core-concepts/balance/)) |

## Issue: `Arazzo` hardcodes concrete `HttpProtocolExtension` and `HttpPolicy`

**Integration**: `packages/core (Arazzo)` -> `packages/protocol-http (HttpProtocolExtension, HttpPolicy)`
**Severity**: Critical

### Knowledge Leakage

Although `Arazzo` is designed as a protocol-agnostic composition root that discovers protocol plugins via `ProtocolExtensionDiscovery`, `Arazzo::withHttpPolicy(HttpPolicy $policy)` (`packages/core/src/Arazzo.php:75-100`) reaches directly into `packages/protocol-http`'s concrete plugin class (`HttpProtocolExtension`), checks `$extension instanceof HttpProtocolExtension`, invokes its concrete `withPolicy()` method, and falls back to `new HttpProtocolExtension($policy)`. This is [intrusive coupling](https://coupling.dev/posts/dimensions-of-coupling/integration-strength/) paired with [functional coupling](https://coupling.dev/posts/dimensions-of-coupling/integration-strength/): `core` knows both *which concrete class* implements HTTP wiring and *how* HTTP policy overrides are applied to it, while `protocol-soap`, `protocol-rpc`, and future third-party protocols have no symmetric configuration channel on `Arazzo`.

### Complexity Impact

This breaks the [balance rule](https://coupling.dev/posts/core-concepts/balance/) (`STRENGTH XOR DISTANCE` fails because both [integration strength](https://coupling.dev/posts/dimensions-of-coupling/integration-strength/) and [distance](https://coupling.dev/posts/dimensions-of-coupling/distance/) are high in a high-[volatility](https://coupling.dev/posts/dimensions-of-coupling/volatility/) [core subdomain](https://coupling.dev/posts/dimensions-of-coupling/volatility/)). Because `Arazzo` treats HTTP as a privileged special case, callers trying to configure protocol-specific policies (`SoapPolicy`, `RpcPolicy`, `GraphQlPolicy`, or a custom `HttpProtocolExtension` replacement) cannot predict how `Arazzo` will merge or replace extensions: calling `withExtension(new CustomHttpExtension())` followed by `withHttpPolicy($policy)` silently appends a *second* `HttpProtocolExtension` instead of configuring the custom one, exceeding working-memory expectations and producing unpredictable [complexity](https://coupling.dev/posts/core-concepts/complexity/).

### Cascading Changes

- Adding `SoapPolicy`, `RpcPolicy`, or `GraphQlPolicy` pressures `Arazzo` to either accumulate `withSoapPolicy()` / `withRpcPolicy()` / `withGraphQlPolicy()` methods (creating a god facade that hard-requires every protocol package) or expose inconsistent configuration APIs between HTTP and every other protocol.
- Splitting `protocol-http` out as an optional package (matching `protocol-soap` and `protocol-rpc`) is blocked as long as `core` directly imports `HttpProtocolExtension` and `HttpPolicy` and hard-requires `php-arazzo/arazzo-protocol-http` in `packages/core/composer.json`.
- Any constructor or method signature change on `HttpProtocolExtension` forces a synchronized release of `php-arazzo/arazzo-core`.

### Recommended Improvement

Reduce [integration strength](https://coupling.dev/posts/dimensions-of-coupling/integration-strength/) to [contract coupling](https://coupling.dev/posts/dimensions-of-coupling/integration-strength/) by letting `Arazzo` carry a protocol-agnostic extension/policy bag (or a generic `withProtocolPolicy(object $policy)` / `withExtension()` replacement keyed by protocol identifier) that is passed through `ProtocolContext` to every `ProtocolExtensionInterface::register()`:

- Each protocol extension reads its own policy type from `ProtocolContext` (e.g., `$context->policy(HttpPolicy::class)`), completely eliminating `instanceof HttpProtocolExtension` and `new HttpProtocolExtension()` from `Arazzo`.
- `cli` (`RunHttpPolicyBuilder`) can either pass `withPolicy($httpPolicy)` or register `new HttpProtocolExtension($httpPolicy)` explicitly via `withExtension()` (with last-registered-wins by protocol key), keeping HTTP-specific knowledge inside `cli` and `protocol-http`.
- **Trade-off**: `Arazzo::withHttpPolicy()` loses a single-method HTTP autocomplete shortcut on the root facade (or becomes a thin convenience wrapper in a separate HTTP/CLI layer), in exchange for symmetric configuration across all first- and third-party protocols and the ability to make `protocol-http` truly optional in `core`.

## Issue: Closed `OperationProtocol` enum couples dispatch precedence across packages

**Integration**: `protocol-*` & third-party plugins -> `packages/contracts (OperationProtocol)` & `packages/runner (OperationExecutorRegistry)`
**Severity**: Critical

### Knowledge Leakage

`OperationExecutorPluginInterface::protocol(): ?OperationProtocol` and `OperationExecutorRegistry::ordered()` (`packages/runner/src/Registries/OperationExecutorRegistry.php:126-134`) rely on the declaration order of cases in `contracts`'s closed `OperationProtocol` enum (`SubWorkflow`, `Soap`, `Rpc`, `AsyncApi`, `Http`) to determine which executor runs first. Every protocol plugin shares implicit [functional coupling](https://coupling.dev/posts/dimensions-of-coupling/integration-strength/) with `runner` via [connascence](https://coupling.dev/posts/related-topics/connascence/) of position inside an enum owned by `contracts`:

1. Third-party or new first-party protocols (GraphQL, WebSockets, MQTT) cannot declare a canonical `OperationProtocol` without modifying and releasing `php-arazzo/arazzo-contracts`.
2. Any executor returning `null` from `protocol()` is placed in `$this->custom`, which `OperationExecutorRegistry::ordered()` evaluates **before** `OperationProtocol::SubWorkflow` (`array_values(array_reverse($custom))` comes before the enum loop). A third-party protocol plugin that accidentally returns `true` for a broad `supports()` check can silently hijack sub-workflow execution.
3. `OperationExecutorPluginInterface` still declares `priority(): int`, which `OperationExecutorRegistry` completely ignores — leaking dead ordering semantics that mislead plugin authors.

### Complexity Impact

This is high [integration strength](https://coupling.dev/posts/dimensions-of-coupling/integration-strength/) (implicit ordering rules + central closed enum) across maximum [socio-technical distance](https://coupling.dev/posts/dimensions-of-coupling/distance/) (independent packages and external third-party authors) in a high-[volatility](https://coupling.dev/posts/dimensions-of-coupling/volatility/) [core subdomain](https://coupling.dev/posts/dimensions-of-coupling/volatility/). A developer authoring a new protocol plugin must read `OperationProtocol.php`, `OperationExecutorRegistry.php`, `ExecutionGraphFactory.php`, and `HttpStepExecutor::supports()` simultaneously to predict dispatch order — especially because `HttpStepExecutor::supports()` is a catch-all (`!$step->hasAction()`), meaning dispatch correctness depends silently on enum ordering rather than disjoint predicates.

### Cascading Changes

- Adding GraphQL or WebSockets forces coordinated changes across `contracts` (new enum case in the right position), `runner` (dispatch tests), and the new protocol package — a classic cross-package lockstep release.
- Reordering cases in `OperationProtocol` silently changes runtime step routing in every installed `runner` version without a compiler warning.
- Any external author implementing `OperationExecutorPluginInterface` for a custom protocol returning `null` risks intercepting `SubWorkflow` steps if they mirror `HttpStepExecutor`'s fallback pattern.

### Recommended Improvement

Replace closed-enum positional precedence with an explicit, open [integration contract](https://coupling.dev/posts/dimensions-of-coupling/integration-strength/):

- Keep `SubWorkflowStepExecutor` as an intrinsic runner capability (checked first for `$step->isSubWorkflow()`), so no external protocol plugin can accidentally shadow sub-workflow dispatch unless explicitly opting in.
- Key protocol executors by an open string protocol identifier (or backed value object, e.g. `protocolKey(): string` where standard constants `http`, `soap`, `rpc`, `asyncapi` exist without closing the set) and distinguish **specific protocol executors** from the **fallback HTTP executor** explicitly (or tighten `HttpStepExecutor::supports()` so it does not claim WSDL/Protobuf/GraphQL steps).
- Remove the dead `priority(): int` method from `OperationExecutorPluginInterface` (or document/honor a minimal two-tier stage: specific vs fallback) so the contract matches actual behavior.
- **Trade-off**: Moving from a closed PHP enum to an open protocol identifier trades exhaustive `match` checks on `OperationProtocol` for true open-closed extensibility across independently versioned packages.

## Issue: Protocol plugin contract is split across `contracts` and `engine`

**Integration**: `protocol-*` & `core` -> `packages/contracts (AsProtocolPlugin, ProtocolBindings)` + `packages/engine (ProtocolExtensionInterface, ProtocolContext)`
**Severity**: Significant

### Knowledge Leakage

The protocol extension seam is split across two separate packages: `packages/contracts` defines `#[AsProtocolPlugin]`, `ProtocolBindings`, `TransportContext`, `ObservabilityContext`, `OperationExecutorPluginInterface`, and `OperationResolverInterface`, while `packages/engine` defines `ProtocolExtensionInterface` and `ProtocolContext`. This split exists only because `ExpressionInterface` currently lives in `packages/expression` rather than `packages/contracts`. Consequently, `#[AsProtocolPlugin]` in `contracts` has no static type relationship to `ProtocolExtensionInterface` in `engine` (`ProtocolExtensionDiscovery` enforces it only via a runtime `instanceof` filter), and `protocol-*` packages carry [model coupling](https://coupling.dev/posts/dimensions-of-coupling/integration-strength/) to three upstream packages (`contracts`, `expression`, `engine`) just to expose a protocol registration hook.

### Complexity Impact

At the package level, this violates both halves of the [balance rule](https://coupling.dev/posts/core-concepts/balance/):
- High [distance](https://coupling.dev/posts/dimensions-of-coupling/distance/) separates tightly cohesive parts of the same plugin contract (`AsProtocolPlugin` + `ProtocolBindings` in `contracts` vs `ProtocolExtensionInterface` + `ProtocolContext` in `engine`).
- `packages/engine` (whose core responsibility is transport-agnostic request compilation and error classification) gains [low cohesion](https://coupling.dev/posts/core-concepts/balance/) by hosting composition-root extension contracts unrelated to step compilation.
- Third-party authors and framework bridges (`laravel-arazzo`, Symfony) must discover two namespaces across two Composer packages to wire a single extension point, raising cognitive load.

### Cascading Changes

- Evolving `ProtocolContext` (e.g., adding a policy bag or document port) requires releasing `php-arazzo/arazzo-engine` even though `engine` never invokes `ProtocolExtensionInterface`, forcing every protocol package and `core` to bump their `engine` constraint.
- A framework bridge that only wants to compose protocols via `ProtocolExtensionInterface` must pull in `php-arazzo/arazzo-engine` and `php-arazzo/arazzo-expression` even for transport-only registration.

### Recommended Improvement

Co-locate the entire protocol extension contract (reduce [distance](https://coupling.dev/posts/dimensions-of-coupling/distance/) where cohesion is high):

- Follow the same hard-move pattern already used for `DocumentInterface` and `OperationResolverInterface`: move `ExpressionInterface` (or a minimal runtime-evaluation port interface) into `packages/contracts`, then move `ProtocolExtensionInterface` and `ProtocolContext` into `packages/contracts/src/Composition/`.
- Once co-located in `contracts`, every protocol plugin contract — attribute, context, bindings, executor port, resolver port — lives in one cohesive [published language](https://coupling.dev/posts/dimensions-of-coupling/integration-strength/) package with zero dependency on `engine`.
- **Trade-off**: Moving `ExpressionInterface` (and its DTO signatures) into `contracts` requires checking that `contracts` retains `Ce = 0` (no third-party vendor leaks), so if `ExpressionInterface` currently exposes `packages/expression`-specific DTOs (`ExpressionReference`, `CriterionResultCollection`), introduce a narrower `RuntimeEvaluatorInterface` in `contracts` that `ExpressionInterface` extends.

## Issue: Implicit global state leakage through `OperationExecutorRegistry` static singleton

**Integration**: `packages/core (Arazzo)` & `packages/runner (ExecutionGraphFactory, AsyncExecutionGraphAssembler)` -> `packages/runner (OperationExecutorRegistry)`
**Severity**: Significant

### Knowledge Leakage

Even though `Arazzo` builds isolated per-instance `Runner` and `AsyncRunner` graphs through `ProtocolBindings`, both `ExecutionGraphFactory::createWorkflowExecutor()` (`packages/runner/src/Sync/ExecutionGraphFactory.php:32-33`) and `AsyncExecutionGraphAssembler` (`packages/runner/src/Async/AsyncExecutionGraphAssembler.php:221,235`) still snapshot the process-global mutable static singleton `OperationExecutorRegistry::create()` before layering `$this->options->executors`. This creates implicit [functional coupling](https://coupling.dev/posts/dimensions-of-coupling/integration-strength/) via shared global state: any code anywhere in the PHP process (a test, a Laravel service provider, a legacy caller, or a long-lived Octane/RoadRunner worker) that calls `OperationExecutorRegistry::create()->register(...)` silently injects executors into every `Arazzo`-constructed `Runner` and `AsyncRunner` instance.

### Complexity Impact

This introduces hidden [runtime coupling](https://coupling.dev/posts/dimensions-of-coupling/distance/) between otherwise independent composition instances. Unlike the three expression registries (`SelectorPluginRegistry`, `ExpressionEvaluatorRegistry`, `CriterionEvaluatorRegistry`), which were already converted to clean per-instance objects in this branch, `OperationExecutorRegistry` remains a mutable singleton. In a long-lived worker process or parallel test suite, a change in one execution context can unpredictably alter step routing in another — classic Cynefin [complexity](https://coupling.dev/posts/core-concepts/complexity/) where cause and effect are only visible in hindsight.

### Cascading Changes

- In multi-tenant Laravel/Symfony workers (Octane, Swoole, FrankenPHP), registering a custom protocol executor globally for one tenant leaks into unrelated `Arazzo::create()->runner()` runs.
- Every test file in `runner` and `cli` must remember to call `OperationExecutorRegistry::reset()` in `afterEach()` hooks; forgetting a single reset causes order-dependent test flakes across unrelated suites.

### Recommended Improvement

Convert `OperationExecutorRegistry` to a purely **per-instance** immutable/snapshot registry (matching the expression registries refactored in this branch):

- Remove the `private static ?self $instance` singleton and `reset()` from `OperationExecutorRegistry` (since the packages are pre-1.0, no backward-compatibility shim is needed).
- Have `RunnerOptions` own an isolated `OperationExecutorRegistry` instance (empty by default, populated exclusively via `Runner::withExecutor()` and `SubWorkflowStepExecutor` inside `ExecutionGraphFactory` / `AsyncExecutionGraphAssembler`).
- **Trade-off**: Existing tests that register executors via `OperationExecutorRegistry::create()->register(...)` instead of `$runner->withExecutor(...)` must be updated to pass executors explicitly, eliminating global state leakage permanently.

## Issue: Split-brain transport contract and implicit `UriFactoryInterface` downcasting on `TransportContext`

**Integration**: `packages/core`, `packages/sources`, `packages/protocol-{http,soap,rpc}` -> `packages/contracts (TransportContext)`
**Severity**: Significant

### Knowledge Leakage

`TransportContext` (`packages/contracts/src/Composition/TransportContext.php`) exposes two overlapping HTTP client ports and an implicit PSR-17 downcast:

1. **Dual HTTP client split-brain**: `TransportContext` stores both PSR-18 `ClientInterface $psrClient` (consumed by `Sources` and `HttpProtocol`) and contracts' `HttpClientInterface $httpClient` (consumed by `AsyncApiStepExecutor`, `SoapOperationExecutor`, and `RpcOperationExecutor`). Calling `$transport->withHttpClient($customClient)` replaces `$httpClient` while leaving `$psrClient` untouched — silently sending OpenAPI HTTP steps and remote source fetches through a *different* HTTP client than AsyncAPI, SOAP, and RPC steps.
2. **Implicit `UriFactoryInterface` assumption**: `TransportContext::uriFactory()` returns `$this->requestFactory instanceof UriFactoryInterface ? $this->requestFactory : null`. `TransportContext::fromPsrClient()` validates `StreamFactoryInterface` eagerly at construction time, yet never checks `UriFactoryInterface` — deferring failure to a late runtime `ExecutionException::messageFactoryMissing` inside `AsyncApiStepExecutor::resolveChannelUri()` when a host passes separate PSR-17 factories (e.g., a custom `RequestFactoryInterface` + `StreamFactoryInterface` without `UriFactoryInterface`).

### Complexity Impact

Although HTTP transport is a [generic subdomain](https://coupling.dev/posts/dimensions-of-coupling/volatility/) (low functional [volatility](https://coupling.dev/posts/dimensions-of-coupling/volatility/)), its **implementation volatility is moderate** because downstream PHP/Laravel/Symfony applications regularly substitute PSR-18 clients (Laravel `Http` / Symfony `HttpClient` / retry middleware / test doubles) and PSR-17 factories. Because `TransportContext` sits in `contracts` at high [distance](https://coupling.dev/posts/dimensions-of-coupling/distance/) from host apps and protocol slices, these hidden [functional coupling](https://coupling.dev/posts/dimensions-of-coupling/integration-strength/) invariants make custom transport wiring fail in surprising, protocol-dependent ways.

### Cascading Changes

- A host application swapping `$transport->withHttpClient($mockOrMiddleware)` expecting all outbound workflow traffic to flow through it will observe OpenAPI steps and source fetches bypassing the configured client completely.
- A host supplying PSR-17 factories from a package where `RequestFactory` and `UriFactory` are separate classes (such as Laminas Diactoros or custom wrappers) will pass `TransportContext::fromPsrClient()` cleanly, execute HTTP/SOAP/RPC steps cleanly, and only crash when the first AsyncAPI `send` step runs.

### Recommended Improvement

Make `TransportContext` a single-source-of-truth [integration contract](https://coupling.dev/posts/dimensions-of-coupling/integration-strength/) with explicit invariants:

- Either unify on PSR-18 `ClientInterface` across all executors (handling per-step timeout via PSR-18 middleware or a single consistent adapter created internally from `$psrClient`) OR document and enforce why two client ports exist by replacing `withHttpClient()` with a coherent `withClient(ClientInterface $psrClient, ?HttpClientInterface $httpClient = null)` so `$psrClient` and `$httpClient` cannot silently diverge.
- Make `UriFactoryInterface` explicit on `TransportContext` (validated alongside `StreamFactoryInterface` in `fromPsrClient()` or accepted as an optional parameter with a `withUriFactory()` wither) so missing URI factory capability fails fast at composition time rather than mid-workflow.
- **Trade-off**: Requiring `UriFactoryInterface` (or bundling PSR-17 factories into a small `HttpFactories` DTO to stay within the 5-parameter limit) adds one parameter/type at construction for callers not using a combined factory like `GuzzleHttp\Psr7\HttpFactory`, while eliminating an entire class of latent runtime failures.

## Issue: Residual packaging and facade-bypass leaks (`protocol-{soap,rpc}` -> `sources`, `ValidateCommand` -> `Document`)

**Integration**: `packages/protocol-{soap,rpc}` -> `packages/sources` and `packages/cli (ValidateCommand)` -> `packages/document (Document)`
**Severity**: Minor

### Knowledge Leakage

Two small residual leaks remain after the recent protocol wiring cleanup:

1. **Unused hard manifest dependency**: `packages/protocol-soap/composer.json:44` and `packages/protocol-rpc/composer.json:45` still declare `"php-arazzo/arazzo-sources": "@dev"` in `require` even though neither `protocol-soap/src` nor `protocol-rpc/src` imports any class from `Alama\Arazzo\Sources\*` anymore (both now depend only on `SourceFetcherInterface` from `contracts`). Keeping that unused `require` creates unnecessary [lifecycle coupling](https://coupling.dev/posts/dimensions-of-coupling/distance/) by transitively pulling `arazzo-sources` and `guzzlehttp/guzzle` into standalone SOAP/RPC installs.
2. **Concrete facade downcast in `ValidateCommand`**: `packages/cli/src/Console/Command/ValidateCommand.php:128` downcasts `$app->document()` with `($docFacade instanceof Document ? $docFacade : Document::create())->withValidatorPolicy($policyOrExit)` because `withValidatorPolicy()` is declared on concrete `Document` but omitted from `DocumentInterface`. This is minor [intrusive coupling](https://coupling.dev/posts/dimensions-of-coupling/integration-strength/) that silently discards a custom `DocumentInterface` implementation injected into `Arazzo`.

### Complexity Impact

Both live in [supporting subdomains](https://coupling.dev/posts/dimensions-of-coupling/volatility/) with lower [volatility](https://coupling.dev/posts/dimensions-of-coupling/volatility/), so they do not actively block day-to-day feature work. However, for independent split-package consumers, the unused `arazzo-sources` requirement directly undermines the stated "zero vendor" goal of `protocol-soap` and `protocol-rpc`.

### Cascading Changes

- Installing `php-arazzo/arazzo-protocol-soap` or `php-arazzo/arazzo-protocol-rpc` standalone forces installation of `arazzo-sources` and `guzzlehttp/guzzle`, and any breaking release of `arazzo-sources` triggers unnecessary dependency upgrades in SOAP/RPC packages.
- Customizing `DocumentInterface` via `Arazzo` silently fails to take effect during `arazzo validate`.

### Recommended Improvement

- Remove `"php-arazzo/arazzo-sources"` from `require` (move to `require-dev` only if tests use `LocalFetcher`) in `packages/protocol-soap/composer.json` and `packages/protocol-rpc/composer.json`.
- Add `withValidatorPolicy(ValidatorPolicy $policy): static` to `Alama\Arazzo\Contracts\Interfaces\DocumentInterface` so `ValidateCommand` calls `$app->document()->withValidatorPolicy(...)` purely through [contract coupling](https://coupling.dev/posts/dimensions-of-coupling/integration-strength/).
- **Trade-off**: Adding `withValidatorPolicy()` widens `DocumentInterface` by one method (requiring test doubles of `DocumentInterface` to implement it), which is a small one-time cost to remove concrete downcasting from `cli`.

---

_This analysis was performed using the [Balanced Coupling](https://coupling.dev) model by [Vlad Khononov](https://vladikk.com)._
