# Investigation — Public Release QA Readiness Audit (Reconciled Status Ledger)

- **Original Audit Date:** 2026-11-28 (Anchor: `4b8014d0e909768898d92833dd4ebc3456417175`)
- **Last Reconciled:** 2026-12-16
- **Focus:** `general` · `security` · `conformance` · `architecture` · **Depth:** `deep`
- **Owner:** `arazzo-detective`
- **Current HEAD Anchor:** `ca72149f` (`main`, synced with `origin/main` — includes merged PRs `#604`, `#608`–`#628`, `#630`)
- **Question:** From an intensive QA perspective, what concrete blockers, bugs, security vulnerabilities, conformance defects, and packaging/release/DX gaps prevent releasing `php-arazzo` to the public on Packagist — and how does the original 67-item QA catalog reconcile against the current 11-package codebase and GitHub issues `#491–#565`, `#605–#607`?

> **Executive Verdict: STILL NOT READY FOR PUBLIC RELEASE — MAJOR PROGRESS ON SECURITY & VALIDATION (Tier 1 / Empirical).**
> Across the **11 packages**, all **67 cataloged QA findings** from the 2026-11-28 audit *(25 Critical, 32 High, 10 Medium)* are tracked in GitHub epics `#491–#496` and issues `#497–#565`, `#605–#607`. Following Waves 1–4 (22 merged fix PRs since `b66560e9`):
>
> **Reconciled Progress at `ca72149f` (67 total):**
> - **32 RESOLVED** (`47.8%` — **15 Critical**, 15 High, 2 Medium) — up from 12 on 2026-12-13.
> - **8 PARTIAL** (**4 Critical**, 3 High, 1 Medium).
> - **27 OPEN** (**6 Critical**, 14 High, 7 Medium).
> - **Remaining Unresolved Items:** **35 findings** (down from 55), including **10 Critical** blockers (6 fully open + 4 partial; down from 22 Critical).
> - **Live Verification Alert (New on 2026-12-16):** While **10 of 11 Security items** are now fully resolved and all 16 child stories of Epic `#491` are closed on GitHub, live PHP 8.4.27 runs on macOS/Darwin surfaced a **real octal IPv4 SSRF bypass (`0177.0.0.1`)** in both `SoapNetworkMatcher::isNonCanonicalIpv4()` (`#504` / PR `#625`) and `RpcIpNetworkMatcher::isNonCanonicalIpv4()` (`#505` / PR `#626`) caused by Darwin `inet_pton('0177.0.0.1')` returning public `177.0.0.1`, plus **10 macOS Herd/Valet test failures** where `*.test` hostnames (`rpc.test`, `tags.test`) resolve to `127.0.0.1`. Keep Epic `#491` open until the octal IPv4 bypass is patched.

---

## Epistemic Tier Summary

| Claim | Tier | Anchor |
| --- | --- | --- |
| PHPStan passes across all 11 packages (0 errors), PHPMD passes (672 files), Pint passes, baseline policy passes, `check-lock` passes, and conformance manifest is in sync at `ca72149f` | T1 | `composer run analyse`, `phpmd`, `vendor/bin/pint --test`, `check-baselines`, `check-lock`, `check-conformance-manifest.php` → exit 0 |
| `composer run test-fast` runs `2,969` tests (`2,954 passed`, `15 failed`, `3 deprecated`, `2 notices`, `3 skipped`, `11,398 assertions` on macOS Herd host); all 15 failures trace to 2 live defects: (a) 5 failures from Darwin `inet_pton('0177.0.0.1')` octal IPv4 bypass in `protocol-soap`/`protocol-rpc`; (b) 10 failures from `*.test` resolving to `127.0.0.1` via Herd dnsmasq | T1 | Live `composer run test-fast` & `composer run test-e2e` on macOS / PHP 8.4.27 at `ca72149f` |
| **10 of 11 Security & DoS findings are fully RESOLVED** (`SEC-01`–`SEC-06`, `SEC-08`–`SEC-11`), leaving only **`SEC-07` (`PARTIAL`)** due to the Darwin `inet_pton('0177.0.0.1')` octal IPv4 regression in `SoapNetworkMatcher.php:76` & `RpcIpNetworkMatcher.php:75` | T1 | Live PHP 8.4.27 probe (`HTTP 0177.0.0.1: true`, `SOAP: false`, `RPC: false`, `inet_ntop(inet_pton('0177.0.0.1')) === '177.0.0.1'`) + direct reads of PRs `#609`–`#618`, `#622`, `#625`–`#628` |
| **Document & Validation layer (`§4.4`) is 9/11 RESOLVED** (0 fully open; only `DEE-03` literal `$USD` & `DEE-09` `PluginManifestScanner` remain); PR `#612` (`#499`) also fixed the `YamlSecurityScanner` block-scalar half of `DEE-09` | T1 | Live PHP 8.4.27 probe (`description: \|\n  Use *bold* and !important` → PASSED) + PRs `#608`, `#612`, `#616`, `#620`, `#621` |
| **Licensing (`PKG-04` / `#514`), Dependency Completeness (`PKG-02` / `#512`), Unused Dep Hygiene (`PKG-12` / `#522`), and `document`/`sources` READMEs (`DX-02` / `#560`) are RESOLVED**; 11/11 packages now ship valid MIT `LICENSE.md`, and `sources/Inspection` test density jumped from `0%` to `100%` | T1 | Direct file inventory (11/11 `LICENSE.md`), `docs/generated/coverage-risk.md`, PRs `#604`, `#615`, `#623`, `#624` |
| **Remaining Packagist & GA blockers (6 open + 4 partial Critical):** `@dev` constraints (`PKG-01`), `phpstan/rules/` prod autoload leak (`PKG-03`), 0 subtree-split workflows (`PKG-05`), `SourcePolicyResolver` `{...}` regex (`RUN-01`), sync `retryAfter` (`RUN-02`), backward `goto` (`RUN-03`), `StepExecutionWorker` parity (`RUN-06`), Connect/Twirp/gRPC-Web (`PRO-01`), root `README.md` (`DX-01`), and `SEC-07` octal IPv4 bypass | T1 | Direct reads at `ca72149f` (`SourcePolicyResolver.php:72`, `packages/*/composer.json`, `.github/workflows/`, `README.md`) |
| GitHub milestone backlog dropped to **57 open milestone issues** (`170` total open issues across repo): MS `#3` (`Document & Validation`) has only **2 open stories** (`#539`, `#545`), MS `#4` has 13, MS `#5` has 20, MS `#2` has 21 | T2 | Live `gh api repos/PHP-Arazzo/php-arazzo/milestones` & `gh issue list --state all` (2026-12-16) |

---

## 1. Ontological Map

Monorepo inventory reconciled at `ca72149f` (PHP `^8.4`, **11 packages** under `packages/`, **672 PHP source files** scanned by PHPMD, **434 `*Test.php` files** / **2,969 Pest tests** / **11,398 assertions**, **170 open GitHub issues**, **6 open Dependabot PRs**):

