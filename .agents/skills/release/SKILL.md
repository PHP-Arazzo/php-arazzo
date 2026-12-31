---
name: release
description: Prepare a release of any php-arazzo/* package — gates, version bump, changelog promotion. Use when cutting/tagging a release or bumping a package version.
---

# Release

Wraps the discipline in `docs/release-checklist.md` into one deterministic step: the script runs the behavior gates, refuses a dirty tree (outside `--dry-run`), bumps a `php-arazzo/*` package's version pin in the root `composer.json` (`repositories[*].options.versions`), and promotes `CHANGELOG.md`'s `[Unreleased]` section to a dated release heading. It never tags or pushes.

Package `composer.json` files carry no static `"version"` key (per #518); the version lives as the `options.versions` pin in root `composer.json`. After bumping the pin, refresh `composer.lock` with `composer update --lock` and verify manifest alignment with `composer run check-lock`. Composer prefers the pin over a declared version, and `tests/scripts/ComposerLockWiringTest.php` fails when a package has both.

## Step 1 — Fill the changelog first

The script promotes what is already written. Ensure every user-visible change since the last release sits under `## [Unreleased]` with **BREAKING** prefixed where needed — an empty section means nothing to ship.

## Step 2 — Run

```bash
bash .agents/skills/release/scripts/release.sh <package> <x.y.z[-suffix]>
```

- Gates (pint → phpstan → pest) run by default; `--no-gates` is only for rehearsing on a WIP tree.
- `--dry-run` previews both edits without writing.

## Step 3 — Finish manually

The printed checklist covers what stays human: `bash scripts/smoke-install.sh`, review checklist sections 2–5 (compatibility, docs, license), commit, then tag with the suggested `{package}/{version}` form so subtree splits can key off it.

Completion criterion: version bumped + changelog promoted on a clean gated tree, and the smoke-install script has exited 0 before the tag is cut.
