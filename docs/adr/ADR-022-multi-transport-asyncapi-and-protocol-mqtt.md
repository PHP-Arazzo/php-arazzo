# ADR-022: Multi-Transport AsyncAPI Domain (`packages/protocol-asyncapi`), Dual-Mode `receive`, and Zero-Vendor `packages/protocol-mqtt`

## Status

Accepted

## Date

2026-12-31

## Issues

- #737 — `feat(protocol-asyncapi): extract protocol-asyncapi domain, AsyncTransportPluginInterface, and dual-mode receive per ADR-022`
- #739 — `feat(protocol-mqtt): add zero-vendor pure-PHP MQTT 3.1.1 AsyncTransportPlugin with SSRF pinning and receive timeout per ADR-022`
- #735 — `fix(runner): scope Preflight validation to target workflow reachability graph`

## Context

[ADR-016](./ADR-016-asyncapi-channel-path-resolution.md) placed `AsyncApiStepExecutor` and `AsyncApiOperationResolver` inside `packages/protocol-http` as an HTTP-only bridge (`send` via HTTP POST, `receive` strictly via `StepExecutionOutcome::suspended()` requiring `correlationId`).

Live execution against OAI community multi-protocol conformance scenarios (specifically Kevin Duffey's `customer-onboarding` AsyncAPI 3.0 + MQTT 3.1.1 scenario from OAI/Arazzo-Specification#708) and architectural evaluation against healthcare integration engines (e.g. Mirth Connect / NextGen Connect combining HL7v2 over MLLP, MQTT, AMQP/JMS, Kafka, HTTP/FHIR webhooks, and SOAP/XDS.b) exposed three structural limitations:

1. **AsyncAPI is a workflow execution domain, not an HTTP feature.** Channel resolution (`channelPath`), `{param}` address interpolation, payload compilation (`PayloadReplacer`), `$message.payload` / `$message.header` output extraction, `successCriteria` evaluation, `SourcePolicy` credentials/server overrides, observability/redaction, and blocking-vs-suspended receive orchestration are identical across HTTP webhooks, MQTT, MLLP/HL7v2, AMQP, Kafka, and WebSockets.
2. **Duplicating AsyncAPI orchestration per broker violates Balanced Coupling.** Keeping `AsyncApiStepExecutor` inside `packages/protocol-http` forces every new broker package (`protocol-mqtt`, future `protocol-mllp`, `protocol-amqp`, `protocol-kafka`) to either depend on `protocol-http` (breaking vertical-slice isolation) or duplicate ~20+ classes of channel resolution, criteria evaluation, and correlation lifecycle.
3. **`action: receive` cannot assume `correlationId` or forced suspension.** Per Arazzo 1.1.0, `correlationId` is optional on `receive` steps: broker protocols like MQTT (and MLLP ACK waits) routinely correlate via the interpolated channel address (`onboarding/{customerId}/details-supplied`) and block up to `step.flow.timeout` milliseconds in synchronous/CLI runs, while durable multi-day runs in `AsyncRunner` suspend via `PendingCorrelationRegistryInterface`.

## Decision

1. **Contracts Transport Seam (`packages/contracts`):**
   - Introduce zero-vendor `AsyncTransportPluginInterface` and `#[AsAsyncTransportPlugin(protocols: [...])]` following [ADR-008](./ADR-008-plugin-attribute-naming-and-directory-convention.md).
   - Define immutable transport value objects: `AsyncChannelTarget`, `AsyncMessageEnvelope`, `AsyncOutboundMessage`, `AsyncInboundMessage`, `AsyncReceiveRequest`, `AsyncSendReceipt`, and `AsyncTransportCapabilities`.
2. **Dedicated AsyncAPI Domain Package (`packages/protocol-asyncapi`):**
   - Extract `AsyncApiStepExecutor` (`OperationProtocol::AsyncApi`), `AsyncApiOperationResolver`, `AsyncApiPathInterpolator`, `AsyncTransportRegistry`, and immutable `AsyncApiPolicy` out of `packages/protocol-http` into a new first-party package `php-arazzo/arazzo-protocol-asyncapi` (required by `php-arazzo/arazzo-core`).
   - Retain a thin backward-compatible shim on `HttpProtocol::asyncExecutor()` delegating to `protocol-asyncapi` + `HttpAsyncTransport`.
3. **Dual-Mode `receive` Semantics (Optional `correlationId`):**
   - `correlationId` is optional at both preflight and runtime (required only when suspending on a push-only transport without a pull/subscribe capability).
   - **Blocking / Sync mode:** calls `$transport->receive($request)` blocking up to `$step->flow->timeout` ms (defaulting to `AsyncApiPolicy::$defaultReceiveTimeoutMs`), binds received payload/headers into `$message.*`, evaluates `successCriteria` (defaulting to "message arrived" when omitted), extracts `outputs`, and returns `StepExecutionOutcome::resolved()` (or `StepExecutionOutcome::failed()` with typed `TransportException` on timeout).
   - **Durable / Suspended mode:** when `PendingCorrelationRegistryInterface` is active and either `correlationId` is present or the transport is push-only, registers `PendingCorrelation` and returns `StepExecutionOutcome::suspended()`.
4. **Thin Wire-Transport Plugins (`packages/protocol-http`, `packages/protocol-mqtt`, and future brokers):**
   - `packages/protocol-http` registers `HttpAsyncTransport` (`#[AsAsyncTransportPlugin(['http', 'https'])]`) delegating to `SafeHttpDispatcher` and `OutboundRateLimiter`.
   - Introduce optional zero-vendor **`php-arazzo/arazzo-protocol-mqtt`** (`packages/protocol-mqtt`) registering `MqttAsyncTransport` (`#[AsAsyncTransportPlugin(['mqtt', 'mqtts'])]`) with a pure-PHP MQTT 3.1.1 binary packet codec over `stream_socket_client`, pre-connect SSRF IP pinning, and `MqttPolicy` byte/timeout caps.

## Considered Options

- **Option A — Independent `OperationExecutorPluginInterface` per broker:** Rejected due to duplicated AsyncAPI orchestration across every broker package.
- **Option B — Place AsyncAPI coordinator inside `packages/engine`:** Rejected because `engine` must stay source- and transport-agnostic.
- **Option C — Depend on `php-mqtt/client` in `packages/protocol-mqtt`:** Rejected in favor of a zero-vendor pure-PHP MQTT 3.1.1 codec with pre-connect SSRF IP pinning and zero transitive conflicts.

## Consequences

- The monorepo grows from 11 to 13 publishable packages (`protocol-asyncapi` required by `core`; `protocol-mqtt` optional/suggested alongside `protocol-soap` and `protocol-rpc`).
- Future healthcare/enterprise transports (`protocol-mllp`, `protocol-amqp`, `protocol-kafka`) become thin wire-framing plugins inheriting the full AsyncAPI workflow domain.
- Supersedes the HTTP-only AsyncAPI transport assumption in [ADR-016](./ADR-016-asyncapi-channel-path-resolution.md).

## Related

- [ADR-008](./ADR-008-plugin-attribute-naming-and-directory-convention.md)
- [ADR-009](./ADR-009-runner-package-public-interface.md)
- [ADR-016](./ADR-016-asyncapi-channel-path-resolution.md)
- [ADR-018](./ADR-018-transport-failure-typed-exceptions-and-http-policy.md)
- [ADR-023](./ADR-023-unified-cli-policy-configuration.md)