- **Major Architectural & Hardening Changes Since 2026-12-13 (`b66560e9` → `ca72149f`):**
  - **Security Epic `#491` wave:** `ValidateCommand` auto-`require` removed (`#611`), `Validator::validateInputs()` hardened with `DenyingUriRetriever` + `InputsSchemaValidator` (`#616`), `YamlSecurityScanner` rewritten with stateful `YamlLexicalStripper`/`YamlTokenScanner`/`YamlBlockScalarScanner` (`#612`), `HostResolver` IPv6 `/etc/hosts` + `NetworkPolicy::$blockUnresolvable` + `GuzzleHandlerInspector` IP pinning (`#622`), `SafeHttpDispatcher` fail-closed non-Guzzle limits & `TransferPolicy::withAllowUnsafeClient()` (`#613`), `OpenApiDocumentLoader` hardened with `InternalOnlyReferenceContext` (`#614`), `XsdResponseValidator` denying libxml entity loader (`#609`), `AsyncApiStepExecutor` routed through `SafeHttpDispatcher` (`#627`), `SoapOperationExecutor` & `RpcOperationExecutor` SSRF guards + parameter URL override removal (`#625`, `#626`), `RpcMessageCodec` varint/OOB bounds (`#610`), `DefaultOpenApiExecutor`/`HttpStepPipeline` pre-credential request capture + `RequestCredentialRedactor` (`#628`), and `FileStateStore`/`FileLockStrategy` atomic writes & lock hardening (`#618`).
  - **Core Runtime, Expression, Sources & Packaging:** `skippedSteps` preserved across all 11 `ExecutionContext` mutators, merged in `WorkflowEngine::applyGoto()`, preserved in `WorkerStateSynchronizer`, and filtered in `DependencyAnalyzer` (`#619`); `PayloadReplacer` rewritten with `JsonPathMutator`/`XpathPayloadMutator`/`ArrayDomBuilder` (`#621`); `ExpressionWalker`, case-insensitive headers, JSON Pointer segments, and chained accessors fixed (`#608`); `StepParameterInValidRule` 1.1 `querystring`, `Loader` pre-read `maxBytes`, `ValueParser` Selector narrowing (`#620`); `HttpFetcher` RFC 3986 `UriReferenceResolver` + raw WSDL/Protobuf pipeline + `SourceInspectorTest` (`#615`); Proto3 packed repeated / 64-bit `zigzagDecode` / `fixed32`/`64` (`#617`); unused production deps removed & PSR-7/Guzzle aligned (`#604`); MIT `LICENSE.md` shipped across root & all 11 packages (`#623`); `document` & `sources` READMEs fixed with automated execution tests (`#624`).
- **Package Topology (`packages/*/composer.json` — 11 packages, 11/11 ship `LICENSE.md`):**
  - `php-arazzo/arazzo-contracts` (`packages/contracts`, 158 src / 50 test files, no README, `LICENSE.md` ✓)
  - `php-arazzo/arazzo-document` (`packages/document`, 107 src / 111 test files, README ✓, `LICENSE.md` ✓, **60** `#[AsValidationRulePlugin]` rules)
  - `php-arazzo/arazzo-expression` (`packages/expression`, 122 src / 59 test files, no README, `LICENSE.md` ✓)
  - `php-arazzo/arazzo-engine` (`packages/engine`, 46 src / 18 test files, no README, `LICENSE.md` ✓)
  - `php-arazzo/arazzo-sources` (`packages/sources`, 46 src / 21 test files, README ✓, `LICENSE.md` ✓; `sources/Inspection` now **100% test density**)
  - `php-arazzo/arazzo-runner` (`packages/runner`, 68 src / 61 test files, README ✓, `LICENSE.md` ✓)
  - `php-arazzo/arazzo-protocol-http` (`packages/protocol-http`, 44 src / 25 test files, no README, `LICENSE.md` ✓)
  - `php-arazzo/arazzo-protocol-soap` (`packages/protocol-soap`, 25 src / 14 test files, no README, `LICENSE.md` ✓)
  - `php-arazzo/arazzo-protocol-rpc` (`packages/protocol-rpc`, 30 src / 14 test files, no README, `LICENSE.md` ✓)
  - `php-arazzo/arazzo-cli` (`packages/cli`, 23 src / 15 test files, README ✓, `LICENSE.md` ✓)
  - `php-arazzo/arazzo-core` (`packages/core`, 3 src / 46 test files, README ✓, UPGRADING.md, `LICENSE.md` ✓)
