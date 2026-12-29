# Upgrading `php-arazzo/arazzo-core`

## Installing `php-arazzo/arazzo-core`

`php-arazzo/arazzo-core` is the framework-agnostic umbrella package for the `php-arazzo/*` ecosystem. Install it with:

```bash
composer require php-arazzo/arazzo-core:^1.0@alpha
```

Requires **PHP `^8.4`** (`ext-dom`, `ext-libxml`). No framework dependencies.

To enable optional SOAP or Protobuf/RPC workflows (auto-discovered via `extra.arazzo.plugins`), also install:

```bash
composer require php-arazzo/arazzo-protocol-soap php-arazzo/arazzo-protocol-rpc
```

For Laravel integration, install the standalone bridge from [`php-arazzo/laravel-arazzo`](https://github.com/PHP-Arazzo/laravel-arazzo).

## Upgrading to `1.0.0-alpha` (`php-arazzo/*`)

### Package Rename & Modular Split

The monorepo packages are now published under the `php-arazzo/*` Composer vendor namespace across 11 modular packages (`php-arazzo/arazzo-contracts`, `arazzo-document`, `arazzo-expression`, `arazzo-sources`, `arazzo-engine`, `arazzo-runner`, `arazzo-protocol-http`, `arazzo-protocol-soap`, `arazzo-protocol-rpc`, `arazzo-cli`, and `arazzo-core`).

- Replace any pre-release `php-arazzo` umbrella dependency with `php-arazzo/arazzo-core:^1.0@alpha`.
- PHP namespaces remain under `Alama\Arazzo\*` (see [`README.md`](README.md) for current entry-point examples).
- Expression parsing and criteria evaluation are unified in `php-arazzo/arazzo-expression`; no separate evaluation package is required.

### Entry-Point Facades

Use the `Arazzo` facade, the `arazzo()` helper, or explicit `::make()` package facades instead of internal constructors:

```php
use Alama\Arazzo\Arazzo;

$document = Arazzo::document()->load(__DIR__.'/workflow.arazzo.yaml');
$result = Arazzo::runner()->run($document, 'loginFlow', ['username' => 'alice']);
```

### Strict Response Schema Validation by Default

HTTP response-schema validation is enabled by default. Workflows whose upstream APIs return payloads that diverge from their declared OpenAPI schemas fail with category `schema` unless:

- The step opts out with `x-strict-validation: false`, or
- The caller configures `strictValidationDefault: false` on the HTTP protocol/runner wiring.

### Security Policy Defaults

Outbound HTTP, SOAP, RPC, and source fetchers enforce SSRF protections (blocking private/loopback/link-local hosts, stripping IPv6 zone IDs, rejecting octal IPv4), YAML decoding caps (`YamlPolicy`), XML external-entity protection, and PCRE/XPath/JSONPath resource budgets by default. Review [`../../SECURITY.md`](../../SECURITY.md) and [`../../CHANGELOG.md`](../../CHANGELOG.md) for policy configuration details.
