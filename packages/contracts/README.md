# php-arazzo/arazzo-contracts

Arazzo domain model, shared contracts, and state DTOs — the public interface layer every other package builds on.

[![PHP](https://img.shields.io/badge/PHP-^8.4-blue.svg)](https://www.php.net/)
[![License](https://img.shields.io/badge/License-MIT-blue.svg)](./LICENSE.md)

`arazzo-contracts` contains **no execution logic and no framework coupling**: just the shared interfaces, enums, value objects, and DTOs that `arazzo-document`, `arazzo-expression`, `arazzo-engine`, `arazzo-runner`, `arazzo-sources`, and the protocol packages all program against.

---

## Installation

```bash
composer require php-arazzo/arazzo-contracts
```

---

## Quickstart

The contracts package is consumed through its public interfaces and value objects rather than a single facade:

```php
use Alama\Arazzo\Contracts\Policy\Credential;
use Alama\Arazzo\Contracts\Policy\SourcePolicy;
use Alama\Arazzo\Contracts\Spec\Enum\ExecutionStatus;
use Alama\Arazzo\Contracts\Spec\Enum\SpecVersion;

$credential = Credential::apiKey('sk_live_...');

$policy = SourcePolicy::default()
    ->withServer('https://api.example.com')
    ->withCredential('api_key', $credential);

echo SpecVersion::V1_0->value;   // '1.0.0'
echo ExecutionStatus::Succeeded->value; // 'succeeded'
```

`Document::make()` (from `php-arazzo/arazzo-document`) implements `DocumentInterface` here, so you can type-hint the port instead of the concrete class:

```php
use Alama\Arazzo\Contracts\Interfaces\DocumentInterface;
use Alama\Arazzo\Document\Document;

$container->singleton(DocumentInterface::class, fn () => Document::make());
```

---

## Features & Usage

### 1. Domain model & DTOs

Typed, immutable objects describing an Arazzo document: `ArazzoDocument`, `Workflow`, `Step`, `SourceDescription`, `Info`, `Components`, `Parameter`, `OperationProtocol`, `StepState`, `StepStatus`, and `SpecVersion`.

### 2. Validation contracts

- `ValidationResult` — errors, warnings, and `isValid()` verdict from document validation.
- `ValidatorPolicy` — severities, strictness, and conformance mode.
- `ValidationRuleInterface` + `#[AsValidationRulePlugin]` — declarative rules auto-discovered from `extra.arazzo.plugins` (no manual wiring).
- `ErrorCollector` — accumulates `Error` / `Warning` instances during validation.

### 3. Policy & credentials

- `Credential::apiKey()`, `Credential::bearer()`, `Credential::basic()` — secret-redacting credentials bound to a source's security scheme.
- `SourcePolicy::default()` — per-source server, variables, and credentials.
- `ExecutionStatus` — `running`, `succeeded`, `failed`.

---

## Architecture Guarantees

- **Zero framework coupling**: no imports of `Illuminate`, `Symfony`, `Psr\Container`, or any DI container.
- **PHP 8.4+**: readonly classes, typed properties, enum-backed domain model.
- **Interface-first**: every entry point exposes a contract (`DocumentInterface`, `SourceResolverInterface`, `ExpressionInterface`, `OperationExecutorPluginInterface`, …) so packages remain swappable.

See [`CONTEXT.md`](./CONTEXT.md) for the domain glossary and [`docs/architecture/`](../../docs/architecture) for package maps.

## License

MIT — see [`LICENSE.md`](./LICENSE.md).
