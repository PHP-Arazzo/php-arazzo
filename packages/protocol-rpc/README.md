# php-arazzo/arazzo-protocol-rpc

Protocol-Buffer RPC vertical slice for alama/arazzo-core: gRPC, gRPC-Web, Twirp and Connect executors + `RpcResponseTransfer`. The `.proto` parser ships inside this package; transport is contracts' `HttpClientInterface`. Zero framework.

[![PHP](https://img.shields.io/badge/PHP-^8.4-blue.svg)](https://www.php.net/)
[![License](https://img.shields.io/badge/License-MIT-blue.svg)](./LICENSE.md)

`arazzo-protocol-rpc` executes Arazzo steps bound to protobuf-described RPC operations. It dispatches as a **specific** protocol executor (`isFallback() === false`) ahead of the generic HTTP fallback, claiming only steps whose source resolves to a Protobuf service. RPC errors (grpc-status / X-Twirp-Error / Connect-Error-Code) and transport failures become failed `StepExecutionOutcome`s; success exposes the `RpcResponseTransfer` as `responseBody['transfer']`.

---

## Installation

```bash
composer require php-arazzo/arazzo-protocol-rpc
```

---

## Quickstart

Install the package and let protocol plugin auto-discovery wire it:

```bash
composer require php-arazzo/arazzo-protocol-rpc
```

`RpcProtocolExtension` is registered via the package's `extra.arazzo.plugins` manifest and the `#[AsProtocolPlugin]` attribute, so `Arazzo::runner()` auto-discovers it alongside `HttpProtocol`. No manual executor wiring is required.

The protocol claims steps bound to a Protobuf source:

```php
use Alama\Arazzo\Contracts\Spec\Enum\OperationProtocol;
use Alama\Arazzo\Protocol\Rpc\Execution\RpcOperationExecutor;
use Alama\Arazzo\Protocol\Rpc\Transfer\RpcResponseTransfer;

$protocol = OperationProtocol::Rpc->value; // 'rpc'

// RpcOperationExecutor and RpcResponseTransfer are wired through protocol
// plugin auto-discovery; their public surface is `supports()`/`preflight()`/
// `execute()`, `status()`/`headers()`/`view()`/`meta()` respectively.
```

The public executor is `Alama\Arazzo\Protocol\Rpc\Execution\RpcOperationExecutor` (`supports()`, `preflight()`, `execute()`, `withLogger()`, `withTracer()`), constructed through the protocol plugin rather than instantiated directly.

---

## Features & Usage

### 1. RPC executors

`RpcOperationExecutor` supports gRPC, gRPC-Web, Twirp, and Connect over a single PSR-18 HTTP client. It builds protobuf requests, dispatches through `RpcSafeDispatcher` with outbound safety guards, and maps responses via `RpcResponseTransferMapper`.

### 2. Protobuf parsing

The vendored `.proto` parser (`ProtoParser`, `ProtoTokenizer`, `ProtoService`, `ProtoMethod`, `ProtoField`, `ProtoDocument`) turns `.proto` files into `ProtoDocument` models consumed by `ProtobufOperationResolver` and `ProtoSourceNormalizer`.

### 3. Response transfer

`RpcResponseTransfer` exposes `status()`, `headers()`, `rawBody()`, `hasView()`, `view('proto')`, `view('json')`, and `meta['rpc.error']` / `meta['rpc.message']` for failed calls.

### 4. Safety policies

`RpcOutboundSafetyPolicy::default()` and `RpcNetworkPolicy::default()` guard outbound RPC targets; `RpcTransferPolicy::default()` controls transfer behaviour.

---

## Architecture Guarantees

- **Zero framework coupling**: PSR-18 `ClientInterface` transport; no framework or gRPC PHP extension required.
- **PHP 8.4+**: `final readonly` DTOs and policies.
- **Protocol-agnostic seam**: implements `OperationExecutorPluginInterface`; the runner never imports `Alama\Arazzo\Protocol\Rpc\*`.

## License

MIT — see [`LICENSE.md`](./LICENSE.md).
