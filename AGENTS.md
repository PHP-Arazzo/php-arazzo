# Agent Guidelines

Guidance for autonomous AI agents and contributors developing in the `php-arazzo` monorepo (PHP 8.4+).

## 1. Verification & Quality Gates

```bash
composer run test-e2e         # Fast cross-package multi-protocol + CLI E2E smoke (~2s)
composer run test-fast        # Full monorepo Pest suite in parallel (~18s)
composer run test             # Full monorepo Pest suites sequentially (or composer run test-<pkg>)
composer run analyse          # Run PHPStan across all 11 packages (or composer run analyse-<pkg>)
composer run phpmd            # Run PHPMD across all 11 packages
composer run check-baselines  # Verify baseline policy compliance (no silent suppressions)
composer run format           # Format codebase with Laravel Pint
composer run docs             # Regenerate docs/generated/ architecture diagrams and API docs
```

- On hosts with GNU Make available, `make verify` runs the full pre-push gate.
- Enable pre-commit hooks with `git config core.hooksPath .githooks`.
- Yield immediately after backgrounding long-running commands and wait for reactive completion events.
- **Fast-First Feedback Loops:** Run fast package- or file-scoped checks first — `composer run phpmd` (or `vendor/bin/phpmd analyze packages/<pkg>/src --ruleset phpmd.xml --baseline-file phpmd.baseline.xml`), `composer run analyse-<pkg>`, and targeted Pest files (`vendor/bin/pest packages/<pkg>/tests/...`) — before invoking the full-monorepo `composer run test` sweep.
- **Slash-Named Repo Skills:** When the user invokes `/<name>`, read `.agents/skills/<name>/SKILL.md` directly (some skills set `disable-model-invocation: true` and are omitted from the auto-loaded skill catalog).

## 2. Context Pointers

- **Coding Standards & Design Ceilings:** [`docs/CODING-STANDARDS.md`](docs/CODING-STANDARDS.md) — single source of truth for PHPMD/PHPStan ceilings, domain exceptions, facade seams, and concrete DI.
- **Architecture Decision Records:** [`docs/adr/`](docs/adr/) for facade contracts, plugin attributes, and observability policies.
- **Baseline Policy:** [`docs/BASELINE-POLICY.md`](docs/BASELINE-POLICY.md).
- **Domain Glossary:** [`CONTEXT.md`](CONTEXT.md).
- **Windows / PowerShell Setup:** [`docs/WINDOWS.md`](docs/WINDOWS.md) for PHP 8.4 `PATH` setup, PowerShell 5.1 chaining, non-TTY `gh` output, and worktree `vendor/` bootstrap (`scripts/bootstrap-worktree.ps1`).
