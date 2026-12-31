# php-arazzo

Framework-agnostic PHP 8.4+ monorepo implementing the Arazzo 1.0/1.1/1.2 Specification (`php-arazzo/arazzo-*`; Laravel integration lives in `php-arazzo/laravel-arazzo`).

## Worktree Workflow

Use native git worktrees with local PHP 8.4+ (or Herd); `scripts/apptree` is optional for Docker-isolated runs:

```bash
git worktree add .worktrees/<branch> -b <branch>
cd .worktrees/<branch> && composer install
```

On Windows PowerShell, configure PHP 8.4 CLI binary resolution:
```powershell
$env:PATH = "C:\ProgramData\envkit\services\php\8.4.27;$env:PATH"
```

## Verification & Quality Gates

```bash
make verify                   # Pre-push gate: docs, pint --test, analyse, check-baselines, pest
composer run test             # Run all Pest suites (or composer run test-<pkg>)
composer run analyse          # Run PHPStan across all 13 packages
composer run check-baselines  # Enforce docs/BASELINE-POLICY.md (no correctness suppressions)
composer run format           # Format with Laravel Pint
composer run phpmd            # Run PHPMD against phpmd.xml + phpmd.baseline.xml
make phpmd                    # Run PHPMD via Makefile
```

## Context Pointers

- **Windows & agent setup:** consult [`docs/WINDOWS.md`](docs/WINDOWS.md) for worktree bootstrap, PowerShell chaining, and quoting; see [`AGENTS.md`](AGENTS.md) for reactive async execution and fast-first gates.
- **Writing or refactoring PHP:** follow [`docs/CODING-STANDARDS.md`](docs/CODING-STANDARDS.md) (domain exceptions with static factories, rich DTOs, symmetric decomposition, `@internal` collaborators).
- **Changing public seams, plugins, or observability:** consult [`docs/adr/`](docs/adr/) — facade seams (`ADR-006`, `ADR-007`, `ADR-009`), `As<Name>Plugin` + `src/Plugins/<Name>/` convention (`ADR-008`), observability tiers & `*Policy` VOs (`ADR-010`).
- **Moving or splitting classes:** update [`phpmd.baseline.xml`](phpmd.baseline.xml) (`make phpmd-baseline`) and `packages/*/phpstan-baseline.neon` (`make analyse-baseline`), governed by [`docs/BASELINE-POLICY.md`](docs/BASELINE-POLICY.md).
- **Changing namespaces, packages, or public APIs:** run [`scripts/generate-docs.php`](scripts/generate-docs.php) (`composer run docs`) to refresh `docs/generated/`.

## Monorepo Packages (`packages/`)

| Package | Architectural Role |
|---|---|
| `packages/contracts/` | Foundation DTOs, spec/state models, tracing/clock/policy ports |
| `packages/expression/` | Unified `Expression` facade: Arazzo expression lexer, parser, AST, selectors, criteria, interpolation, payload replacement |
| `packages/document/` | Arazzo document loading, parsing, validation, input schema validation |
| `packages/sources/` | Source fetching, inspection, and base OpenAPI/AsyncAPI normalization |
| `packages/engine/` | Step state machine, retry policy, execution pipeline, OTel adapter |
| `packages/protocol-asyncapi/` | Multi-transport AsyncAPI domain (`AsyncApiProtocol`), dual-mode `send`/`receive`, `AsyncTransportRegistry` |
| `packages/protocol-http/` | HTTP/OpenAPI executors, normalizers, `HttpAsyncTransport`, response validation |
| `packages/protocol-mqtt/` | Zero-vendor pure-PHP MQTT 3.1.1 `AsyncTransportPlugin` with SSRF pinning |
| `packages/protocol-rpc/` | gRPC, gRPC-Web, Twirp, and Connect protocol vertical slice |
| `packages/protocol-soap/` | WSDL normalization, SOAP executor, response mapper, and XSD response validator |
| `packages/runner/` | Sync (`Runner`) and durable (`AsyncRunner`) workflow execution facades |
| `packages/cli/` | `arazzo` CLI binary (`run`, `validate`, `list-workflows`, `explain`, `render`) |
| `packages/core/` | Composition root (`Arazzo`, `ArazzoFactory`, `arazzo()`), arch/conformance/E2E tests, PHPStan rules |