- **Key Remaining Unresolved Seams:**
  - `packages/protocol-soap/src/Execution/SoapNetworkMatcher.php:71-78` & `packages/protocol-rpc/src/Execution/RpcIpNetworkMatcher.php:70-77` (`@inet_pton()` accepts octal `0177.0.0.1` as `177.0.0.1` on macOS/BSD)
  - `packages/runner/src/Execution/SourcePolicyResolver.php:72` (expanded to `rpcMethod`/`operationName`/`channelPath` in PR `#626`, still lacks leading `\{?` for braced `{$sourceDescriptions.billing.url}#/...`)
  - `packages/core/composer.json:54` (`Arazzo\PHPStan\Rules\` still in production `autoload`)
  - `tests/scripts/ComposerLockWiringTest.php:90` (`str_starts_with($name, 'alama/')` still skips all 11 `php-arazzo/*` packages)
  - `packages/core/tests/Architecture/CoreIsFrameworkAgnosticTest.php:5-27` (still scans only `packages/core/src/`, missing the other 10 packages)
  - `.github/workflows/` (0 subtree-split/release workflows) & `monorepo-builder.php:1-16` (0 release workers)

---

## 2. Source Reliability Map

| Fact | Rank | Source |
| --- | --- | --- |
| PHPStan (11/11 packages), PHPMD (672 files), Pint (`passed`), `check-baselines` (0 violations), `check-lock`, and `check-conformance-manifest.php` all pass at `ca72149f` | 1 | Live CLI execution on macOS / PHP 8.4.27 (2026-12-16) |
| `composer run test-fast` ran `2,969` tests (`2,954 passed`, `15 failed`, `3 deprecated`, `2 notices`, `3 skipped`, `11,398 assertions`); `test-e2e` ran `6 passed / 6 failed` — all 15 failures live-diagnosed to (a) Darwin `inet_pton('0177.0.0.1')` → `'177.0.0.1'` in SOAP/RPC guards (5 failures) and (b) Herd `*.test` → `127.0.0.1` DNS resolution (10 failures) | 1 | Live CLI execution (`composer run test-fast`, `composer run test-e2e`, `php -r` probe) on macOS / PHP 8.4.27 (2026-12-16) |
| Live PHP 8.4.27 probes confirm `IpNetworkMatcher::isNonCanonicalIpv4('0177.0.0.1') === true` vs `SoapNetworkMatcher`/`RpcIpNetworkMatcher === false`, and `YamlSecurityScanner` block scalar `*bold*`/`!important` now PASSES (fixed by PR `#612`) | 1 | Live PHP 8.4.27 execution against `vendor/autoload.php` at `ca72149f` |
| Package inventory (`11` packages, `672` src files, `434` test files, `11/11` `LICENSE.md`, `60` validation rules, `sources/Inspection` 100% test density) and `SourcePolicyResolver.php:72` unbraced regex | 1 | Direct file inspection & filesystem inventory at `ca72149f` |
| GitHub issue/PR/milestone states (`38 CLOSED`, `40 OPEN` across `#491–#565`, `#605–#607`; 0 open non-Dependabot PRs; MS `#3` at 3 open [epic `#494` + 2 stories]) | 2 | Live `gh issue list`, `gh pr list`, `gh api repos/.../milestones` (2026-12-16) |

---

## 3. Justification Chain (Key Claims, Priors → Evidence → Posteriors & Falsifiers)

### Claim 1 — Security & DoS hardening is 91% resolved (10/11), with one newly discovered macOS/BSD octal IPv4 regression keeping Epic `#491` open
- **Prior:** High — all 16 child stories of Epic `#491` (`#497`–`#510`, `#605`, `#606`) were closed on GitHub with green Windows/Linux CI suites, suggesting Security Epic `#491` was 100% done.
- **Evidence:** Direct live execution on macOS / PHP 8.4.27 at `ca72149f`:
  1. **Confirmed resolved (10/11):** `SEC-01` (`#497`), `SEC-02` (`#498`), `SEC-03` (`#499`), `SEC-04` (`#500`+`#606`), `SEC-05` (`#501`), `SEC-06` (`#502`), `SEC-08` (`#506`+`#507`), `SEC-09` (`#508`), `SEC-10` (`#509`+`#605`), `SEC-11` (`#510`), plus AsyncAPI half of `SEC-07` (`#503`).
  2. **Confirmed live regression (`SEC-07` SOAP/RPC):** `SoapNetworkMatcher.php:76` and `RpcIpNetworkMatcher.php:75` check `@inet_pton($normalized) === false` instead of rejecting leading-zero octets (unlike `protocol-http`'s `filter_var($normalized, FILTER_VALIDATE_IP) === false`). On macOS/Darwin BSD libc, `inet_ntop(inet_pton('0177.0.0.1'))` returns `'177.0.0.1'` (a public IP!), so both SOAP and RPC guards return `isNonCanonicalIpv4('0177.0.0.1') === false` and **allow `http://0177.0.0.1/` past the SSRF guard** (causing 5 live Pest failures on macOS).
- **Posterior:** **Very High (T1)** → Fact: security posture improved dramatically (every default-path RCE, XXE, alias-bomb, HTTP SSRF, varint DoS, and credential leak is closed), but a small cross-platform octal-IPv4 patch in SOAP & RPC is required before closing Epic `#491`.
- **Falsifier:** Would be falsified if `SoapNetworkMatcher::isNonCanonicalIpv4('0177.0.0.1')` and `RpcIpNetworkMatcher::isNonCanonicalIpv4('0177.0.0.1')` returned `true` on Darwin; live probe returned `false` for both.

### Claim 2 — Document & Validation (`§4.4`) is nearly complete (9/11 resolved), leaving Packaging (`§4.2`), Runner Control Flow (`§4.3`), and SOAP/RPC Interop (`§4.5`) as the dominant release blockers
- **Prior:** Medium — 22 PRs landed across all domains since `b66560e9`.
- **Evidence:** Direct status reconciliation across all 67 items at `ca72149f`:
  1. **Document & Expression (`§4.4`):** 9/11 resolved (`DEE-01`, `02`, `04`, `05`, `06`, `07`, `08`, `10`, `11`), 0 fully open, only 2 partial (`DEE-03` literal `$USD` in `Expression::resolveValue()`, `DEE-09` `PluginManifestScanner` ordering/regex — its YAML block-scalar half was fixed by PR `#612`). Milestone `#3` needs only `#539` & `#545` to close 100%.
  2. **Packagist / Release (`§4.2`):** Licensing (`PKG-04`), runtime deps (`PKG-02`), `@test-evaluation` (`PKG-06`), and unused deps (`PKG-12`) are resolved, but `@dev` constraints (`PKG-01`), `phpstan/rules/` autoload leak (`PKG-03`), 0 subtree-split workflows (`PKG-05`), relative `repositories` (`PKG-07`), static `"version"` (`PKG-08`), broken release scripts (`PKG-09`), missing `SECURITY.md`/`CONTRIBUTING.md` (`PKG-10`), and CI/arch-test gaps (`PKG-11`) still block any Packagist publish.
  3. **Runtime & Protocols (`§4.3`, `§4.5`):** `RUN-04` (`#529`), `RUN-05` (`#530`), `PRO-02`–`04` (`#549`–`#551`), and `PRO-08` (`#555`) are resolved, but `RUN-01`–`03`, `RUN-06`–`12`, `PRO-01`, `PRO-05`–`07`, `PRO-09`–`11`, and root `README.md` (`DX-01`) remain open GA blockers.
- **Posterior:** **Very High (T1)** → Fact: closing Milestone `#3` takes just 2 small PRs, after which engineering effort concentrates squarely on Runner control flow, SOAP/RPC wire interop, and Packagist release automation.
- **Falsifier:** Would be falsified if `@dev` constraints, `SourcePolicyResolver` braced regex, or subtree-split workflows had landed on `main`; direct inspection at `ca72149f` confirmed none have.

---

## 4. Failure Modes Detected — Reconciled 67-Item QA Catalog (`ca72149f`)

> Status legend: **`RESOLVED`** (verified fixed at `ca72149f`) · **`PARTIAL`** (partially fixed; remaining gap cited) · **`OPEN`** (still broken as described).

### 4.1 Security & Denial of Service (11 Items — 10 Resolved, 1 Partial, 0 Open)

| ID | Sev | Status | GH Issue / PR | Package | Current Anchor (`file:line`) | Current State / Impact |
|---|---|---|---|---|---|---|
| **SEC-01** | **CRITICAL** | **`RESOLVED`** | `#497` (CLOSED, PR `#611`) | `cli` | `ValidateCommand.php`; `ValidateConfigLoader.php` | **Resolved:** Removed implicit `arazzo.validate.php` discovery/auto-`require`; explicit `--config` preserved. |
| **SEC-02** | **CRITICAL** | **`RESOLVED`** | `#498` (CLOSED, PR `#616`) | `document` | `Validator.php`; `InputsSchemaValidator.php`; `DenyingUriRetriever.php` | **Resolved:** `DenyingUriRetriever` blocks `file://`/`http://`/`phar://` `$ref` reads in `validateInputs()`. |
| **SEC-03** | **CRITICAL** | **`RESOLVED`** | `#499` (CLOSED, PR `#612`) | `document` | `YamlSecurityScanner.php`; `YamlLexicalStripper.php`; `YamlTokenScanner.php`; `YamlBlockScalarScanner.php` | **Resolved:** Stateful left-to-right YAML lexical scanner closes `# '` alias-bomb bypass and blocks verbatim `!<...>` / custom tags. |
| **SEC-04** | **CRITICAL** | **`RESOLVED`** | `#500` (PR `#600`); `#606` (CLOSED, PR `#622`) | `protocol-http` | `HostResolver.php`; `IpNetworkMatcher.php`; `NetworkPolicy.php`; `GuzzleHandlerInspector.php`; `SafeHttpDispatcher.php` | **Resolved:** Blocks `localhost`, non-canonical IPv4, IPv4-embedded IPv6/NAT64/6to4, resolves IPv6 OS hosts, adds `NetworkPolicy::$blockUnresolvable`, and enforces `CURLOPT_RESOLVE` IP pinning via `GuzzleHandlerInspector`. |
| **SEC-05** | **CRITICAL** | **`RESOLVED`** | `#501` (CLOSED, PR `#614`) | `protocol-http` | `OpenApiDocumentLoader.php`; `InternalOnlyReferenceContext.php` | **Resolved:** `InternalOnlyReferenceContext` blocks external `http://`/`file://`/`phar://` `$ref` fetches (`http.external_ref_blocked`) while preserving `#/...` refs. |
| **SEC-06** | **CRITICAL** | **`RESOLVED`** | `#502` (CLOSED, PR `#609`) | `protocol-soap` | `XsdResponseValidator.php` | **Resolved:** Denying `libxml_set_external_entity_loader()` installed around `schemaValidateSource()` and restored in `finally`. |
| **SEC-07** | **CRITICAL** | **`PARTIAL`** | `#503` (PR `#627`), `#504` (PR `#625`), `#505` (PR `#626`) *(all CLOSED — **drift!**)* | `protocol-http`, `soap`, `rpc` | `AsyncApiStepExecutor.php`; `SoapNetworkMatcher.php:71-78`; `RpcIpNetworkMatcher.php:70-77` | **Fixed:** `AsyncApiStepExecutor` routed through `SafeHttpDispatcher` (`#627`); SOAP/RPC removed untrusted `url`/`location`/`endpoint` overrides and added outbound SSRF guards (`#625`, `#626`). **Remains (macOS/BSD regression):** `SoapNetworkMatcher.php:76` & `RpcIpNetworkMatcher.php:75` use `@inet_pton($normalized) === false`, which on Darwin parses `0177.0.0.1` as public `177.0.0.1`, **allowing octal IPv4 `http://0177.0.0.1/` through both SSRF guards** (5 live Pest failures on macOS). |
| **SEC-08** | **CRITICAL** | **`RESOLVED`** | `#506` (PR `#571`); `#507` (CLOSED, PR `#610`) | `expression`, `protocol-rpc` | `SelectorSteps.php`; `RpcMessageCodec.php`; `RpcResponseTransferMapper.php` | **Resolved:** JSONPath slice step DoS (`#571`) and RPC varint 10-byte/EOF/negative-length DoS & uncaught `RpcCodecException` (`#610`) both fixed. |
| **SEC-09** | **HIGH** | **`RESOLVED`** | `#508` (CLOSED, PR `#628`) | `protocol-http` | `DefaultOpenApiExecutor.php`; `HttpStepPipeline.php`; `SourcePolicyApplicator.php`; `RequestCredentialRedactor.php` | **Resolved:** Captures request before credential injection, applies defense-in-depth redaction in `HttpStepPipeline`, and strips query-string secrets from logs and OTel `url.full`. |
| **SEC-10** | **HIGH** | **`RESOLVED`** | `#509` (PR `#602`); `#605` (CLOSED, PR `#613`) | `protocol-http` | `HttpProtocol.php`; `SafeHttpDispatcher.php`; `TransferPolicy.php` | **Resolved:** Default Guzzle timeouts enforced, non-Guzzle PSR-18 clients rejected fail-closed regardless of `$timeoutSeconds` unless `TransferPolicy::withAllowUnsafeClient(true)` is opted in, plus `3xx` redirect rejection. |
| **SEC-11** | **HIGH** | **`RESOLVED`** | `#510` (CLOSED, PR `#618`) | `engine` | `FileStateStore.php`; `FileLockStrategy.php`; `StateStoreException.php`; `LockException.php` | **Resolved:** Atomic writes, `0700`/`0600` permissions, collision-free encoded IDs, `StateStoreException` on corrupt JSON, re-entrancy guard, and lock cleanup. |

### 4.2 Packaging, Licensing, Release Pipeline & CI (15 Items — 4 Resolved, 2 Partial, 9 Open)

| ID | Sev | Status | GH Issue / PR | Scope | Current Anchor (`file:line`) | Current State / Impact |
|---|---|---|---|---|---|---|
| **PKG-01** | **CRITICAL** | `OPEN` | `#511` (OPEN) | 10 dependent pkgs | All 10 dependent `packages/*/composer.json` + `minimum-stability: dev` in all 11 | Unchanged. All inter-package `php-arazzo/arazzo-*` constraints remain `"@dev"`. |
| **PKG-02** | **CRITICAL** | **`RESOLVED`** | `#512` (CLOSED, PR `#596`) | 6 packages | `packages/*/composer.json`; `PackageDependencyCompletenessTest.php` | **Resolved:** All direct runtime deps & PHP extensions declared and enforced. |
| **PKG-03** | **CRITICAL** | `PARTIAL` | `#513` (OPEN) | `core` | `packages/core/src/{Arazzo.php,ArazzoFactory.php,functions.php}`; `packages/core/composer.json:54` | **Fixed:** `packages/core/src/` has 3 PHP files (`type: library` valid), requires `engine` & `protocol-http`, `suggest`s `rpc` & `soap`. **Remains:** `packages/core/composer.json:54` still leaks `"Arazzo\\PHPStan\\Rules\\": "phpstan/rules/"` in production `autoload`. |
| **PKG-04** | **CRITICAL** | **`RESOLVED`** | `#514` (CLOSED, PR `#623`) | Legal | `LICENSE.md`; all 11 `packages/*/LICENSE.md`; `PackageMetadataTest.php` | **Resolved (PR `#623`):** Real MIT copyright in root `LICENSE.md`, copied to all 11 packages, README links updated to `./LICENSE.md`, guarded by `PackageMetadataTest`. |
| **PKG-05** | **CRITICAL** | `OPEN` | `#515` (OPEN) | Release / CI | `.github/workflows/` (8 files); `monorepo-builder.php:1-16` | Unchanged. Zero subtree-split or Packagist release workflows; 0 release workers. |
| **PKG-06** | **CRITICAL** | **`RESOLVED`** | `#516` (CLOSED, PR `#570`) | Root `composer.json` / CI | `composer.json:145-181`; `.github/workflows/dependency-canary.yml:34` | **Resolved:** `evaluation` merged into `expression`, `@test-evaluation` removed, `#516` closed. |
| **PKG-07** | **HIGH** | `OPEN` | `#517` (OPEN) | `protocol-*` | `protocol-http/composer.json:14-35`; `protocol-rpc:17-38`; `protocol-soap:14-35` | Unchanged. Relative `"repositories"` path blocks remain in all 3 publishable protocol manifests. |
| **PKG-08** | **HIGH** | `OPEN` | `#518` (OPEN) | All 11 pkgs | All 11 `packages/*/composer.json` (`version` key) | Unchanged. Static `"version": "1.0.0-alpha.1"` remains in all 11 manifests. |
| **PKG-09** | **HIGH** | `OPEN` | `#519` (OPEN) | Release tooling | `release.sh:34`; `scripts/quality-gates.php:176-206`; `Makefile:27-239`; `docs/release-checklist.md`; `scripts/smoke-install.sh` | Unchanged. Still references deleted `packages/laravel` and old 2-package layout. *(Now unblocked by `#514` & `#516`; only `#511` remains blocking.)* |
| **PKG-10** | **HIGH** | `OPEN` | `#520` (OPEN) | Community / Security | Repo root; `CHANGELOG.md`; `packages/core/UPGRADING.md` | Unchanged. `SECURITY.md`, `CONTRIBUTING.md`, `CODE_OF_CONDUCT.md` missing; `CHANGELOG.md`/`UPGRADING.md` stale. |
| **PKG-11** | **HIGH** | `OPEN` | `#521` (OPEN) | CI / Tests | `.github/workflows/ci.yml:7-37`; `tests/scripts/ComposerLockWiringTest.php:90`; `CoreIsFrameworkAgnosticTest.php:5-27` | Unchanged. `ci.yml` `paths:` gaps, `alama/` filter in `ComposerLockWiringTest:90`, and 1-package scan in `CoreIsFrameworkAgnosticTest` remain. |
| **PKG-12** | **HIGH** | **`RESOLVED`** | `#522` (CLOSED, PR `#604`) | Manifests | `packages/*/composer.json`; `PackageDependencyCompletenessTest.php`; `ComposerLockWiringTest.php` | **Resolved (PR `#604`, synced on `main`):** Unused production deps removed, PSR-7/Guzzle aligned, bidirectional hygiene tests enforced. |
| **PKG-13** | **MEDIUM** | `OPEN` | `#523` (OPEN) | Manifests | Root `composer.json:2-3`; all 11 `packages/*/composer.json` & `phpstan.neon.dist` | Unchanged. Missing Packagist metadata, `.gitattributes`, `larastan` in non-Laravel `require-dev`, `autoload-dev` collisions, monorepo-relative `phpstan.neon.dist`. |
| **PKG-14** | **MEDIUM** | `OPEN` | `#524` (OPEN) | Repo root / Tests | Root tracked clutter files; `FakerOpenApiExecutor.php:68`; `phpunit.xml.dist:78` | Unchanged. 5 tracked root clutter files remain; test suite still emits 3 deprecations & 2 notices; `phpunit.xml.dist:78` masks deprecations. |
| **PKG-15** | **MEDIUM** | `PARTIAL` | `#525` (OPEN) | `cli` / `.githooks` | `packages/cli/src/Console/Application.php:26`; `.githooks/pre-commit:81` | **Fixed:** `generate-coverage.sh` removed. **Remains:** hardcoded `'1.0.0-alpha'` in `Application.php:26` and outdated baseline policy text in `.githooks/pre-commit:81`. |

### 4.3 Runtime, Control Flow, State & Sync/Async Parity (12 Items — 2 Resolved, 2 Partial, 8 Open)

| ID | Sev | Status | GH Issue / PR | Package | Current Anchor (`file:line`) | Current State / Impact |
|---|---|---|---|---|---|---|
| **RUN-01** | **CRITICAL** | `OPEN` | `#526` (OPEN) | `runner` | `packages/runner/src/Execution/SourcePolicyResolver.php:71-74` | PR `#626` expanded identifier scanning to `rpcMethod`/`operationName`/`channelPath`, **but line 72 regex `/^\$sourceDescriptions\.([^.#\/]+)(?:[.#\/]\|$)/` still lacks leading `\{?`**, so braced `{$sourceDescriptions.billing.url}#/paths/...` still returns `null`. |
| **RUN-02** | **CRITICAL** | `OPEN` | `#527` (OPEN) | `runner` | `packages/runner/src/Sync/WorkflowExecutor.php:324-339, 414-423` | Unchanged. Sync loop never sleeps on `$transition->delaySeconds` and hardcodes `null` on `StepRetriedEvent`. |
| **RUN-03** | **CRITICAL** | `OPEN` | `#528` (OPEN) | `runner` | `WorkflowNavigator.php:97-114`; `StepExecutionWorker.php:134-136` | Unchanged *(now unblocked by PR `#619` / `#529`)*. Backward `goto` terminates as `Succeeded` in Sync and stalls in Async. |
| **RUN-04** | **CRITICAL** | **`RESOLVED`** | `#529` (CLOSED, PR `#619`) | `contracts`, `engine`, `runner` | `ExecutionState.php`; `ExecutionContext.php`; `WorkflowEngine.php`; `WorkerStateSynchronizer.php`; `DependencyAnalyzer.php` | **Resolved (PR `#619`):** All 11 `ExecutionContext` mutators preserve `skippedSteps`, `WorkflowEngine::applyGoto()` merges/deduplicates cumulatively, `WorkerStateSynchronizer` preserves across async steps, and `DependencyAnalyzer` excludes skipped steps. |
| **RUN-05** | **CRITICAL** | **`RESOLVED`** | `#530` (CLOSED, PR `#581`) | `runner` | `SubWorkflowStepExecutor.php:64-96`; `StepExecutor.php:77-79`; `WorkerStateSynchronizer.php:54-56` | **Resolved:** Enforces cycle/depth/step budgets, resolves interpolated strings, and propagates child `stepsSpent`. |
| **RUN-06** | **CRITICAL** | `PARTIAL` | `#531` (OPEN) | `runner` | `WorkerStateSynchronizer.php`; `StepExecutionWorker.php`; `StepOutcomeHandler.php`; `AsyncExecutionGraphAssembler.php`; `AsyncRunner.php` | **Fixed:** `OutputExtractor` & `skippedSteps` preservation in `WorkerStateSynchronizer`. **Remains** *(now unblocked by PR `#619`)*: `Invoke` stack pop, `$outcome->isFailed()`, `recordStepException()` status, `executionId` hydration key, retry double-count, `AsyncExecutionGraphAssembler` gaps, `AsyncRunner` timeout. |
| **RUN-07** | **HIGH** | `OPEN` | `#532` (OPEN) | `runner` | `packages/runner/src/Sync/WorkflowExecutor.php:187-214, 455-490` | Unchanged. Failed target step with `onFailure: retry\|goto` in `runStep` / `--step` returns `Succeeded`. |
| **RUN-08** | **HIGH** | `PARTIAL` | `#533` (OPEN) | `runner` | `packages/runner/src/Sync/WorkflowExecutor.php:236-279` | **Fixed:** `stepsSpent` carried via `restoreBudget()`. **Remains:** dependency `$stepResults` discarded on success; main `$inputs`/`$workflowId` leaked into `dependsOn`. |
| **RUN-09** | **HIGH** | `OPEN` | `#534` (OPEN) | `protocol-http`, `soap`, `rpc` | `AsyncApiStepExecutor.php`; `SoapOperationExecutor.php`; `RpcOperationExecutor.php` | Unchanged *(now unblocked by `#503`–`#505`)*. `AsyncApiStepExecutor` raw ms-vs-s timeout bug; SOAP/RPC ignore `StepFlow::$timeout`/`timeoutDuration`. |
| **RUN-10** | **HIGH** | `OPEN` | `#535` (OPEN) | `engine` | `packages/engine/src/Execution/RequestCompiler.php:63-68, 91-110` | Unchanged. Drops scalar/`{}` payloads and routes `in: cookie` into auto/query string. |
| **RUN-11** | **MEDIUM** | `OPEN` | `#536` (OPEN) | `runner`, `engine` | `WorkflowExecutor.php`; `AsyncExecutionGraphAssembler.php`; `StepPreflightValidator.php`; `StepStateMachineEngine.php`; `StoredWorkflowStateRepository.php`; `ExecutionBudgets.php`; `RetryPolicy.php` | All 6 sub-items unchanged. |
| **RUN-12** | **MEDIUM** | `OPEN` | `#537` (OPEN) | `engine` | `OtelSetup.php`; `ScalarSchemaValidator.php:48` | Unchanged. Missing `/v1/traces`, file handle leak, PHP-FPM `STDOUT` crash, `\/` double-escaping. |

### 4.4 Document, Expression & Plugin Discovery (11 Items — 9 Resolved, 2 Partial, 0 Open)

| ID | Sev | Status | GH Issue / PR | Package | Current Anchor (`file:line`) | Current State / Impact |
|---|---|---|---|---|---|---|
| **DEE-01** | **CRITICAL** | **`RESOLVED`** | `#538` (CLOSED, PR `#621`) | `expression` | `PayloadReplacer.php`; `JsonPathMutator.php`; `JsonPathStepMatcher.php`; `ArrayDomBuilder.php`; `XpathPayloadMutator.php` | **Resolved (PR `#621`):** JSONPath leaf mutation, leading-`/` XPath routing, and RFC 6901 `//a`, `""`, `/-` pointers all fixed. |
| **DEE-02** | **CRITICAL** | **`RESOLVED`** | `#498` (CLOSED, PR `#616`) | `document` | `Validator.php`; `InputsSchemaValidator.php` | **Resolved (PR `#616`):** Resolves `#/components/inputs/*` and formats `/workflows/<id>/inputs/<prop>` pointers cleanly. |
| **DEE-03** | **HIGH** | `PARTIAL` | `#539` (OPEN) | `expression` | `packages/expression/src/Expression.php:140-169` | **Fixed:** Bare `$inputs.count` preserves native types. **Remains:** literal `$`-prefixed strings without spaces (`$USD`) still throw `ExpressionSyntaxException`. *(One of only 2 remaining stories in MS `#3`.)* |
| **DEE-04** | **HIGH** | **`RESOLVED`** | `#540` (CLOSED, PR `#579`) | `expression` | `BuiltInCriterionEvaluator.php`; `JsonPathCriterionPlugin.php`; `JsonPathExpressionPlugin.php`; `ScalarStringifier.php` | **Resolved:** Falsy JSONPath/XPath criteria, regex escaping, `'false'` stringification, and root body extraction fixed. |
| **DEE-05** | **HIGH** | **`RESOLVED`** | `#541` (CLOSED, PR `#599`) | `document` | `StepParser.php:45-77` | **Resolved:** Preserves all 11 authored target fields unconditionally. |
| **DEE-06** | **HIGH** | **`RESOLVED`** | `#542` (CLOSED, PR `#595`) | `document` | `OfficialSchemaRule.php`; `SchemaDataNormalizer.php`; `StepRequestBodyReplacementsTargetRule.php` | **Resolved:** Empty `{}` normalization, `//` pointers, Reusable Object scoping, and JSONPath/XPath/root `""` targets fixed. |
| **DEE-07** | **HIGH** | **`RESOLVED`** | `#543` (CLOSED, PR `#608`) | `expression`, `contracts` | `ExpressionWalker.php`; `StepReferenceResolver.php`; `Lexer.php`; `ReferenceTailParser.php`; `PointerParser.php`; `EvaluationContext.php` | **Resolved (PR `#608`):** Bare `$...` walking, case-insensitive HTTP headers, JSON Pointer `.`/spaces/UTF-8, workflow ref dots, chained `[0].user.name`, and XML body preservation fixed. |
| **DEE-08** | **HIGH** | **`RESOLVED`** | `#544` (CLOSED, PR `#578`) | `expression` | `JsonPath/*`; `DomXpathEvaluator.php` | **Resolved:** Negative index, decimals, existence filters, `match()`/`search()`, nested filters, `Nothing == null`, and `DomXpathEvaluator` error handling fixed. |
| **DEE-09** | **HIGH** | `PARTIAL` | `#545` (OPEN) | `contracts`, `document` | `PluginManifestScanner.php:35, 196-206`; `YamlBlockScalarScanner.php` | **Fixed (PR `#612`):** Live PHP 8.4.27 probe confirms `YamlSecurityScanner` block-scalar false positives (`*bold*`, `!important`) are now **RESOLVED**. **Remains:** `PluginManifestScanner` alphabetical `sort($result)` overwriting consumer overrides (`Acme\` vs `Alama\`) and FQN/aliased/`readonly final class` attribute regexes. *(Second of only 2 remaining stories in MS `#3`.)* |
| **DEE-10** | **MEDIUM** | **`RESOLVED`** | `#546` (PR `#598`/`#599`); `#607` (CLOSED, PR `#620`) | `document`, `contracts` | `StepParameterInValidRule.php`; `Loader.php`; `ValueParser.php`; `Document.php` | **Resolved (PR `#620`):** Closed final 3 residual items — Arazzo 1.1 `in: querystring` in strict conformance, pre-read `Loader` `maxBytes`, and narrowed `ValueParser` `Selector` map detection. |
| **DEE-11** | **MEDIUM** | **`RESOLVED`** | `#547` (CLOSED, PR `#574`) | `expression` | `CriteriaEvaluator.php`; `ConditionEvaluator.php`; `Condition/Lexer.php`; `StringInterpolator.php`; `JsonPathSelectorPlugin.php` | **Resolved:** All 5 evaluation/condition edge cases fixed. |

### 4.5 Sources & Protocols (HTTP, SOAP, RPC) (11 Items — 4 Resolved, 0 Partial, 7 Open)

| ID | Sev | Status | GH Issue / PR | Package | Current Anchor (`file:line`) | Current State / Impact |
|---|---|---|---|---|---|---|
| **PRO-01** | **CRITICAL** | `OPEN` | `#548` (OPEN) | `protocol-rpc` | `RpcWireProfile.php`; `RpcResponseTransferMapper.php`; `RpcMessageCodec.php` | Unchanged *(still blocked only by `#556`)*. Connect framing/errors, Twirp error header, gRPC-Web `0x80` trailer frame, non-numeric `grpc-status`. |
| **PRO-02** | **HIGH** | **`RESOLVED`** | `#549` (CLOSED, PR `#601`) | `sources` | `Sources.php`; `DefaultFetchers.php` | **Resolved:** `Sources::__construct()` binds `FetchPolicy` and `SourcesRuntimeConfig`. |
| **PRO-03** | **HIGH** | **`RESOLVED`** | `#550` (CLOSED, PR `#603`) | `sources`, `protocol-http` | `DefaultSourceResolver.php`; `OpenApiDocumentLoader.php` | **Resolved:** Canonical URI cache keys (ADR-021) prevent cross-document cache poisoning. |
| **PRO-04** | **HIGH** | **`RESOLVED`** | `#551` (CLOSED, PR `#615`) | `sources` | `HttpFetcher.php`; `UriReferenceResolver.php`; `RawSourceFormat.php`; `DefaultSourceResolver.php`; `SourceInspector.php`; `SourceInspectorTest.php` | **Resolved (PR `#615`):** RFC 3986 relative URI resolution, case-insensitive `HTTP://`/`HTTPS://`, raw WSDL/Protobuf/GraphQL pipeline support, and `sources/Inspection` test density raised from `0%` → `100%`. |
| **PRO-05** | **HIGH** | `OPEN` | `#552` (OPEN) | `protocol-http`, `engine` | `DefaultOpenApiExecutor.php`; `ParameterSerializer.php`; `SourcePolicyApplicator.php`; `OpenApiOperationResolver.php` | Unchanged. Strict `=== 'application/json'`, `urlencode()`, operation-level `servers`, `$document->self`. |
| **PRO-06** | **HIGH** | `OPEN` | `#553` (OPEN) | `protocol-soap` | `SoapResponseTransferMapper.php:32-56` | Unchanged. SOAP 1.1/1.2 Faults on HTTP 500/400 dropped as `'transport'`. |
| **PRO-07** | **HIGH** | `OPEN` | `#554` (OPEN) | `protocol-soap` | `SoapEnvelope.php`; `XPathReplacementTargetResolver.php`; `SoapOperationExecutor.php`; `SoapRequestBuilder.php` | Unchanged *(blocked only by `#553`)*. List arrays, `&` attr wipe, `outputs: []`, `payload`/server/credentials/`XsdResponseValidator`. |
| **PRO-08** | **HIGH** | **`RESOLVED`** | `#555` (CLOSED, PR `#617`) | `protocol-rpc` | `RpcMessageCodec.php`; `RpcWirePrimitives.php` | **Resolved (PR `#617`):** Proto3 packed repeated scalars, 64-bit unsigned-shift `zigzagDecode`, last-one-wins scalars, and `fixed32`/`64`/`sfixed32`/`64` fixed. |
| **PRO-09** | **HIGH** | `OPEN` | `#556` (OPEN) | `protocol-rpc` | `ProtoParser.php`; `ProtoTokenizer.php`; `ProtoService.php`; `RpcRequestBuilder.php`; `RpcOperationExecutor.php` | Unchanged *(now completely unblocked by `#505`, `#551`, `#555`!)*. |
| **PRO-10** | **MEDIUM** | `OPEN` | `#557` (OPEN) | `sources`, `protocol-http` | `AsyncApiServerUrlResolver.php`; `OpenApiParameterNormalizer.php`; `LocalFetcher.php`; `ResponseSchemaValidator.php`; `HttpStepPipeline.php`; `NetworkPolicy.php` | Unchanged. |
| **PRO-11** | **MEDIUM** | `OPEN` | `#558` (OPEN) | `protocol-soap`, `rpc` | `SoapRequestBuilder.php`; `WsdlDomReader.php`; `WsdlStepRule.php`; `RpcStepRule.php`; `RpcResponseTransfer.php`; `WsdlOperationResolver.php`; `ProtobufOperationResolver.php` | Unchanged. |

### 4.6 CLI & Public Documentation / Onboarding DX (7 Items — 3 Resolved, 1 Partial, 3 Open)

| ID | Sev | Status | GH Issue / PR | Scope | Current Anchor (`file:line`) | Current State / Impact |
|---|---|---|---|---|---|---|
| **DX-01** | **CRITICAL** | `PARTIAL` | `#559` (OPEN) | `README.md`, `packages/core/README.md` | `README.md:29, 33, 36, 70-110`; `packages/core/README.md` | **Fixed:** `packages/core/README.md` uses real `Arazzo`/`ArazzoFactory` APIs. **Remains:** root `README.md` still has `RunnerFacade`, `arazzi-protocol-http`, `list`. |
| **DX-02** | **CRITICAL** | **`RESOLVED`** | `#560` (CLOSED, PR `#624`) | `packages/document/README.md`, `packages/sources/README.md` | `packages/{document,sources}/README.md`; `DocumentReadmeExamplesTest.php`; `SourcesReadmeExamplesTest.php` | **Resolved (PR `#624`):** All 6 fatal PHP errors fixed and guarded by verbatim PHP 8.4 lint & execution Pest tests. |
| **DX-03** | **HIGH** | `OPEN` | `#561` (OPEN) | 6 packages | `packages/{contracts,engine,expression,protocol-http,protocol-rpc,protocol-soap}/` | Unchanged. 6 of 11 publishable packages still lack `README.md`. |
| **DX-04** | **HIGH** | **`RESOLVED`** | `#562` (CLOSED, PR `#594`) | `cli` | `RunPreflight.php`; `RunExecutor.php`; `ValidateCommand.php` | **Resolved:** Relative `--input @file.json` and `--resolve-sources` error exit fixed. |
| **DX-05** | **HIGH** | **`RESOLVED`** | `#563` (CLOSED, PR `#577`/`#594`) | `cli`, `core` | `Arazzo.php`; `ArazzoFactory.php`; `Application.php`; `DocumentLoader.php` | **Resolved:** Multi-protocol plugin discovery, `--working-dir`, and clean domain exception output wired. |
| **DX-06** | **HIGH** | `OPEN` | `#564` (OPEN) | `cli` | `RenderCommand.php`; `CliRunner.php`; `CliExecutionStore.php`; `OpenAiClient.php`; `ArazzoGenerator.php` | Unchanged. |
| **DX-07** | **MEDIUM** | `OPEN` | `#565` (OPEN) | `cli`, `docs` | `packages/cli/bin/arazzo`; `RunHttpPolicyBuilder.php`; `docs/architecture/{01,06,07}*.md`; `StepOutcomeSubWorkflowRoutingTest.php` | Unchanged. |

### 4.7 Code ↔ GitHub Issue Consistency Drift & Live Regression Ledger (Updated 2026-12-16)

| Drift / Finding Type | Finding / GH Issue | Action Needed for Consistency |
|---|---|---|
| **CLOSED issues with live macOS/BSD SSRF regression** | `SEC-07` / **`#504`** (PR `#625`) & **`#505`** (PR `#626`) | File a follow-up bug under Epic `#491` (before closing `#491`): replace `@inet_pton($normalized) === false` in `SoapNetworkMatcher.php:76` and `RpcIpNetworkMatcher.php:75` with canonical IPv4 validation (or `inet_ntop($packed) !== $normalized` / leading-zero octet rejection) so `0177.0.0.1` is rejected on macOS/BSD just as in `protocol-http`. |
| **Test-suite portability regression on Herd/Valet macOS hosts** | Tests added/updated in PR `#625` & PR `#626` | 10 Pest tests (`FullStackEndToEndTest`, `MultiProtocolIntegrationTest`, `CliEndToEndTest`, `RunCommandTest`, `RpcProtocolIntegrationTest`, `SoapProtocolIntegrationTest`) fail on machines where `*.test` resolves to `127.0.0.1` via local dnsmasq. Switch test domains to RFC 2606 `.example` or inject deterministic `HostResolver` / opt-out policy. |
| **Epic `#491` open while 16/16 child stories are closed** | Epic **`#491`** (blocks `#515`) | Keep `#491` open until the `0177.0.0.1` octal IPv4 follow-up above lands; once that merges, close `#491` to unblock `#515`. |
| **Scope narrowing on open `#545`** | `DEE-09` / **`#545`** (OPEN) | Note on `#545` that PR `#612` (`#499`) already resolved the `YamlSecurityScanner` block-scalar half; only `PluginManifestScanner` ordering & attribute regexes remain. |

### 4.8 Overlap & Exclusion Map Against Pre-Existing GitHub Issues

Pre-existing GitHub issues (opened before 2026-11-28) remain excluded from the 67-item QA catalog above: `#332`, `#337`, `#102`, `#174`, `#100`, `#368`, `#369`, `#81`, `#82`, `#22`, `#16`, `#25`, `#113`, `#115`, `#378` (**CLOSED** in PR `#599` at `123/127` validation & `14/14` execution), `#458`, `#468`, `#303`, `#20`, `#77`, `#83`, `#103`, `#104`, `#167`.

---

## 5. Confidence Summary

| Finding Group | Confidence | Rationale |
| --- | --- | --- |
| Security & DoS (`SEC-01`–`SEC-11`) | `0.99` | All 10 resolved items verified on `ca72149f`; the 1 remaining octal IPv4 bypass (`SEC-07` SOAP/RPC) was reproduced live on PHP 8.4.27 / macOS. |
| Packaging, Licensing & Release (`PKG-01`–`PKG-15`) | `0.99` | All 11 `composer.json` + `LICENSE.md` files verified directly at `ca72149f`; `check-lock` and `PackageMetadataTest` verified. |
| Runtime, Control Flow & Parity (`RUN-01`–`RUN-12`) | `0.97` | `RUN-04` (`#619`) and `RUN-05` (`#581`) verified merged; `SourcePolicyResolver.php:72` re-read directly at `ca72149f`. |
| Document, Expression & Plugins (`DEE-01`–`DEE-11`) | `0.99` | 9/11 resolved items verified merged; `DEE-09` block-scalar fix verified live on PHP 8.4.27. |
| Sources & Protocols (`PRO-01`–`PRO-11`) | `0.97` | `PRO-04` (`#615`, 100% `sources/Inspection` density) and `PRO-08` (`#617`) verified merged; remaining SOAP/RPC/HTTP items re-checked. |
| CLI & Documentation DX (`DX-01`–`DX-07`) | `0.99` | `DX-02` (`#624`) verified merged; remaining root `README.md` and 6 undocumented packages verified directly. |

---

## 6. Recommendations (Remaining Public Release Roadmap — Wave 5+)

1. **P0 — Final Security Patch (Closes Epic `#491` 100%):**
   - Fix the macOS/BSD octal IPv4 (`0177.0.0.1`) bypass in `SoapNetworkMatcher.php:76` & `RpcIpNetworkMatcher.php:75` and fix `*.test` test-suite DNS portability (10 Herd/Valet failures), then close Epic `#491` (unblocking `#515`).
2. **P0 — Close Milestone `#3` (`Document & Validation`) 100% (Just 2 Stories Left!):**
   - **`#539`** (`DEE-03` literal `$USD` in `Expression::resolveValue()`) and **`#545`** (`DEE-09` `PluginManifestScanner` consumer override order & attribute regexes).
3. **P0 — Remaining Packagist & Release Blockers (MS `#5`):**
   - Run manifest-mutating blockers sequentially (`#513` remove `phpstan/rules/` from `core` prod `autoload`, `#517` remove `repositories` from `protocol-*`, `#518` move static `version` pins → unlocks `#511` replace `@dev` → unlocks `#519` release tooling & `#515` subtree-split workflow).
   - Run parallelizable packaging/docs tasks (`#520` `SECURITY.md`/`CONTRIBUTING.md`/`CHANGELOG.md`, `#521` CI paths & arch tests, `#523` Packagist metadata/dev hygiene, `#524` root clutter & deprecations, `#559` root `README.md`, `#561` 6 package READMEs).
4. **P1 — Remaining Core Runtime & Protocol Blockers (Before GA / 1.0.0):**
   - Runtime (`MS #2`/`#5`): `#526` (`RUN-01`), `#527` (`RUN-02`), `#528` (`RUN-03`), `#531` (`RUN-06`), `#532` (`RUN-07`), `#533` (`RUN-08`), `#534` (`RUN-09`), `#535` (`RUN-10`), `#536`–`#537`.
   - Protocols (`MS #4`): `#553` (`PRO-06` → unlocks `#554`), `#556` (`PRO-09` → unlocks `#548` Critical wire profiles), `#552` (`PRO-05`), `#557`–`#558`.
   - CLI (`MS #2`): `#525`, `#564`, `#565`.

---

## 7. Epistemic Gaps

1. **Mutation Score (MSI) & Line Coverage (PCOV/Xdebug):** Exact per-file line coverage and mutation kill rates remain unmeasured (`scripts/quality-gates.php` still references deleted `packages/laravel`).
2. **Linux Standalone Subtree-Split Smoke Test:** Per-package `composer install --no-dev` testing on Ubuntu CI remains unrun (`scripts/smoke-install.sh` tests only the monorepo).
3. **Committed `conformance/baseline.json` vs Live Score:** `#378` closed in PR `#599` at `123/127` validation & `14/14` execution, while `conformance/baseline.json` remains intentionally pinned at `81/127` / `0/14` until the pinned suite SHA (`6e93591`) is bumped.
4. **External `php-arazzo/laravel-arazzo` Repository:** Outside this workspace and unaudited against the current 11-package `php-arazzo/*` constraints.

---

## Metacognitive Audit

Synced `main` to `origin/main` (`ca72149f`), queried live GitHub issues/PRs/milestones, and ran live PHPStan, PHPMD, Pint, `check-baselines`, `check-lock`, `test-e2e`, `test-fast`, and targeted PHP 8.4.27 probes rather than assuming closed PRs had zero cross-platform regressions; caught the live Darwin `inet_pton('0177.0.0.1')` octal IPv4 SSRF bypass in SOAP & RPC plus 10 Herd `*.test` test-portability failures and verified `DEE-09`'s YAML block-scalar fix; reconciled all 67 item totals (`32 Resolved + 8 Partial + 27 Open = 67`) with zero arithmetic drift and no inconvenient finding suppressed.

````markdown
### 🧬 7. Source Grounding & Code Location

- `packages/protocol-soap/src/Execution/SoapNetworkMatcher.php:71-78` & `packages/protocol-rpc/src/Execution/RpcIpNetworkMatcher.php:70-77` — `@inet_pton($normalized) === false` accepts octal `0177.0.0.1` as public `177.0.0.1` on macOS/Darwin BSD libc (`SEC-07` regression after `#504`/`#505`).
- `packages/runner/src/Execution/SourcePolicyResolver.php:71-74` — regex still lacks leading `\{?` for braced `{$sourceDescriptions.<name>.url}#/...` (`RUN-01` / `#526`).
- `packages/core/composer.json:54` & `packages/*/composer.json` — `phpstan/rules/` still in production `autoload` (`PKG-03` / `#513`); `@dev` constraints in 10 dependent manifests (`PKG-01` / `#511`); 0 subtree-split workflows (`PKG-05` / `#515`).
- `packages/contracts/src/Discovery/PluginManifestScanner.php:35, 196-206` & `packages/expression/src/Expression.php:140-169` — final 2 stories remaining in MS `#3` (`DEE-09` / `#545`, `DEE-03` / `#539`).

- Commands (re-run 2026-12-16 at `ca72149f` on macOS / PHP 8.4.27):
  - `composer run analyse` → exit 0 (11/11 packages clean)
  - `composer run phpmd` → exit 0 (672 files clean)
  - `vendor/bin/pint --test` → exit 0 (`passed`)
  - `composer run check-baselines` → exit 0 (0 disallowed suppressions)
  - `composer run check-lock` → exit 0 (with `@dev` constraint warnings)
  - `php scripts/check-conformance-manifest.php` → exit 0 (in sync)
  - `composer run test-fast` → exit 2 (`2,954 passed`, `15 failed` — 5 from Darwin octal `0177.0.0.1` in SOAP/RPC, 10 from Herd `*.test` → `127.0.0.1`)
  - Live PHP 8.4.27 probes → `HTTP 0177.0.0.1: true`, `SOAP: false`, `RPC: false`, `inet_ntop(inet_pton('0177.0.0.1')) === '177.0.0.1'`; `DEE-09` YAML block scalar `*bold*`/`!important` → PASSED

### 📊 9. Epistemic Verification Matrix

| Claim | Tier (T1–T4) | Evidence | Verification |
| --- | --- | --- | --- |
| 11-package monorepo passes PHPStan (11/11), PHPMD (672 files), Pint, baselines, lock check, and conformance manifest sync at `ca72149f` | T1 | `composer.json:118-192` | Live CLI runs on PHP 8.4.27 → all exit 0 |
| 32/67 QA findings RESOLVED (15/25 Critical), 8 PARTIAL, 27 OPEN | T1 | Direct file reads + merged PRs `#570`–`#628` at `ca72149f` | Verified across all 67 catalog IDs |
| `SoapNetworkMatcher` & `RpcIpNetworkMatcher` allow octal `0177.0.0.1` on macOS/BSD via `@inet_pton()` | T1 | `SoapNetworkMatcher.php:71-78`, `RpcIpNetworkMatcher.php:70-77` | Live PHP 8.4.27 probe (`false` for both; `inet_ntop` → `177.0.0.1`) + 5 Pest failures |
| 10 integration/E2E tests fail on macOS Herd/Valet hosts where `*.test` resolves to `127.0.0.1` | T1 | `FullStackEndToEndTest`, `MultiProtocolIntegrationTest`, `CliEndToEndTest`, `RunCommandTest`, SOAP/RPC integration tests | Live `composer run test-fast` & `test-e2e` on macOS |
| `YamlSecurityScanner` block-scalar half of `DEE-09` (`#545`) is fixed by PR `#612` | T1 | `YamlBlockScalarScanner.php` | Live PHP 8.4.27 probe → PASSED |
| `SourcePolicyResolver.php:72` still misses braced `{$sourceDescriptions.<name>.url}#/...` | T1 | `packages/runner/src/Execution/SourcePolicyResolver.php:71-74` | Direct code read at `ca72149f` |
| All 11 packages ship valid MIT `LICENSE.md`; `sources/Inspection` test density is now 100% | T1 | `packages/*/LICENSE.md`, `docs/generated/coverage-risk.md` | Direct filesystem & generated-doc check |
| 38 QA issues closed, 40 open (`#491–#565`, `#605–#607`); MS `#3` has 2 open stories left (`#539`, `#545`) | T2 | `gh issue list --state all`, `gh api repos/.../milestones` | Live GitHub CLI query (2026-12-16) |
````
