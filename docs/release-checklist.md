# Release Checklist

Run top-to-bottom before tagging a release of any `php-arazzo/*` package
(`cli`, `contracts`, `core`, `document`, `engine`, `expression`,
`protocol-http`, `protocol-mqtt`, `protocol-rpc`, `protocol-soap`, `runner`, `sources` — 12
publishable packages in total). Every gate must pass in the environment doing
the release; record any external prerequisite that is missing instead of
weakening the gate.

## 1. Behavior gates

```bash
composer test          # pest across all 11 packages
composer analyse       # phpstan for every package (baseline counts exact)
vendor/bin/pint --test
composer run check-baselines
bash scripts/smoke-install.sh
```

- [ ] All suites green; zero phpstan/pint/baseline findings.
- [ ] Conformance fixtures pass (`vendor/bin/pest packages/core/tests/Conformance`).
- [ ] Property tests green (`vendor/bin/pest packages/core/tests/Property`).

## 2. Compatibility review

- [ ] PHP version constraints unchanged or widened (`^8.4`).
- [ ] No new runtime dependency added to a package that belongs in another
      package (core stays framework-agnostic).
- [ ] Breaking changes listed under `### Changed` with **BREAKING** prefix
      in `CHANGELOG.md`, plus migration notes in the package's
      `UPGRADING.md`.

## 3. Documentation

- [ ] README quick starts execute against the current constructors
      (no stale signatures).
- [ ] New public classes have a one-line purpose statement in the package
      README or docs.
- [ ] `CHANGELOG.md` updated for every user-visible change since the last tag.

## 4. Clean installation smoke test

```bash
bash scripts/smoke-install.sh
```

- [ ] Script exits 0: all 11 packages install from a clean temporary
      Composer project via path repositories (`"symlink": false`), autoload,
      and run a minimal bootstrap snippet.

## 5. License & metadata

- [ ] `composer.json` `license`, `description`, `keywords` accurate.
- [ ] License headers/files present in every package.

## 6. Tagging

- [ ] Version bumped in root `composer.json` (`repositories[*].options.versions` pin for the package) and `composer.lock` refreshed via `composer update --lock` + `composer run check-lock`.
- [ ] Tag message references the CHANGELOG section.
- [ ] After push: the package is published and Packagist picks it up.
