# Arazzo Workflow Engine for PHP & Laravel

[![License](https://img.shields.io/badge/License-MIT-blue.svg)](LICENSE.md)
[![PHP](https://img.shields.io/badge/PHP-^8.4-blue.svg)](https://www.php.net/)
[![Latest Stable Version](https://img.shields.io/packagist/v/php-arazzo/arazzo-core.svg)](https://packagist.org/packages/php-arazzo/arazzo-core)
[![Total Downloads](https://img.shields.io/packagist/dt/php-arazzo/arazzo-core.svg)](https://packagist.org/packages/php-arazzo/arazzo-core)
[![CI](https://github.com/PHP-Arazzo/php-arazzo/actions/workflows/ci.yml/badge.svg)](https://github.com/PHP-Arazzo/php-arazzo/actions/workflows/ci.yml)
[![Ecosystem Feed](https://img.shields.io/badge/docs-ecosystem%20feed-informational)](docs/ECOSYSTEM_FEED.md)
[![Tia Benchmark](https://img.shields.io/badge/docs-tia%20benchmark-success)](docs/TIA-BENCHMARK.md)

> [!WARNING]
> **Work in Progress:** This project is currently under active development and is not yet ready for production use.

This monorepo hosts the complete ecosystem for executing **Arazzo 1.0.0/1.1.0** specifications natively in PHP.

The [Arazzo Specification](https://github.com/OAI/Arazzo-Specification) is an extension of OpenAPI that describes sequences of API calls (workflows). While OpenAPI describes *what* endpoints exist, Arazzo describes *how* to chain those endpoints together to complete complex, multi-step tasks. This ecosystem provides a powerful execution engine to run those workflows dynamically within your PHP applications.

---

## 📦 Packages

This repository is organized as a monorepo containing 13 Composer packages:

| Package | Description | Version |
|---------|-------------|---------|
| **[php-arazzo/arazzo-contracts](packages/contracts)** | Shared contracts, DTOs, port interfaces, plugin attributes, and parsed document model (`ArazzoDocument`, `Workflow`, `Step`, `SourceDescription`, `ExecutionState`, `WorkflowContext`). | `^1.0.0-alpha.1` |
| **[php-arazzo/arazzo-core](packages/core)** | Umbrella library and framework-agnostic composition root (`Arazzo`, `ArazzoFactory`, `arazzo()`). Requires `arazzo-contracts`, `arazzo-document`, `arazzo-expression`, `arazzo-engine`, `arazzo-sources`, `arazzo-runner`, `arazzo-protocol-asyncapi`, and `arazzo-protocol-http`, and suggests `arazzo-protocol-mqtt`, `arazzo-protocol-soap`, and `arazzo-protocol-rpc`. | `^1.0.0-alpha.1` |
| **[php-arazzo/arazzo-engine](packages/engine)** | Application core: step state machine, execution pipeline, retry policy, OpenTelemetry adapter, lock strategies, and state stores. | `^1.0.0-alpha.1` |
| **[php-arazzo/arazzo-runner](packages/runner)** | Synchronous (`Runner` / `RunnerInterface`) and durable queue-driven (`AsyncRunner` / `AsyncRunnerInterface`) workflow execution engines, `ExecutionPolicy`, preflight validation, and PSR-14 lifecycle events. | `^1.0.0-alpha.1` |
| **[php-arazzo/arazzo-document](packages/document)** | Document parsing (`Document::make()`), JSON/YAML loading, JSON Schema 2020-12 input validation, and plugin-extensible specification validation. | `^1.0.0-alpha.1` |
| **[php-arazzo/arazzo-expression](packages/expression)** | Unified `Expression` (`ExpressionInterface`) engine: parsing, evaluation, criteria evaluation, native RFC 9535 JSONPath, XPath, JSON Pointer, string interpolation, and payload replacement. | `^1.0.0-alpha.1` |
| **[php-arazzo/arazzo-sources](packages/sources)** | Source resolution (`Sources::make()`), HTTP/file fetching with SSRF and scheme policies, and OpenAPI/WSDL/Protobuf/Arazzo source normalization. | `^1.0.0-alpha.1` |
| **[php-arazzo/arazzo-protocol-asyncapi](packages/protocol-asyncapi)** | Multi-transport AsyncAPI domain (`AsyncApiProtocol::make()`): `channelPath` resolution, dual-mode `send`/`receive`, `AsyncTransportRegistry`, and `AsyncApiPolicy`. | `^1.0.0-alpha.1` |
| **[php-arazzo/arazzo-protocol-http](packages/protocol-http)** | HTTP/OpenAPI protocol slice (`HttpProtocol::make()`): normalizers, operation executors, `HttpAsyncTransport`, transport safety, and request/response schema validation. | `^1.0.0-alpha.1` |
| **[php-arazzo/arazzo-protocol-mqtt](packages/protocol-mqtt)** | Zero-vendor pure-PHP MQTT 3.1.1 AsyncAPI transport (`MqttProtocol::make()`, `MqttAsyncTransport`) with SSRF IP pinning and bounded receive timeouts. | `^1.0.0-alpha.1` |
| **[php-arazzo/arazzo-protocol-rpc](packages/protocol-rpc)** | Protocol-Buffer RPC vertical slice: gRPC, gRPC-Web, Twirp, and Connect executors plus vendored `.proto` parser. | `^1.0.0-alpha.1` |
| **[php-arazzo/arazzo-protocol-soap](packages/protocol-soap)** | SOAP vertical slice: SOAP executor, `SoapResponseTransfer` mapper, and XSD response validator. | `^1.0.0-alpha.1` |
| **[php-arazzo/arazzo-cli](packages/cli)** | Standalone Symfony Console CLI (`vendor/bin/arazzo`): `validate`, `run`, `list-workflows`, `explain`, and `render` commands built on `ArazzoFactory`. | `^1.0.0-alpha.1` |

> **Note:** `php-arazzo/laravel-arazzo` has been extracted to its own repository at [`php-arazzo/laravel-arazzo`](https://github.com/PHP-Arazzo/laravel-arazzo). Use that repo for Laravel integration.
>
> **Modular Plugin & Validation Discovery:** Installing `php-arazzo/arazzo-document` standalone validates structural and referential Arazzo rules only. Expression & selector validation rules ship in `php-arazzo/arazzo-expression` (and WSDL/RPC step rules in `php-arazzo/arazzo-protocol-soap` / `php-arazzo/arazzo-protocol-rpc`) and are auto-discovered via `extra.arazzo.plugins` whenever installed. Installing `php-arazzo/arazzo-core` pulls in the default HTTP/OpenAPI stack (`contracts`, `document`, `expression`, `engine`, `sources`, `runner`, `protocol-http`) automatically; install `php-arazzo/arazzo-protocol-soap` or `php-arazzo/arazzo-protocol-rpc` to auto-enable SOAP or Protobuf/RPC workflows.

---

## 🚀 Features

- **Framework-agnostic core**: Works natively with any PSR-compliant PHP application (PSR-7, PSR-17, PSR-18, PSR-3, PSR-14, PSR-16, PSR-20).
- **Sub-workflow invocation**: Steps can reference and execute other workflows (`workflowId` steps).
- **Expression Resolution**: Dynamically resolves `$inputs`, `$steps`, `$response.body`, `$sourceDescriptions`, and custom variables using native RFC 9535 JSONPath, XPath, and JSON Pointer expressions.
- **Dependency Management**: Automatically resolves and guarantees step execution dependencies (`dependsOn`).
- **Success Criteria Evaluation**: Enforces criteria validation natively before proceeding to the next steps.
- **Sub-workflow outputs**: Child workflow outputs are exposed to parent `$steps.<childStepId>.outputs`.
- **Response schema validation**: Validates HTTP responses against OpenAPI response schemas (default `true`, opt-out per step via `x-strict-validation: false`).
- **Strict mode defaults**: Configurable strict validation default at the engine level.
- **Retry policies**: Configurable retry attempts with exponential backoff calculator.
- **Control flow**: Supports `onSuccess`/`onFailure` actions with `goto`, `retry`, and `end` semantics.
- **Cancellation and suspension**: Supports cancellation scopes and suspension/resumption via correlation.
- **Sub-step budgets**: Shared step budget across nested invocations and queue jobs.

---

## 💻 Installation & Quickstart

### Recommended: All-in-one (`php-arazzo/arazzo-core`)

Install the umbrella package to get the full HTTP/OpenAPI workflow stack with zero-config protocol discovery:

```bash
composer require php-arazzo/arazzo-core
```

```php
use Alama\Arazzo\Arazzo;
use RuntimeException;

$document = Arazzo::document()->load('workflow.arazzo.yaml');
$workflow = $document->firstWorkflow();

if ($workflow === null) {
    throw new RuntimeException('Document defines no workflows.');
}

$result = Arazzo::runner()->run(
    $document,
    $workflow->workflowId,
    ['username' => 'testuser', 'password' => 'secret'],
);

echo $result->status->value."\n"; // 'succeeded' or 'failed'
```

### Standalone / Modular Wiring (`Document::make()`, `Runner::make()`, `HttpProtocol::make()`)

If you prefer installing individual packages and wiring collaborators explicitly without auto-discovery:

```bash
composer require php-arazzo/arazzo-document php-arazzo/arazzo-sources php-arazzo/arazzo-runner php-arazzo/arazzo-protocol-http
```

```php
use Alama\Arazzo\Document\Document;
use Alama\Arazzo\Protocol\Http\HttpProtocol;
use Alama\Arazzo\Runner\Runner;
use Alama\Arazzo\Sources\Sources;
use GuzzleHttp\Client;
use GuzzleHttp\Psr7\HttpFactory;

$httpClient = new Client();
$httpFactory = new HttpFactory();

// 1. Load the Arazzo document
$document = Document::make()->load('workflow.arazzo.yaml');

// 2. Wire up source resolution and HTTP/OpenAPI protocol execution
$sources = Sources::make()->withHttpClient($httpClient, $httpFactory);
$http = HttpProtocol::make(
    httpClient: $httpClient,
    requestFactory: $httpFactory,
    sources: $sources,
);

// 3. Assemble the runner and execute a workflow
$runner = Runner::make()->withExecutor($http->executor());

$result = $runner->run(
    $document,
    'loginFlow',
    ['username' => 'testuser', 'password' => 'secret'],
);

if ($result->isSucceeded()) {
    var_dump($result->outputs);
}
```

### CLI Usage (`php-arazzo/arazzo-cli`)

```bash
composer require --dev php-arazzo/arazzo-cli

vendor/bin/arazzo validate workflow.arazzo.yaml
vendor/bin/arazzo list-workflows workflow.arazzo.yaml
vendor/bin/arazzo explain workflow.arazzo.yaml --workflow=loginFlow
vendor/bin/arazzo run workflow.arazzo.yaml --workflow=loginFlow --input='{"username":"testuser"}'
vendor/bin/arazzo render workflow.arazzo.yaml --format=mermaid
```

---

## 🛠 Usage Overview

*This is a high-level overview. Please consult the README in each individual package directory for detailed documentation.*

### Laravel Example

`php-arazzo/laravel-arazzo` is now maintained in its own repository at [`php-arazzo/laravel-arazzo`](https://github.com/PHP-Arazzo/laravel-arazzo).

### Document & Source Validation Example

Validating Arazzo workflows against declared OpenAPI sources without running side-effects:

```php
use Alama\Arazzo\Document\Document;
use Alama\Arazzo\Sources\Sources;
use GuzzleHttp\Client;
use GuzzleHttp\Psr7\HttpFactory;

$documentFacade = Document::make();
$sourcesFacade = Sources::make()->withHttpClient(new Client(), new HttpFactory());

// 1. Load the Arazzo document
$document = $documentFacade->load('examples/petstore/LoginAndRetrievePets.arazzo.yaml');

// 2. Fetch & index known operations from OpenAPI source descriptions
$knownOperations = $sourcesFacade->knownOperations($document);

// 3. Perform semantic & referential validation
$result = $documentFacade->validate($document, $knownOperations);

if (!$result->isValid()) {
    foreach ($result->errors as $error) {
        echo "[{$error->code}] {$error->message} at {$error->path}\n";
    }
    exit(1);
}

// 4. Validate runtime inputs against workflow schema before running
$inputResult = $documentFacade->validateInputs($document, 'loginUserRetrievePet', [
    'username' => 'testuser',
    'password' => 'password123',
]);

if (!$inputResult->isValid()) {
    echo "Input validation failed.\n";
    exit(1);
}

$validatedInputs = $inputResult->inputs;
```

For the full picture of what happens under the hood, see [`docs/architecture/`](docs/architecture) and [`packages/core/README.md`](packages/core).

---

## 🧪 Testing

We use [Pest PHP](https://pestphp.com/) for testing and [PHPStan](https://phpstan.org/) for static analysis.

Run all tests across the monorepo:
```bash
composer test
```

Run static analysis:
```bash
composer analyse
```

Baselines follow a strict policy — they may freeze style findings, never correctness ones.
See [`docs/BASELINE-POLICY.md`](docs/BASELINE-POLICY.md); `composer run check-baselines`
enforces it.

Format code:
```bash
composer format
```

For more advanced testing features via Make:
```bash
make verify
```

---

## 🤝 Contributing

We welcome contributions! Please see the issue tracker to report bugs, suggest features, or submit Pull Requests. Be sure to run `make verify` before submitting code to ensure it passes all style, static analysis, and testing requirements.

## 📄 License

The MIT License (MIT). Please see the [License File](LICENSE.md) for more information.

## 📡 Ecosystem feed — Digest

Daily **human-readable** poll of 54 github sources via `gh` (30 `OAI/*`, 4 `usearazzo/*`, 20 runners/validators/generators) — see `config/ecosystem/sources.json` + `config/ecosystem/sources.oai.json`.

> **Digest:** [`docs/ECOSYSTEM_FEED.md`](docs/ECOSYSTEM_FEED.md) — a bounded, evidence-first digest: **Act** (everything worth a decision, with links and what changed), the tracked **watchlist** status table, collapsed **peer releases**, the **meeting agenda**, and a one-line `suppressed:` count. Any contributor can open it without running a command.

> **Digest:** [`docs/ECOSYSTEM_FEED.md`](docs/ECOSYSTEM_FEED.md) (generated) · **State:** `storage/ecosystem-feed/state/`
* **Poll locally:** `composer ecosystem:poll:dry` (dry) / `composer ecosystem:poll` (commit) or `php scripts/ecosystem/poll.php --fixtures --dry-run`
* **Triage:** `php .agents/skills/ecosystem-triage/scripts/analyze.php --verbose` → `.scratch/ecosystem-triage/<date>.md` → `/to-tickets`
* **Workflow:** `.github/workflows/ecosystem-feed.yml` (`cron 17 6 * * *`, `workflow_dispatch` with `source` filter), `actions/cache` for ETags

All 54 sources polled via `gh api` (`gh` CLI) with `GITHUB_TOKEN` fallback — see `scripts/ecosystem/GhCli.php`.

## Conformance

`php-arazzo/arazzo-core` runs the **official OAI example corpus** through both its synchronous and queued adapters on every change. The current results live in [`docs/CONFORMANCE.md`](docs/CONFORMANCE.md); regenerate with `php scripts/generate-conformance-matrix.php`.

For beyond-spec extensions (`x-invoke`, `x-body`, etc.) and enforcing strict spec conformance via `--conformance`, see [`docs/EXTENSIONS.md`](docs/EXTENSIONS.md).

