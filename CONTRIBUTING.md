# Contributing to `php-arazzo`

Thank you for your interest in contributing to `php-arazzo`! This repository hosts the 11-package PHP monorepo for parsing, validating, and executing Arazzo specifications.

Please review our [Code of Conduct](CODE_OF_CONDUCT.md) before participating, and report security vulnerabilities privately via [SECURITY.md](SECURITY.md).

## Development Setup

### Prerequisites

- **PHP 8.4+** with `ext-dom` and `ext-libxml` enabled
- **Composer 2.x**
- **Git** (Windows contributors: see [`docs/WINDOWS.md`](docs/WINDOWS.md) for PHP 8.4 `PATH` and PowerShell setup)

### Install Dependencies

```bash
git clone https://github.com/PHP-Arazzo/php-arazzo.git
cd php-arazzo
composer install
```

Enable the repository pre-commit hooks so formatting and baseline checks run locally before every commit:

```bash
git config core.hooksPath .githooks
```

## Monorepo Layout

All 11 packages live under `packages/` and are wired via Composer path repositories:

- `packages/contracts` (`php-arazzo/arazzo-contracts`)
- `packages/document` (`php-arazzo/arazzo-document`)
- `packages/expression` (`php-arazzo/arazzo-expression`)
- `packages/sources` (`php-arazzo/arazzo-sources`)
- `packages/engine` (`php-arazzo/arazzo-engine`)
- `packages/runner` (`php-arazzo/arazzo-runner`)
- `packages/protocol-http` (`php-arazzo/arazzo-protocol-http`)
- `packages/protocol-mqtt` (`php-arazzo/arazzo-protocol-mqtt`)
- `packages/protocol-soap` (`php-arazzo/arazzo-protocol-soap`)
- `packages/protocol-rpc` (`php-arazzo/arazzo-protocol-rpc`)
- `packages/cli` (`php-arazzo/arazzo-cli`)
- `packages/core` (`php-arazzo/arazzo-core`)

For an architectural overview, start with [`docs/architecture/01-system-overview.md`](docs/architecture/01-system-overview.md).

## Quality Gates

Run fast targeted checks during development and ensure all quality gates pass before opening a pull request:

```bash
# Fast cross-package multi-protocol + CLI E2E smoke (~2s)
composer run test-e2e

# Full monorepo Pest suite in parallel (~18s)
composer run test-fast

# Repository scripts and documentation consistency tests
composer run test-scripts

# Static analysis (PHPStan across all 11 packages, or composer run analyse-<pkg>)
composer run analyse

# Design and codesize checks (PHPMD across all 11 packages)
composer run phpmd

# Code style formatting (Laravel Pint; use --test to check without modifying)
vendor/bin/pint
vendor/bin/pint --test

# Baseline policy compliance (ensures no correctness errors are silently suppressed)
composer run check-baselines
```

On hosts with GNU Make, `make verify` runs the full pre-push verification gate.

## Coding Standards

All code contributions must follow [`docs/CODING-STANDARDS.md`](docs/CODING-STANDARDS.md) and [`docs/BASELINE-POLICY.md`](docs/BASELINE-POLICY.md), including:

- Strict types (`declare(strict_types=1);`) in every PHP file
- Named domain exceptions with static factory methods instead of raw SPL exceptions
- PHPMD and PHPStan design ceilings (`CouplingBetweenObjects` <= 13, `ExcessiveClassComplexity` <= 50, `TooManyPublicMethods` <= 10, `NPathComplexity` <= 200)
- Facade seams (`::make()` + immutable `with*()` builders) and `@internal` annotations on non-public collaborators
- Zero new PHPStan or PHPMD baseline suppressions for correctness issues

## Branching, Commits & Pull Requests

1. **Branch from `main`** using a short descriptive name (for example, `fix/123-guard-ipv6-zone` or `feat/456-xpath-budget`).
2. **Use Conventional Commits** for commit messages and PR titles:
   - `feat(<package>): ...`
   - `fix(<package>): ...`
   - `docs: ...`
   - `refactor(<package>): ...`
   - `test(<package>): ...`
   - `chore: ...`
3. **Write tests first (TDD)** for bug fixes and new behavior, and include regression tests in the owning package's `tests/` directory.
4. **Link issues** in your PR description using `Closes #<issue-number>`.
5. **Regenerate docs if needed:** if you modify package architecture or public namespaces, run `composer run docs` and commit any updated files under `docs/generated/`.
6. **Keep PRs focused:** one concern per PR makes review faster and rollback safer.
