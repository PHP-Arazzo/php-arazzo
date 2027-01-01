# ADR-023: Unified CLI Policy Configuration, Profiles, Precedence, and Dot-Path Overrides

## Status

Accepted

## Date

2026-12-31

## Issues

- #589 — `feat(cli): specify unified CLI configuration schema, discovery, precedence, and untrusted-CI safety`
- #738 — `feat(cli): implement unified CliConfigLoader, --profile presets, and --policy dot-path overrides per ADR-023`
- #736 — `fix(cli): render PreflightFailureException diagnostic details in arazzo run`

## Context

`php-arazzo` enforces explicit immutable `*Policy` value objects across its packages ([ADR-010](./ADR-010-monorepo-observability-and-policy-standards.md)): `ValidatorPolicy`, `DecodePolicy`, `YamlPolicy`, `FetchPolicy`, `ExecutionPolicy`, `RetryPolicy`, `SourcePolicy`, `HttpPolicy`, `SoapPolicy`, `RpcOutboundSafetyPolicy`, `AsyncApiPolicy`, and `MqttPolicy`. `ValidateConfigLoader` currently configures only `ValidatorPolicy`, leaving `arazzo run` unable to configure policies cleanly without custom PHP scripts or an explosion of flat CLI flags.

## Decision

1. **Unified Configuration File (`CliConfigLoader`):** Auto-discovers `arazzo.config.php` > `.arazzo.{yaml,yml,json}` > `arazzo.{yaml,yml,json}` (superseding the removed legacy `arazzo.validate.php`). PHP config accepts typed `CliConfig` or array; YAML/JSON supports `${ENV_VAR}` and `${ENV_VAR:-default}` interpolation. `--no-php-config` / `ARAZZO_PHP_CONFIG=false` disables PHP config execution in untrusted CI (warn on skip, fail exit `2` on explicit `-c file.php`).
2. **Built-In Profiles (`--profile <strict|local|ci>`):** Omitted `--profile` preserves `Policy::default()`. `strict` enables `NetworkPolicy::strict()` + `FetchPolicy::remoteOnly()`; `local` enables loopback/private networks across HTTP/SOAP/RPC/MQTT for Docker conformance harnesses; `ci` combines `strict` + `--no-php-config` + structured diagnostics + 3-tier exit codes (`0`/`1`/`2`).
3. **Repeatable Dot-Path Overrides (`--policy <section>.<field>=<value>`):** Discovered live via reflection 1:1 against policy `with<Field>` mutators with domain-enforced bounds; unknown keys or invalid types exit `2` before any network I/O.
4. **Deterministic Precedence (highest → lowest):** Explicit CLI flags & `--policy` > `ARAZZO_*` env vars > config file > `--profile` > `Policy::default()`.
5. **Multi-Format Outputs (`-f, --format <format[=file]>` & `--json`):** `arazzo run` (`stylish`, `json`, `junit`, `markdown`) and `arazzo validate` (`stylish`, `text`, `json`, `github-actions`, `junit`, `sarif`, `markdown`) select one stdout format (with `--json` shorthand) and write any number of report files guarded against overwriting input/config files (`OutputFileGuard`).

## Considered Options

- **Flat CLI flag per policy knob:** Rejected (50+ flags clutter `--help`).
- **YAML/JSON only:** Rejected (PHP/Laravel/Drupal teams benefit from typed `arazzo.config.php`, mitigated in untrusted CI via `--no-php-config`).
- **Default omitted `--profile` to `strict`:** Rejected as a surprise BC break for existing CLI callers.

## Consequences

- External conformance harnesses run `arazzo run <file> -w <id> -i @<inputs> --profile local --json` in one command.
- New protocol packages plug their `*Policy` into the unified schema with zero CLI flag bloat.

## Related

- Issue #585, #589, #590, #738
- [ADR-010](./ADR-010-monorepo-observability-and-policy-standards.md)
- [ADR-022](./ADR-022-multi-transport-asyncapi-and-protocol-mqtt.md)
