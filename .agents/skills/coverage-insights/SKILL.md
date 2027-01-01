---
name: coverage-insights
description: Query Pest PHPUnit coverage (HTML) for human + agent consumption. Use when you need to know "what is covered?", "where are the gaps?", "is this file tested?", or to guide test writing. Parses packages/*/coverage-report/index.html + dashboard.html + per-file HTML. Supports --overview, --file, --hotspots, --uncovered, --dashboard with --json for agents. Generate fresh reports via Xdebug or PCOV.
---
> **Merged** — this skill is part of `falsification-testing`. Use `make coverage-pkg ARGS="<pkg>"` / `make coverage-query` or `php .agents/skills/coverage-insights/scripts/query-coverage.php`.

# Coverage Insights — Pest HTML

## When to use

- After `make coverage` / `make coverage-pkg ARGS="cli"` to answer "what is covered?"
- Before writing tests: `make coverage-hotspots` / `make coverage-query ARGS="--package cli --file Console/Run/RunExecutor.php"` to find gaps
- In CI or by an agent: `--json` returns machine-readable metrics
- When Pest reports `< 100%` and you need the exact uncovered lines

## Package context

Reports live (gitignored) per package under `packages/<pkg>/coverage-report/`:

```
packages/<pkg>/coverage-report/index.html       — total + per-directory
packages/<pkg>/coverage-report/dashboard.html   — insufficient coverage + risks
packages/<pkg>/coverage-report/<path>.php.html  — per-file line coverage (popin = covered, danger = uncovered)
```

### Drivers & Generation Requirements (PHPUnit 11+)

PHPUnit 11+ requires modern coverage drivers — either **Xdebug** or **PCOV** (legacy phpdbg is fallback only).

When profiling line coverage, exclude architectural reflection suites (`ArchTest` via `--exclude-group arch`) so reflection scans do not skew instrumentation timing.

Use the generator script (supports `--package <pkg>` across any of the 12 `packages/*` directories and auto-detects active Xdebug/PCOV, Homebrew PECL `pcov.so`, or Herd `xdebug-*.so` via temp `PHPRC`):

```bash
bash .agents/skills/coverage-insights/scripts/generate-coverage.sh --package cli --json
make coverage-pkg ARGS="cli"
```

Manual equivalent with Xdebug or PCOV:
```bash
XDEBUG_MODE=coverage vendor/bin/pest --coverage --exclude-group arch --coverage-html=packages/cli/coverage-report --coverage-clover=packages/cli/coverage.xml
php -d pcov.enabled=1 -d pcov.directory=packages/cli/src vendor/bin/pest --coverage --exclude-group arch --coverage-html=packages/cli/coverage-report --coverage-clover=packages/cli/coverage.xml
```

## Quick start

```bash
# Generate + summarize one package (e.g. cli, runner, document)
make coverage-pkg ARGS="cli"
make coverage-query ARGS="--package cli --overview"

# Lowest-coverage hotspots
make coverage-hotspots ARGS="--package cli --limit 10"

# Uncovered lines in one file
php .agents/skills/coverage-insights/scripts/query-coverage.php --package cli --uncovered --file Console/Run/RunExecutor.php --json
```

## Make targets

| Make | Equivalent |
|---|---|
| `make coverage` | `generate-coverage.sh --all` |
| `make coverage-pkg ARGS="<pkg>"` | `generate-coverage.sh --package <pkg>` |
| `make coverage-query ARGS="--overview --json"` | `query-coverage.php` |
| `make coverage-hotspots ARGS="--limit 10"` | `query-coverage.php --hotspots` |
| `make coverage-dashboard` | `query-coverage.php --dashboard` |

## Output contract

- `--json` returns `{"package":..., "total":{...}, "directories":[...], "hotspots":[...], "file":{...}, "uncovered":[...]}` with exit `0` on success, `1` if report missing, `2` usage.
