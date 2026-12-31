# php-arazzo/arazzo-protocol-asyncapi

Multi-transport AsyncAPI domain for php-arazzo/arazzo-core: `channelPath` resolution, `{param}` address interpolation, dual-mode `send`/`receive` execution, `AsyncTransportRegistry`, and `AsyncApiPolicy`.

[![PHP](https://img.shields.io/badge/PHP-^8.4-blue.svg)](https://www.php.net/)
[![License](https://img.shields.io/badge/License-MIT-blue.svg)](./LICENSE.md)

`arazzo-protocol-asyncapi` decouples AsyncAPI workflow semantics from individual wire protocols (`http`/`https`, `mqtt`/`mqtts`, and third-party brokers). Transports plug in via `AsyncTransportPluginInterface` and `#[AsAsyncTransportPlugin]`.

---

## Installation

```bash
composer require php-arazzo/arazzo-protocol-asyncapi
```

---

## Quickstart

`AsyncApiProtocolExtension` is registered via `extra.arazzo.plugins` and `#[AsProtocolPlugin]`, so `Arazzo::make()` auto-discovers it together with all installed `#[AsAsyncTransportPlugin]` wire transports.

For standalone wiring:

```php
use Alama\Arazzo\Protocol\AsyncApi\AsyncApiProtocol;
use Alama\Arazzo\Protocol\AsyncApi\Policy\AsyncApiPolicy;
use Alama\Arazzo\Runner\Runner;

$asyncApi = AsyncApiProtocol::make()
    ->withPolicy(
        AsyncApiPolicy::default()
            ->withDefaultReceiveTimeoutMs(10_000)
            ->withAllowBlockingReceive(true),
    );

$runner = Runner::make()->withExecutor($asyncApi->executor());
```

---

## Features & Usage

### 1. Channel resolution (`AsyncApiOperationResolver`)

Resolves Arazzo 1.1+ `channelPath` references against AsyncAPI 2.x/3.x sources, interpolates `{param}` path variables, and preserves the real server scheme (`https://`, `mqtt://`, `mqtts://`, etc.).

### 2. Dual-mode `action: receive`

- **Durable / Suspended mode**: when `PendingCorrelationRegistryInterface` is active and either `correlationId` is present or the resolved transport is push-only (`supportsBlockingReceive() === false`), registers a pending correlation and returns `StepExecutionOutcome::suspended()`.
- **Blocking / Sync mode**: when the resolved transport supports blocking receive (`supportsBlockingReceive() === true`) and suspension is not triggered, waits up to `$step->flow->timeout` ms (defaulting to `AsyncApiPolicy::DEFAULT_RECEIVE_TIMEOUT_MS`), binds `$message.payload` and `$message.header.*`, evaluates `successCriteria`, and extracts `outputs`.

### 3. Wire-transport plugins (`AsyncTransportRegistry`)

Auto-discovers `#[AsAsyncTransportPlugin]` classes via `PluginDiscovery` and supports explicit `withTransport()` registration (or `withTransports()` on `AsyncApiProtocol` / `AsyncApiProtocolExtension`).

---

## License

MIT — see [`LICENSE.md`](./LICENSE.md).
