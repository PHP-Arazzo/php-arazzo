# php-arazzo/arazzo-protocol-http

HTTP/OpenAPI + AsyncAPI vertical slice for php-arazzo/arazzo-core: normalizers, operation executors, transport, response validation. The reference protocol package.

[![PHP](https://img.shields.io/badge/PHP-^8.4-blue.svg)](https://www.php.net/)
[![License](https://img.shields.io/badge/License-MIT-blue.svg)](./LICENSE.md)

`arazzo-protocol-http` is the default transport for Arazzo workflows: it resolves OpenAPI 3.0.x/3.1.x operations, executes HTTP steps via a PSR-18 client, validates requests/responses against schemas, and runs AsyncAPI steps through a separate async executor. It plugs into any protocol-agnostic runner through `OperationExecutorPluginInterface`.

---

## Installation

```bash
composer require php-arazzo/arazzo-protocol-http
```

---

## Quickstart

```php
use Alama\Arazzo\Protocol\Http\HttpProtocol;
use Alama\Arazzo\Runner\Runner;

$http = HttpProtocol::make();
$executor = $http->executor();

// Wire into any protocol-agnostic Runner:
$runner = Runner::make()->withExecutor($executor);
```

`HttpProtocol::make()` wires a Guzzle PSR-18 client, a PSR-17 factory, and `Sources::make()` out of the box; supply your own client/factory/sources to override.

```php
use Alama\Arazzo\Protocol\Http\HttpProtocol;
use Alama\Arazzo\Protocol\Http\Policy\HttpPolicy;
use GuzzleHttp\Client;
use GuzzleHttp\Psr7\HttpFactory;

$http = HttpProtocol::make(
    httpClient: new Client(['timeout' => 10]),
    requestFactory: new HttpFactory(),
)
    ->withLogger($psr3Logger)
    ->withTracer($otelTracer)
    ->withPolicy(HttpPolicy::default());
```

---

## Features & Usage

### 1. Operation resolution

Resolves each `Step` to an operation (path, method, parameters, request/response schemas) against OpenAPI 3.0.x/3.1.x sources; AsyncAPI channels are resolved the same way.

### 2. Step execution

Step execution runs request compilation, parameter routing, credential injection, outbound safety guards, schema validation, rate limiting, and response extraction — each swappable.

### 3. Async / long-running steps

`$http->asyncExecutor()` returns an executor for AsyncAPI steps that can suspend and resume on an external correlation (durable execution via `AsyncRunner`).

### 4. Policies & safety

`HttpPolicy::default()` plus `TransferPolicy`, `RedirectPolicy`, `RateLimitPolicy`, `NetworkPolicy`, `IdempotencyPolicy`, `OutboundSafetyPolicy` — immutable, `with*()` builders. Outbound requests are checked against network allow/deny lists before dispatch.

---

## Architecture Guarantees

- **Zero framework coupling**: programs against PSR-18 `ClientInterface`, PSR-17 factories, PSR-3 `LoggerInterface`, PSR-20 `ClockInterface` — swap any implementation.
- **PHP 8.4+**: `final readonly` protocol class and policies.
- **Protocol-agnostic seam**: exposes `OperationExecutorPluginInterface` (`execute()`, `preflight()`, `supports()`, `isFallback()`) so the runner never imports `Alama\Arazzo\Protocol\Http\*`.

## License

MIT — see [`LICENSE.md`](./LICENSE.md).
