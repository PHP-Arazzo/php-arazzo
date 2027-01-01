# Agent & Contributor Guidelines (`php-arazzo`)

Framework-agnostic PHP 8.4+ monorepo implementing Arazzo 1.0/1.1/1.2. **Single source of truth** for all agent and developer instructions (`CLAUDE.md` points here).

## 1. Worktree & Runtime Setup

- Use native git worktrees (`git worktree add .worktrees/<branch> -b <branch> && composer install`); after adding or moving PSR-4 classes in a bootstrapped worktree, run `composer dump-autoload` if newly created classes are not found.
- Remotes use **SSH** (do not switch remotes to HTTPS; resolve SSH auth directly with 1Password agent or disable its agent override locally if needed).
- Windows PowerShell PHP 8.4 `PATH`: `$env:PATH = "C:\ProgramData\envkit\services\php\8.4.27;$env:PATH"`.
- Hooks: `git config core.hooksPath .githooks` (`ARAZZO_SKIP_DOCGEN=1` skips doc generation without bypassing checks via `--no-verify`).

## 2. Fast-First Feedback Loops & Gates

- **Inner loop:** run scoped gates first — `composer run phpmd-<pkg> && composer run analyse-<pkg> && composer run test-<pkg>` — before full-monorepo sweeps.
- Yield immediately after backgrounding long commands and wait for reactive completion events.
- Slash-named repo skills (`/<name>`): read `.agents/skills/<name>/SKILL.md` directly.

```bash
composer run test-e2e         # Fast cross-package multi-protocol + CLI E2E (~2s)
composer run test-fast        # Full monorepo Pest suite in parallel (~20s)
composer run test             # Full monorepo suites sequentially (or test-<pkg>)
composer run analyse          # PHPStan across all 13 packages (or analyse-<pkg>)
composer run phpmd            # PHPMD across all 13 packages (or phpmd-<pkg>)
composer run check-baselines  # Verify baseline policy compliance
composer run format           # Format with Laravel Pint
composer run docs             # Regenerate docs/generated/
make verify                   # Pre-push gate (docs, pint --test, analyse, baselines, pest)
make coverage-pkg ARGS="<pkg>" # Scoped PCOV/Xdebug HTML + clover coverage for one package
```

## 3. Context Pointers

- **Coding standards & ceilings:** [`docs/CODING-STANDARDS.md`](docs/CODING-STANDARDS.md) (PHPMD/PHPStan limits, domain exceptions, facade seams, `@internal` collaborators).
- **ADRs:** [`docs/adr/`](docs/adr/) (facade contracts `ADR-006`/`007`/`009`, plugins `ADR-008`, policy/observability `ADR-010`, unified CLI config `ADR-023`).
- **Baselines & docs:** [`docs/BASELINE-POLICY.md`](docs/BASELINE-POLICY.md), `phpmd.baseline.xml`, `packages/*/phpstan-baseline.neon`, `scripts/generate-docs.php`.
- **Domain glossary:** [`CONTEXT.md`](CONTEXT.md).
- **Windows / PowerShell:** [`docs/WINDOWS.md`](docs/WINDOWS.md) (`bootstrap-worktree.ps1`, quoting, `GH_PAGER`).

## 4. Monorepo Packages (`packages/`)

| Package | Role |
|---|---|
| `packages/contracts/` | Foundation DTOs, spec/state models, tracing/clock/policy ports |
| `packages/expression/` | Lexer, parser, AST, selectors, criteria, interpolation, replacements |
| `packages/document/` | Arazzo document loading, parsing, validation, input schema validation |
| `packages/sources/` | Source fetching, inspection, OpenAPI/AsyncAPI normalization |
| `packages/engine/` | Step state machine, retry policy, execution pipeline, OTel adapter |
| `packages/protocol-asyncapi/` | AsyncAPI dual-mode `send`/`receive`, `AsyncTransportRegistry` |
| `packages/protocol-http/` | HTTP/OpenAPI executors, normalizers, `HttpAsyncTransport`, safety policies |
| `packages/protocol-mqtt/` | MQTT 3.1.1 async transport plugin, SSRF-pinned broker connections, bounded receive |
| `packages/protocol-rpc/` | gRPC, gRPC-Web, Twirp, Connect protocol slice |
| `packages/protocol-soap/` | WSDL normalization, SOAP executor, XSD response validator |
| `packages/runner/` | Sync (`Runner`) and durable (`AsyncRunner`) workflow execution facades |
| `packages/cli/` | `arazzo` CLI binary (`run`, `validate`, `list-workflows`, `explain`, `render`) |
| `packages/core/` | Composition root (`Arazzo`, `ArazzoFactory`, `arazzo()`), arch/E2E tests, PHPStan rules |
