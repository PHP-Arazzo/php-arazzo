# Audit: `arazzo-toolkit` CLI, Resolver, Runner, Validator & `php-arazzo` Parity Issues

**Date:** 2026-12-07
**Research Story:** [#586](https://github.com/PHP-Arazzo/php-arazzo/issues/586) (Parent Epic: [#585](https://github.com/PHP-Arazzo/php-arazzo/issues/585))
**Upstream Snapshot Audited:** `usearazzo/arazzo-toolkit` commit `da0e70e014b5cb8ded4f5fdaf1bd06099209813e` (2026-12-06, packages at `1.0.1-alpha.44`)
**Method:** Direct primary-source inspection of every TypeScript source file in `arazzo-toolkit/packages/{cli,resolver,validator}/src/`, core executor/observability/registry/error modules in `arazzo-toolkit/packages/runner/src/`, `php-arazzo/packages/cli/src/`, and live GitHub issue states via `gh issue view` on 2026-12-07.

---

## Executive Summary

1. **`@usearazzo/cli` (`1.0.1-alpha.44`) is a two-command, CI-first wrapper (`validate`, `run-workflow`)** built on Commander v14 with lazy loading of `@usearazzo/validator` and `@usearazzo/runner`. It intentionally keeps its command surface small (no `bundle`, `list-workflows`, `explain`, `render`, or `preflight` commands yet) while investing heavily in unified config discovery, untrusted-CI code-execution guards, streaming/JSON/file reporters, deterministic exit codes (`0`/`1` for `validate`, `0`/`1`/`2`/`130` for `run-workflow`), terminal control-sequence sanitization, and dual-layer secret masking (by-value + by-name).
2. **`@usearazzo/resolver` separates `bundle`, `dereference`, and `resolve` cleanly** across Arazzo 1.0.0/1.0.1/1.1.0 and OpenAPI 2.0/3.0.x/3.1.x. Crucially, `bundleArazzo` only hoists external JSON Schema `$ref` resources into `components.inputs` (rebasing `$ref` onto hoisted `$id`); it does **not** inline OpenAPI `sourceDescriptions` into a single Arazzo file. Source-description traversal lives in `dereferenceArazzo` via opt-in `strategyOpts.sourceDescriptions`.
3. **`@usearazzo/runner` implements complete Arazzo 1.0.1 control flow and cross-document workflow execution** (`$sourceDescriptions.<name>.<workflowId>` across sub-workflow steps, `dependsOn`, one-way `goto` transfers, and `retry` repair references), backed by a unified 21-event observability model (`EventChannel` + `Redactor` + `combineObservers` + global `instrument()`) and optional subpath adapters (`logging`, `stream`, `opentelemetry`, `hyperjump`).
4. **Of the 12 tracked `php-arazzo` issues (`#80`–`#86`, `#137`, `#496`, `#562`, `#564`, `#565`), only `#80` is CLOSED** (along with blocker `#79`, closed 2026-11-16). The remaining 11 issues are **OPEN** and overlap directly with Epic `#585` (`D1`–`D5`) — notably `#81`/`#82`/`#83` under Epic `#137`, `#84` (bundling), `#85` (`validate` formatters), `#86` (conformance fixtures), and `#562`/`#564`/`#565` under Epic `#496`.

---

## 1. Complete Audit of `@usearazzo/cli`

Source root: `/Users/mohammedalama/Code/Me/arazzo-toolkit/packages/cli/` (`package.json`: `"name": "@usearazzo/cli"`, `"version": "1.0.1-alpha.44"`, `"bin": { "usearazzo": "./bin/usearazzo.mjs" }`, Node `>=22.15.0 <23 || >=24.0.0`).

### 1.1 Root Program, Global Options, Terminal Safety & Banner

| Aspect | Primary-Source Behavior | Source |
|---|---|---|
| Binary & program name | `usearazzo` (`bin/usearazzo.mjs` imports `program` and calls `program.parse()`) | `bin/usearazzo.mjs:1-5`, `src/cli.ts:28-31` |
| Version flag | `-V, --version` (Commander default, read from `package.json`) | `src/cli.ts:10-11,31` |
| Color control | `--no-color` (global program option, accepted before or after subcommand) sets `chalk.level = 0`. `NO_COLOR` (set and non-empty, per no-color.org) forces `chalk.level = 0` at startup, taking precedence over `FORCE_COLOR`. | `src/cli.ts:15-18,34-37` |
| Banner control | `--no-banner` or `USEARAZZO_BANNER=false` suppresses the 5-line ASCII banner (`BANNER_WIDTH = 72` columns, bold `USE` + moss-green `#6BA543` `ARAZZO`). Shown only when `process.stdout.isTTY === true && columns >= 72`. Shown before `--help` (except usage errors on stderr) and on `run-workflow` unless `--json` is set; never shown on `validate` execution. | `src/cli.ts:38-42`, `src/banner.ts:7-60`, `src/commands/run-workflow/action.ts:150` |
| EPIPE handling | Listeners on `process.stdout` and `process.stderr` ignore `EPIPE` so piping (`\| head -1`) does not crash a workflow run mid-flight. | `src/cli.ts:20-26` |
| Terminal sanitization | `sanitize()` escapes every Unicode control char (`\p{Cc}`) except `\n` and `\t` as `\xNN`, and deceptive bidi/line-separator chars (`[\u202a-\u202e\u2066-\u2069\u2028\u2029]`) as `\uNNNN`. `sanitizeLine()` also escapes `\n` as `\\n`. `stripAnsi()` strips `ESC[...m` SGR sequences before file writes. | `src/terminal.ts:6-34`, `src/output.ts:86` |
| Error cause walking | `errorMessage()` walks the entire `.cause` chain (unwrapping empty-message `AggregateError`s such as multi-address `ECONNREFUSED`), skipping duplicate substrings. | `src/output.ts:22-37` |
| Input clobber guard | `wouldOverwriteInput(outputPath, inputPath)` compares `path.resolve()` first, then `fs.statSync()` `(dev, ino)` (when `ino !== 0`) to catch symlinks, hard links, and case-insensitive aliases. | `src/output.ts:51-67` |
| Lazy file destination | `destination(file, onFailure)` opens the output file lazily on first write (`fs.openSync(absPath, 'w')`), writes synchronously with `stripAnsi()`, and reports write failures once via `onFailure`. | `src/output.ts:74-93` |
| Package entry export | `src/index.ts` exports **only** `export type { Config } from './config/index.ts'` for JSDoc `@type {import('@usearazzo/cli').Config}` in JS config files. | `src/index.ts:1-3` |

### 1.2 Command Reference: `usearazzo validate`

Sources: `src/commands/validate/index.ts:1-45`, `src/commands/validate/action.ts:1-112`, `src/commands/validate/formatters/*`.

| Kind | Syntax / Alias | Type / Choices | Default | Validation & Behavior |
|---|---|---|---|---|
| Argument | `<document>` | `string` (required) | — | Local file path, `file:` URL, or `http(s):` URL (JSON or YAML). Passed directly to `validateURI(source, context)` from `@usearazzo/validator`. |
| Option | `-f, --format <format>` | `stylish` \| `json` | `stylish` | Commander `.choices(['stylish', 'json'])`. |
| Option | `--json` | boolean | `false` | Shorthand for `--format json`; **wins over `-f/--format`** if both are given (`action.ts:94`). |
| Option | `-o, --output <file>` | `string` | stdout | Writes formatted report to file (ANSI-stripped). Refuses to overwrite `<document>` via `wouldOverwriteInput()` (`action.ts:50-55`). Write failure throws and exits `1` (`action.ts:98-100`). |
| Option | `-c, --config <file>` | `string` | auto-discovered | Explicit config file path relative to CWD; must exist. |
| Option | `--no-js-config` | boolean (`jsConfig`) | `true` | Disables JS config files (combined with `USEARAZZO_JS_CONFIG`). |
| Option | `--json-schema-validation` | boolean | unset (`false` in validator) | Opt-in AJV JSON Schema validation. Only overrides config when explicitly passed; omitting it preserves `config.languageService.validationContext.jsonSchemaValidation` (`action.ts:57-68`). |
| Option | `--max-problems <n>` | positive integer | unlimited | Validated by `parsePositiveInteger` (`/^\d+$/ && >= 1`, `src/parse.ts:46-52`). Caps **reported** diagnostics after sorting (`line`, `character`, `severity`), **never affects exit code** (`action.ts:77-91`). |
| Option | `--fail-severity <severity>` | `error` \| `warning` \| `info` \| `hint` | `error` | Mapped to LSP `DiagnosticSeverity` (`Error=1`, `Warning=2`, `Information=3`, `Hint=4`). Fails when any diagnostic has `severity <= threshold`. Absent severity on any diagnostic is normalized to `Error` (`action.ts:21-42,76-77`). |

**Exit codes (`validate`):**
- `0`: Validation succeeded and no diagnostic met or exceeded `--fail-severity`.
- `1`: At least one diagnostic met `--fail-severity`, OR usage error (Commander default), OR config/file/network/write/overwrite error (message printed to stderr as `Error: ...`). Sets `process.exitCode` (never `process.exit`) so piped stdout drains completely (`action.ts:102-109`).

**Formatters (`validate`):**
- **`stylish`** (`formatters/stylish.ts:43-93`): Empty diagnostics prints `No problems found`. Otherwise prints bold `context.path`, aligned columns (`1-based line:col` or `line:col-endLine:endCol` dimmed, colored severity `error`=red / `warning`=yellow / `info`=blue / `hint`=cyan, cyan rule `code`, `message`), blank line, `✖`/`⚠ N problems (X errors, Y warnings, ...)`, and `(showing M of N problems)` if capped by `--max-problems`.
- **`json`** (`formatters/json.ts:1-7`): Raw LSP `Diagnostic[]` array rendered via `JSON.stringify(diagnostics, null, 2)` (`[]` when empty).

---

### 1.3 Command Reference: `usearazzo run-workflow`

Sources: `src/commands/run-workflow/index.ts:1-84`, `src/commands/run-workflow/action.ts:1-322`.

| Kind | Syntax / Alias | Type / Repeatable | Default | Validation & Behavior |
|---|---|---|---|---|
| Argument | `<document>` | `string` (required) | — | Path, `file:` URL, or `http(s):` URL to Arazzo JSON/YAML document. |
| Option | `-w, --workflow-id <id>` | `string` (single-use) | none | Enforced single-use via `parseOnce` (`index.ts:11-16`). Intentionally optional in Commander so a missing ID loads the document first and lists available workflow IDs on stderr before exiting `2` (`action.ts:238-245`). Same workflow list is printed when `ExecutionError.WorkflowNotFound` occurs for the root ID (`action.ts:304-312`). |
| Option | `--inputs <file\|json>` | `string` (single-use) | `{}` | Single-use via `parseOnce`. Parsed by `inputs.ts` (see §1.5); deep-merged over `config.runner.execute.inputs` (`mergeDeepRight`). |
| Option | `--server <[source=]url>` | `string[]` (repeatable) | `[]` | Collected via `collect`; validated after document load by `servers.ts` (see §1.6). |
| Option | `--no-validate-inputs` | boolean (`validateInputs`) | config / `true` | Only disables validation when explicitly passed; otherwise preserves `config.runner.execute.validateInputs`. When enabled and `load.inputsValidator` is unset, lazily builds `HyperjumpSchemaValidator` (JSON Schema Draft 2020-12) (`action.ts:58-73,222-226`). |
| Option | `--timeout <ms>` | positive integer | none | `parsePositiveInteger`. Clamped to `2^31 - 1` ms (`MAX_TIMEOUT`). Aborts internal `AbortController` with `timedOut` error; also schedules `setImmediate` fallback `process.exit(2)` because document loading does not accept an `AbortSignal` (`action.ts:46,173-188`). |
| Option | `--max-steps <n>` | positive integer | config / runner `1000` | `parsePositiveInteger`. Overrides `config.runner.load.maxSteps` (`action.ts:231`). |
| Option | `--verbose` | boolean | `false` | Forces `captureBodies: true` on `ArazzoRunner.load` (`action.ts:234`). In `stylish`, prints full HTTP Request/Response sections, `Success criteria` section, untaken actions (`not taken`), and output values. In `json`, attaches masked `exchanges` arrays to every step record via `ExchangeCollector`. |
| Option | `--no-mask-secrets` | boolean (`maskSecrets`) | `true` (masking ON) | Disables both by-value and by-name masking (`Masking.off()`). |
| Option | `--json` | boolean | `false` | Switches stdout reporter from `stylish` to `json` and suppresses the startup banner (`action.ts:149-150`). |
| Option | `-r, --reporter <name=file>` | `ReporterSpec[]` (repeatable) | `[]` | Parsed by `parseReporter`: `name` must be `stylish` or `json`, `=file` is mandatory (`reporters/index.ts:24-38`). Duplicate resolved file paths fail upfront (`action.ts:117-119`). Refuses to overwrite `<document>`, `--inputs` file, `--config` file, or any auto-discovered config file present in CWD (`action.ts:113-138`). |
| Option | `-c, --config <file>` | `string` | auto-discovered | Explicit config path relative to CWD. |
| Option | `--no-js-config` | boolean (`jsConfig`) | `true` | Disables JS config files (combined with `USEARAZZO_JS_CONFIG`). |

**Exit codes (`run-workflow`):**
- `0` (`COMPLETED`): Workflow ran and `result.settledStatus !== 'failed'` (`completed` or `ended`, including via `transferredTo` chain) (`action.ts:42,283`).
- `1` (`FAILED`): Workflow ran and `result.settledStatus === 'failed'` (`action.ts:43,283`).
- `2` (`COULD_NOT_RUN`): Usage / Commander option error (`.exitOverride()` remaps non-zero Commander exit codes to `2`, keeping `--help` at `0`, `index.ts:79-81`), reporter path collision/clobber, config/inputs/server/document load error, missing or unknown workflowId, `InvalidInputsError`, timeout, config `runner.execute.signal` abort, or any thrown runner error (`action.ts:44,146,184,243,293,314`).
- `130` (`INTERRUPTED`): Process interrupted by first `SIGINT` (`128 + SIGINT`, `action.ts:49,154-157,293`). A second `SIGINT` falls back to Node's default immediate termination (`process.once`).

**Notable reporter error isolation:** If a file write or `reporter.end()` fails during `run-workflow`, the error is emitted as a masked `Warning:` on stderr and **does not change the workflow's exit code** or abort other reporters (`action.ts:215,273-280`). Contrast with `validate`, where `-o/--output` write failure fails the command with exit code `1` (`validate/action.ts:98-100`).

---

### 1.4 Unified Configuration Discovery, Formats, Shape & JS Security Guard

Sources: `src/config/index.ts`, `src/config/discovery.ts`, `src/config/shape.ts`, `src/config/javascript.ts`, `src/config/redirect.ts`.

1. **Discovery priority order (`CONFIG_FILENAMES`, `discovery.ts:9-29`):**
   Searched in **current working directory only** (parent directories are never walked, `config/index.ts:81`):
   1. `usearazzo.config.js`
   2. `usearazzo.config.mjs`
   3. `usearazzo.config.cjs`
   4. `.usearazzo.yaml`
   5. `.usearazzo.yml`
   6. `.usearazzo.json`
   7. `usearazzo.yaml`
   8. `usearazzo.yml`
   9. `usearazzo.json`

   When multiple config files exist in CWD, the first usable one wins and every ignored file produces `Warning: using configuration file <used>, ignoring <filename>` on stderr (`discovery.ts:46-49`). When JS config is disabled, any present JS config files are skipped with `Warning: JavaScript configuration is turned off, skipping <list>` on stderr (`discovery.ts:41-45`), and discovery falls through to YAML/JSON files.
2. **Explicit `-c/--config <file>`:** Resolves relative to CWD (`path.resolve(configPath)`). If it has `.js`/`.mjs`/`.cjs` extension while JS config is disabled, it **throws an error** rather than skipping (`config/index.ts:99-104`).
3. **`--no-js-config` and `USEARAZZO_JS_CONFIG` (`config/index.ts:53-65,91`):**
   - `jsConfigAllowed = isJsConfigOnByEnv() && allowJsConfig`.
   - `USEARAZZO_JS_CONFIG` accepts **only** `undefined`, `'true'`, or `'false'`. Any other value (including empty string `""` or typos like `"0"`/`"no"`) throws `invalid USEARAZZO_JS_CONFIG value "...": expected true or false` so an empty CI variable never silently re-enables code execution.
4. **JavaScript import redirection (`javascript.ts:10-83`, `redirect.ts:6-22`):**
   - Uses synchronous `node:module.registerHooks()` during `import(pathToFileURL(absPath).href)` and deregisters in `finally` after `await namespace.default` settles (supporting async default exports and Babel/TS `__esModule` CJS wrappers).
   - Redirects bare specifiers matching `REDIRECTED_PACKAGES` (`@usearazzo/*`, `@hyperjump/json-schema`, `@hyperjump/json-schema-errors`) imported from non-`node_modules` project files to resolve relative to the CLI's own module location (enabling `npx @usearazzo/cli` without local `node_modules` installs).
5. **YAML/JSON parsing & shape checking (`config/index.ts:67-75,110-128`, `config/shape.ts:10-37`):**
   - YAML/JSON configs are parsed with `parseYAML()` (which accepts both YAML and JSON, sets `logLevel: 'error'`, and omits offending source text and `cause` to avoid leaking secrets in syntax error messages, `src/parse.ts:14-27`).
   - Empty YAML/JSON files (`null` / `undefined`) return `{}`.
   - Strict top-level shape validation (`configShape`):
     - `languageService`: plain object (`PartialOptions<LanguageServiceContext>`), inner keys unchecked.
     - `runner`: plain object with only `load` (`ArazzoRunnerLoadOptions`, plain object) and `execute` (`WorkflowExecuteOptions`, plain object).
     - Any unknown key at top level or under `runner` throws `unknown key '<keyPath>'`.
     - `runner.execute.inputs`, if present, must be a plain object (`config/index.ts:123-128`).
6. **Precedence:**
   - `validate`: validator defaults `<` `config.languageService` `<` `--json-schema-validation` (only if flag given).
   - `run-workflow`: runner defaults `<` `config.runner.{load,execute}` `<` CLI flags (`inputs` and `executeOptions` merged via `mergeDeepRight`; `--max-steps`, `--no-validate-inputs`, `--verbose` (`captureBodies: true`), `--server` override config; `load.observer` is composed alongside reporter observers via `combineObservers`; `execute.signal` is combined with CLI `SIGINT`/timeout signal via `AbortSignal.any`).

---

### 1.5 Inputs Loading (`inputs.ts`) and Server Overrides (`servers.ts`)

**Inputs (`src/commands/run-workflow/inputs.ts:1-42`):**
- If `value.trimStart().startsWith('{')`: parsed strictly as JSON via `parseJSON(value, '--inputs', 'a file whose name starts with "{" is given as ./{name}')`.
- Otherwise: treated as a path (`path.resolve(value)`), read as UTF-8, parsed via `parseYAML()` (accepts YAML or JSON), and checked with `isPlainObject()`.
- **Secret-safe missing-file handling:** If `fs.readFileSync` throws and either `DATA = /["\r\n]|:(?: |\/\/)/` matches `value` or `code === 'ENAMETOOLONG'`, the CLI assumes the user passed inline data rather than a filename and throws `--inputs is neither a JSON object nor the path of a file` without quoting the input string (preventing secrets from echoing in `ENOENT` messages).

**Server Overrides (`src/commands/run-workflow/servers.ts:1-111`):**
- Syntax: `--server <url>` (bare URL) or `--server <source>=<url>` (named source description), repeatable.
- **Disambiguation (`servers.ts:30-34`):** Splits on the first `=`; treated as `source=url` **only if** `value.includes('=') && document.sourceDescriptionIndex.has(name)`. This lets bare URLs containing `=` in query strings pass through cleanly.
- **Validation rules (`servers.ts:36-62`):**
  - Named: `url` must start with `http://` or `https://` (`isHTTP`, not strictly `URL.canParse` so OpenAPI server URL templates with `{var}` remain valid!).
  - Bare: must satisfy `isHTTP(value) && URL.canParse(value)`.
  - Named source with `type === 'arazzo'` throws (Arazzo sources have their own OpenAPI sources).
  - Named source without a resolvable URL throws.
  - Duplicate bare `--server` or duplicate `--server` for the same `source` throws (explicitly rejects "last one wins").
- **Uncovered Arazzo source warning (`servers.ts:69-75`, `action.ts:258-263`):** If a bare URL is supplied and the entry document declares any `arazzo` source descriptions, emits a warning on stderr that OpenAPI documents referenced only by those external Arazzo documents keep their own declared servers.
- **Mapping onto `executeOptions` (`withServers`, `servers.ts:82-111`):**
  - Named overrides set `overrides[source] = { server: url }`.
  - Bare override applies to every non-Arazzo source description that has a URL, **deduplicated by canonical document URI** (`isCovered`): if multiple source description names alias the same OpenAPI URI, it only attaches to already-configured names (or the first alias if none are configured), and skips all aliases if any alias has a named override — preventing `ExecutionError.AmbiguousExecuteOptions` in the runner.
  - Merged via `mergeDeepRight(executeOptions, overrides)` so existing `securities` and `serverVariables` in config are preserved.

---

### 1.6 Reporters and `--verbose` Exchange Capture (`reporters/*`, `exchange.ts`)

Sources: `src/commands/run-workflow/reporters/{index,types,stylish,json}.ts`, `src/commands/run-workflow/exchange.ts`.

- **Two-phase reporter interface (`RunReporter`):**
  1. `observer?: ArazzoRunnerObserver` — observes live events during execution (still runs even if the run is cancelled or throws).
  2. `end(report: { result, settled }): void` — called only if `runner.execute()` resolves normally.
- **`stylish` reporter (`reporters/stylish.ts:1-594`):**
  - Streaming tree renderer using `│` vertical bars, `▸` for sub-workflows / `dependsOn` / retry references, `↻` for retried steps, `✔`/`✖` step markers, bold names, brand green `#6BA543` for data/pass, yellow for HTTP 4xx, red for HTTP 5xx / failures.
  - Shows step operation method + OpenAPI path template (decoded from `operation.jsonPointer` `/paths/<escaped>/<method>`, falling back to `URL.pathname`).
  - On non-verbose: prints `success criteria` (or `attempt N`), `then` action transitions (excluding `retry`), and at the end prints a `Failed` recap section (only if execution continued past a failed step) plus `Summary` (`Workflow`, `Server`, `Steps`, `Criteria`, `Time`, `Outputs` showing output names only + `not set:` names).
  - On `--verbose`: renders `.http`-style `Request` and `Response` blocks (with HTTP/2 reason-phrase fallback from `node:http.STATUS_CODES`, duration ms, and byte count), dedicated `Success criteria` section, `not taken` action criteria, and masked `name = value` output values.
  - Never aborts the run if formatting throws inside `observer`: catches and emits `Warning: part of the output is missing: ...` (`stylish.ts:268-274`).
- **`json` reporter (`reporters/json.ts:1-35`):**
  - Emits nothing during execution; writes one pretty-printed JSON document at `end()`.
  - Escapes `\x7f-\x9f` and `DECEPTIVE` bidi/line-sep characters as `\uNNNN` via `toJSON()`.
  - When `--verbose` is set, runs `ExchangeCollector` as its observer and calls `exchanges.addTo(printed, masking)`. If collected trace ever mismatches result structure, warns (`Warning: the result has no exchanges: ...`) and still writes the result JSON.
- **`ExchangeCollector` (`exchange.ts:1-233`):**
  - Mirrors the exact nesting of `WorkflowExecutionResult` (`dependencies`, `steps`, `transferredTo`, `subWorkflows`, `retryReferences`), memoizing `dependency:settled` traces by `[documentURI, workflowId]`.
  - Records `openapi:operation:request:start` / `request:settled` pairs onto the innermost active step (skipping requests fired inside `retry:reference:start`..`settled` directly on the outer step — nested retry sub-workflows record on their own steps).
  - Each exchange entry has `{ request: { method, url, headers, body }, response?: { status, statusText, headers, body, size }, durationMs?: number }`.
  - `bodyPlaceholder()` maps `FormData` -> `<multipart body>`, `Blob`/`ArrayBuffer`/`ArrayBufferView`/binary responses -> `<binary body, N bytes>` (or `<binary body>`).
  - `bodyValue()` converts `null`/`''` -> `undefined`, parses JSON object/array strings back into structured JSON objects/arrays for clean JSON output, and leaves other strings as-is.
  - Masking order on exchanges: first by-name via `masking.event(sent/received)`, then recursively by-value via `masking.value(exchangeRecord(...))` (`exchange.ts:58,66,229`).

---

### 1.7 Exact Secret-Masking Rules (`masking.ts` + `runner/observability/Redactor.ts`)

`@usearazzo/cli` uses **two complementary layers** (both disabled by `--no-mask-secrets`, which uses `Masking.off()`):

#### Layer A: By-Value Masking (`packages/cli/src/commands/run-workflow/masking.ts`)
Because OpenAPI documents can transmit credentials under arbitrary header/query/body names, the CLI collects known secret **values** from three sources and scrubs them everywhere (stdout, stderr, error messages, JSON reports, stylish output):
1. **Configured credentials (`executeOptions[*].securities.authorized`, `masking.ts:28-47,113-116`):**
   - Plain string or number (unquoted numeric YAML keys count).
   - `{ value }` or arbitrary credential object values.
   - `{ username, password }`: extracts `password`, plus the exact HTTP Basic auth token `Buffer.from(`${username || ''}:${password || ''}`, 'latin1').toString('base64')`. If `String(password || '').length < 4`, also extracts `username` (handles API-key-in-username APIs with blank or dummy password like `x`).
   - `{ token: { ... } }`: omits `PUBLIC_TOKEN_MEMBERS = ['token_type', 'scope', 'expires_in']` and extracts all remaining token members (e.g., `access_token`, `refresh_token`, `id_token`).
2. **Entry document URL secrets (`secretsInURL`, `masking.ts:76-90`):**
   - Extracts URL `username`/`password` (percent-decoded via `querystring.unescape`), their Basic-auth forms, `${username}:${password}` (when password is non-empty), and any query/fragment parameter values that `Redactor` masks in that URL.
3. **Workflow schema-marked secret inputs (`secretInputs`, `masking.ts:176-189,242-246`):**
   - After loading the document and normalizing the target workflow (so `$ref`d schemas are included, `action.ts:247-256`), walks `workflow.inputs` JSON Schema recursively through `properties`.
   - Any property with `writeOnly === true` (JSON Schema) or `format === 'password'` (OpenAPI) has all leaf string/number values (including nested arrays/objects) added to the value-mask set.

**Matching & replacement mechanics (`masking.ts:19,94-131,135-171`):**
- Split on `\n`, trimmed, filtered to `length >= 4` (`MIN_SECRET_LENGTH = 4`), sorted **longest first**.
- Compiled into a per-character regex (`charPattern`) matching each character in four encodings: literal, JSON-escaped (`JSON.stringify(c)`), lowercase `%xx`, uppercase `%XX`, plus `+` for space `' '`. Replaced globally with `REDACTED` (`Masking.CENSOR`).
- Free-text URL scrubber (`maskURLs`, `masking.ts:60-70`): runs after value masking, matches URLs (skipping ANSI SGR prefixes), delegates valid URLs to `Redactor`, and on unparseable URLs scrubs `://...@` userinfo and `?.*` query string with `REDACTED`.
- Structured value masking (`maskValue`, `masking.ts:151-171`): invokes `toJSON()` (and `toValue()` for ApiDOM `action` elements), masks every string leaf and any number whose stringified form equals `REDACTED` after masking, leaving object keys intact so JSON stays valid and keys never collide.
- `withoutUndefined()` (`masking.ts:135-143`) strips `undefined` members from `WorkflowExecutionResult` before by-name masking so unset outputs are not replaced with `'REDACTED'`.

#### Layer B: By-Name Masking (`packages/runner/src/observability/Redactor.ts`)
- **20 default case-insensitive wildcard patterns (`Redactor.defaultFields`, `Redactor.ts:82-103`):**
  `password`, `passwd`, `pwd`, `*secret*`, `*key`, `*token*`, `*session*`, `*credit*`, `*card*`, `*auth*`, `set-cookie`, `*principal*`, `pw`, `pass`, `connect.sid`, `cookie`, `AWSAccessKeyId`, `Signature`, `sig`, `X-Goog-Signature`.
- **Where it masks (`Redactor.ts:119-278`):**
  - Any object property name matching a pattern at any depth (headers, query params, bodies, outputs, nested dependencies/sub-workflows/transfers).
  - Any runtime expression key (e.g., `criterion.values['$steps.login.outputs.token#/value']`): parses expression via `@swaggerexpert/arazzo-runtime-expression` and tests the base field/header/input/output/component name AND every unescaped JSON Pointer token (`#namesRead`).
  - Any string that `URL.canParse()` accepts: masks `username`/`password` and matching query + fragment parameters (`#url`).
  - Request/response `body` fields (when sibling `headers` is a plain object): checks `Content-Type` (`#body`):
    - `*/json` or `*/*+json`: `JSON.parse` -> recursive field-by-field walk -> `JSON.stringify` (on parse failure -> whole `'REDACTED'`).
    - `application/x-www-form-urlencoded`: masks matching form params (`#params`).
    - Any other non-empty string body (XML, text, multipart, etc.) or non-plain object -> whole `'REDACTED'`.
  - Preserves ApiDOM elements, `Date`, and `Error` instances untouched (errors are **not** redacted by `Redactor`, though CLI `writeError()` runs `masking.text()` on stderr).

---

## 2. Audit of `@usearazzo/resolver`, `@usearazzo/validator`, and `@usearazzo/runner`

### 2.1 `@usearazzo/resolver` APIs and Compound Document Rules

Source root: `/Users/mohammedalama/Code/Me/arazzo-toolkit/packages/resolver/src/` (`1.0.1-alpha.44`, built on `@speclynx/apidom-reference` `^7.1.1`).

| Function | Input | Return Type | Error Type | Core Behavior & Source |
|---|---|---|---|---|
| `bundleArazzo(uri, opts?)` | path or HTTP(S) URL | `Promise<ParseResultElement>` | `BundleError` | Bundles external JSON Schema `$ref` resources into `components.inputs`, returning a single compound Arazzo document (`bundle/arazzo.ts:75-105`). |
| `bundleOpenAPI(uri, opts?)` | path or HTTP(S) URL | `Promise<ParseResultElement>` | `BundleError` | Hoists external `$ref` targets into OpenAPI `components.*` (and external Path Items into `components.pathItems`) for OpenAPI 2.0/3.0.x/3.1.x (`bundle/openapi.ts:76-113`). |
| `dereferenceArazzo(uri, opts?)` | path or HTTP(S) URL | `Promise<ParseResultElement>` | `DereferenceError` | Replaces all `$ref` and `$components.*` Reusable Object references inline (DAG or cyclic DCG). Optional `sourceDescriptions` traversal (`dereference/arazzo.ts:104-134`). |
| `dereferenceArazzoElement(el, opts?)` | `ParseResultElement` or child element | `Promise<T>` | `DereferenceError` | Dereferences an already-parsed document or child (e.g. `WorkflowElement`); uses `retrievalURI` metadata or requires `resolve.baseURI`, and `strategyOpts.parseResult` for child elements (`dereference/arazzo.ts:198-270`). |
| `dereferenceOpenAPI(uri, opts?)` / `dereferenceOpenAPIElement(el, opts?)` | URI / ApiDOM element | `Promise<ParseResultElement>` / `Promise<T>` | `DereferenceError` | OpenAPI 2.0/3.0.x/3.1.x counterparts (`dereference/openapi.ts:95-268`). |
| `resolveArazzo(uri, opts?)` / `resolveArazzoElement(el, opts?)` | URI / ApiDOM element | `Promise<ReferenceSet>` | `ResolveError` | Collects entry document + all externally `$ref`-reachable documents into a `ReferenceSet` without modifying or replacing references; ignores seeded `dereference.refSet` via `withoutSeededRefSet()` (`resolve/arazzo.ts:83-233`). |
| `resolveOpenAPI(uri, opts?)` / `resolveOpenAPIElement(el, opts?)` | URI / ApiDOM element | `Promise<ReferenceSet>` | `ResolveError` | OpenAPI 2.0/3.0.x/3.1.x counterparts (`resolve/openapi.ts:91-264`). |

**Exact Compound Document & Bundling Rules (verified from `resolver/README.md:23-25`, `bundle/arazzo.ts`, `test/bundle/fixtures/`):**
1. **Arazzo bundling (`bundleArazzo`):**
   - Uses `Arazzo1BundleStrategy` (plus OpenAPI 2/3.0/3.1 bundle strategies in `defaultOptions.bundle.strategies`).
   - External JSON Schema `$ref` (e.g., `workflows[0].inputs: { "$ref": "./inputs.json" }`) is hoisted into `components.inputs.<key>` with a `$id` URI (`https://example.com/schemas/inputs.json`), and the referencing `$ref` is rebased onto that `$id` (`test/bundle/fixtures/bundle/{root,inputs,bundled}.json`).
   - **Important distinction for `php-arazzo` Epic `#585` / `#84`:** `bundleArazzo` does **not** embed external OpenAPI/Arazzo `sourceDescriptions` into the Arazzo document (the Arazzo 1.0/1.1 spec has no inline field for OpenAPI documents in `sourceDescriptions`). `sourceDescriptions[].url` remains as written.
2. **OpenAPI bundling (`bundleOpenAPI`):**
   - Reference Object targets (e.g., `./limit.json` Parameter) are hoisted into the matching `components.<kind>` section (`#/components/parameters/limit`) and `$ref` is repointed (`test/bundle/fixtures/bundle-openapi/{root,bundled}.json`).
   - JSON Schema `$ref` targets carrying `$id` are hoisted into `components.schemas.<key>` and `$ref` is rebased onto the schema's `$id` (`test/bundle/fixtures/bundle-openapi-schema-id/{root,bundled}.json`).
3. **Source-description dereferencing (`dereferenceArazzo` + `test/dereference/source-descriptions.ts`):**
   - Controlled via `dereference.strategyOpts.sourceDescriptions` (default `false`; accepts `true` or `string[]` of source names) and `sourceDescriptionsMaxDepth` (default `+Infinity`). Also accepted under `strategyOpts['arazzo-1']`.
   - Dereferenced source descriptions are appended to the returned `ParseResultElement` (at indices `1..N`) with class `'source-description'` and metadata `name`, `type`, `retrievalURI`.
   - **Diamond vs cycle handling (`test/dereference/source-descriptions.ts:280-343`):** A shared document reached via a diamond path is dereferenced **once**; subsequent references get an info annotation (`already been dereferenced`) and `meta.get('parseResult')` pointing to the first result (0 warnings). A true circular chain emits a `warning` annotation (`already been visited`) with no `parseResult`.
4. **Relative path canonicalization:** All URI entry points resolve relative filesystem paths against `url.fromFileSystemPath(url.cwd())` (preserving `#`, `?`, `%` in CWD names) while preserving the caller's original `uri` string in error messages, and stamp `retrievalURI` metadata on the `ParseResultElement`.

---

### 2.2 `@usearazzo/validator` Summary

Source root: `/Users/mohammedalama/Code/Me/arazzo-toolkit/packages/validator/src/` (`1.0.1-alpha.44`).

- **APIs:** `validate(textDocument, context?)` and `validateURI(uri, context?, resolveOptions?)`, returning `Promise<Diagnostic[]>` (LSP `vscode-languageserver-types`); throws `ValidateError` only when `validateURI` cannot fetch/read the document (`ValidateError.ts:3-15`).
- **Namespace detection:** Uses `@speclynx/api-languageservice`'s `findNamespace(content)`; non-Arazzo documents emit a single `Error` diagnostic with code `ApilintCodes.ARAZZO_NOT_DETECTED` (`validate.ts:105-121`).
- **Default validation context (`defaultLanguageServiceContext`, `validate.ts:28-61`):**
  - `semanticValidation: true`, `referenceValidation: true`, `semanticLinting: true`, `betterAjvErrors: true`.
  - `jsonSchemaValidation: false` (opt-in; registers both `Arazzo1JsonSchemaValidationProvider` for 1.0.x and `Arazzo11JsonSchemaValidationProvider` for 1.1.0, both overriding `validate()` to stamp `code = 'json-schema'`, `json-schema-provider.ts:17-59`).
  - `parseContext.fileAllowList: [/\.json$/i, /\.ya?ml$/i]` (RegExp instead of globs so dotfiles like `.petstore.yaml` are allowed).
  - `parseContext.arazzo.sourceDescriptionsResolution: true`.
  - `validateURI` automatically sets `validationContext.baseURI = canonicalURI` so relative `sourceDescriptions[].url` resolve against the document location (`validate-uri.ts:122-126`).

---

### 2.3 `@usearazzo/runner`: Cross-Document Workflow Semantics, Control Flow & Observability

Source root: `/Users/mohammedalama/Code/Me/arazzo-toolkit/packages/runner/src/` (`1.0.1-alpha.44`).

#### A. Cross-Document Workflow References (`$sourceDescriptions.<name>.<workflowId>`)
Sources: `ArazzoWorkflowLocatorNormalizer.ts`, `SourceDescriptionsLocatorNormalizer.ts`, `WorkflowExecutor.ts`, `WorkflowCallStack.ts`, `StepExecutor.ts`, `DocumentRegistry.ts`.

1. **Four supported positions (`ArazzoWorkflowLocatorNormalizer.ts:59-67`):**
   - Sub-workflow step `step.workflowId` (`WorkflowExecutor.ts:1713-1734`)
   - Workflow `dependsOn[]` entries (`WorkflowExecutor.ts:1672-1679`)
   - `goto` action `workflowId` one-way transfer (`WorkflowExecutor.ts:1027-1035,1880-1894`)
   - `retry` failure action `workflowId` repair reference (`WorkflowExecutor.ts:1433-1476,1880-1894`)
2. **Parsing & classification (`ArazzoWorkflowLocatorNormalizer.ts:119-176`):**
   - Any string not starting with `$` is a local `workflowId` in the referencing document.
   - Any string starting with `$` MUST parse via `parseRuntimeExpression()` as a whole `SourceDescriptionsExpression` (`$sourceDescriptions.<name>.<workflowId>`). Anything else starting with `$` throws `ExecutionError.InvalidWorkflowReference` (note: `$sourceDescriptions.<name>#/json/pointer` is explicitly rejected here).
   - Source descriptions are **not** trusted by declared `type`: the normalizer resolves the URI via `document.resolveSourceDescriptionURI(sourceName)`, lazily acquires the document from `DocumentRegistry` (LRU cache with entry document pinned and concurrent-load deduplication, `DocumentRegistry.ts:43-96`), and checks `ArazzoDocument.is(source)`. Errors: `SourceDescriptionNotFound`, `SourceDescriptionNotArazzo`, `WorkflowNotFound`.
3. **Document-scoped invocation vs bare-ID state (`WorkflowExecutor.ts:543-553,622-630,1708-1710`):**
   - Each `WorkflowInvocation` carries its own `document: ArazzoDocument`. When execution enters a foreign workflow, all of its local workflow lookups, step operation lookups (`StepExecutor.forDocument(document)`), `$components.*`, and `$sourceDescriptions.*` expressions resolve against the **foreign owning document**.
   - **State keying caveat:** Runtime expression grammar only permits bare `$workflows.<workflowId>`, so `state.setWorkflow()` keys by the bare `locator.workflowId` (`WorkflowExecutor.ts:1462,1609,1761`).
   - **Qualified internal identity (`{documentURI}#{workflowId}`):** Call-stack cycle detection (`WorkflowCallStack.ts:100-119`), `dependencyRuns` memoization (`WorkflowExecutor.ts:518-529,1570`), and the per-run normalized-workflow cache (`WorkflowExecutor.ts:531-536,2008`) all key by `(documentURI, workflowId)` so identical workflow IDs in different documents never falsely collide or trigger false cycles.
   - **Display paths:** `WorkflowCallStack.path` formats entry-document frames as bare `workflowId` and foreign-document frames as `{documentURI}#{workflowId}` (`WorkflowCallStack.ts:87-93`).
4. **`executeOptions` resolution across documents (`WorkflowExecutor.ts:751-808`):**
   - Keyed by entry-document source description `name` (validated upfront before step 1: rejects missing names, Arazzo sources, and non-object values).
   - For a step in a foreign Arazzo document (or a step reaching an OpenAPI document via a different alias or literal URL), the runner falls back to finding the unique `executeOptions` entry targeting the same canonical OpenAPI `document.uri`; throws `ExecutionError.AmbiguousExecuteOptions` if multiple entries configure that same OpenAPI URI.
   - `dependencyInputs` is keyed by the exact `dependsOn` string as written (bare ID or full `$sourceDescriptions.<name>.<workflowId>` expression, `WorkflowExecutor.ts:203-216,1595`).

#### B. Control-Flow, Preflight, Retries & Error Taxonomy
Sources: `WorkflowExecutor.ts`, `StepExecutor.ts`, `StepTransitionInterpreter.ts`, `StepRetryRunner.ts`, `ExecutionError.ts`.

- **Preflight checks before any prerequisite or network call (`WorkflowExecutor.ts:938-974`):**
  1. `WorkflowInputsResolver` fills JSON Schema `default`s (recorded separately in `result.inputDefaults`, never exposing caller-supplied inputs in result objects).
  2. `WorkflowInputsValidator` validates resolved inputs (if `inputsValidator` is configured and `validateInputs !== false`); throws `InvalidInputsError` with structured `SchemaViolation[]` (including nested `alternatives` for `oneOf`/`anyOf`).
  3. `#orderedSteps()` validates `steps` is a non-empty array of `StepElement`s (`MalformedSteps`).
  4. `#validateWorkflowOutputsShape()` validates `outputs`, if present, is a map (`ResolverError.MalformedOutputs`) — note: checks **map shape**, not expression AST targets (compare `php-arazzo` `#80`, which went further with AST/target validation!).
  5. `StepExecutor.assertSuccessCriteria()` checks every step's `successCriteria` is absent or a list of Criterion Objects.
  6. `#assertActionParameters()` checks every workflow-level and step-level action's `parameters` is a list and contains no inline `in` field (transcluded `$components.parameters` marked with `ref-fields` metadata are allowed).
  7. `#dependencyRefs()` validates and resolves every `dependsOn` entry up front before running the first dependency (`WorkflowExecutor.ts:1648-1680`).
- **One-way `goto` transfer (`WorkflowExecutor.ts:352-448,1018-1037,1247-1265`, `StepTransitionInterpreter.ts:103-121`):**
  - `goto` declaring both `stepId` and `workflowId` throws `AmbiguousTarget`; declaring neither throws `GotoTargetMissing`.
  - `goto` to `workflowId` yields `{ kind: 'transfer', workflowId }`. The caller resolves action `parameters` against `outcome.actionContext` (post-request context + fresh step outputs), runs the target via `'goto'`, stops its own step loop, leaves its own `outputs` as `{}`, sets `status: 'transferred'`, attaches `transferredTo`, and eagerly propagates `settledStatus = transferredTo.settledStatus`. Helper `settledResult(result)` iteratively walks `transferredTo` to the terminal result.
  - Note: a `goto` transfer joins the call stack (`maxWorkflowDepth` + cycle check) but is **not** charged an extra unit against `maxSteps` (`WorkflowExecutor.ts:609-611`).
- **`retry` chains & repair references (`StepRetryRunner.ts:171-285`, `WorkflowExecutor.ts:1412-1526`):**
  - Per-action `retriesSpent` map keyed by the `FailureActionElement` instance; default `retryLimit = 1`, `retryAfter` in seconds (`<= 0` or `NaN` skips sleep).
  - Exhausted `retry` falls through to the next matching action in `outcome.matchedActions` (which may be another `retry` with its own budget, or `goto`/`end`).
  - Repair reference (`stepId` or `workflowId`, mutually exclusive — both throws `AmbiguousTarget`): runs **once per firing**, **after** `retryAfter` wait and **before** the next attempt.
  - `workflowId` reference charges 1 budget unit for entry (plus its steps), resolves action `parameters` against the failing attempt's `actionContext`, runs via `'retry'`, writes `state.setWorkflow()`, and records `RetryReferenceRecord`.
  - `stepId` reference runs one attempt of the named step in the same workflow (charged to budget, no `onSuccess`/`onFailure` interpreted), writes `state.setStepOutputs()`.
  - **Crucial spec nuance (`WorkflowExecutor.ts:1405-1410`, `RetryReferenceRecord` at `273-280`):** A failed repair reference does **not** abort the retry chain; retry proceeds regardless because the spec speaks of reference *completion*, not success (bounded by `retryLimit`).
  - **Sub-workflow retry input pinning (`WorkflowExecutor.ts:1723-1757,1832-1843`):** On retries of a sub-workflow step, `$steps` and other `$workflows` entries are read live (so a repair reference's new token is visible!), while `$workflows.<subWorkflowId>` is pinned to its pre-step value so retry attempts don't read their own prior failed attempt's output.
- **`dependsOn` semantics (`WorkflowExecutor.ts:1548-1630`):**
  - Memoized per run in `scope.dependencyRuns` keyed by `{documentURI}#{workflowId}` — only non-`failed` dependencies are memoized. Sub-workflow step calls do **not** satisfy `dependsOn`.
  - `runDependencies: false` applies **only** to the root workflow (`via === 'root'`); sub-workflows always run their own prerequisites.
  - Failed dependency returns `status: 'failed'` (not a throw) and stops remaining dependencies and steps.
- **Budgets, depth & cancellation:**
  - `maxSteps` defaults to `1000` (shared across entire call tree, `StepBudget`).
  - `maxWorkflowDepth` defaults to `32` (`WorkflowDepth`). Cycle check runs **before** depth check, distinguishing `DependsOnCycle` (all closing edges are `dependsOn`) from `WorkflowCycle` (any `step`/`retry`/`goto` edge in loop).
  - `AbortSignal` is checked at workflow entry, step attempt start/catch, `goto` transfer, retry reference, workflow end, `retryAfter` timer, and forwarded into transport `executeOptions` (`ExecutionError.Aborted`).
  - Total of **27 typed `ExecutionError` reasons** (`ExecutionError.ts:15-67`).

#### C. Redactor & Observer Seams
Sources: `observability/{ArazzoRunnerEvent,EventChannel,WorkflowExecutionEvent,OpenAPIOperationEvent,DocumentRegistryEvent,Redactor,combineObservers,instrument}.ts` and subpath exports in `runner/package.json:42-81`.

- **21 discriminated events (`ArazzoRunnerEvent`):**
  - **Workflow (14):** `workflow:start`, `workflow:settled`, `workflow:normalize:start`, `workflow:normalize:settled`, `dependency:start`, `dependency:settled`, `step:start`, `step:attempt`, `criterion:evaluated`, `action:selected`, `retry:wait`, `retry:reference:start`, `retry:reference:settled`, `step:settled`.
  - **OpenAPI Operation (5):** `openapi:operation:normalize:start`, `openapi:operation:normalize:settled`, `openapi:operation:assembled`, `openapi:operation:request:start`, `openapi:operation:request:settled`.
  - **Document Registry (2):** `document:load:start`, `document:load:settled`.
- **Delivery guarantees (`EventChannel.ts`, `ArazzoRunnerEvent.ts`):**
  - Synchronous, never awaited; throwing aborts the run (CLI reporters wrap their observers in `try/catch`).
  - Zero-allocation fast path when `hasObservers === false`.
  - Plain objects/arrays are deep-cloned and `Object.freeze()`d per emission (safe against `__proto__` pollution via `Object.defineProperty`).
  - Request/response bodies are **omitted** from `openapi:operation:request:{start,settled}` unless `captureBodies: true` is passed to `ArazzoRunner.load()`.
  - `workflow:start` and `step:start` always emit matching `:settled` events even on thrown errors (carrying `error`).
- **Composition & global instrumentation:**
  - `combineObservers(...observers)` fans out synchronously in order.
  - `instrument({ observer, wrap })` registers process-wide hooks on `globalThis[Symbol.for('@usearazzo/runner/observability/instrument')]` so ESM/CJS builds share one registry. `traced()` wraps workflows and steps in `wrap` callbacks (enabling OpenTelemetry active-span propagation into HTTP `fetch` spans).
- **Optional subpath adapters:**
  - `@usearazzo/runner/observability/logging`: `loggingObserver(logFn, { redactor?, levels? })` — always redacts via `Redactor` (no unmasked mode), maps event types to `debug`/`info`/`warn`/`error`.
  - `@usearazzo/runner/observability/stream`: `eventStream({ redactor? })` — always redacts via `Redactor`, exposes `AsyncIterable<ArazzoRunnerEvent>` and WHATWG `ReadableStream`.
  - `@usearazzo/runner/observability/opentelemetry`: `ArazzoRunnerInstrumentation` — uses `instrument()` to create `INTERNAL` workflow/step spans with `arazzo.*` attributes and span events (never records inputs, outputs, criterion values, or request payloads).
  - `@usearazzo/runner/schema-validation/hyperjump`: `HyperjumpSchemaValidator` (optional peer dep).

---

## 3. Current `php-arazzo` CLI Gap Snapshot (Primary Source)

Verified directly against `packages/cli/src/Console/Command/{RunCommand,ValidateCommand}.php`, `Console/Config/ValidateConfigLoader.php`, and `Console/Run/{RunExecutor,RunPreflight,RunOutputRenderer}.php`:

| Area | `php-arazzo` Current State | `@usearazzo/cli` State |
|---|---|---|
| Commands | `run`, `validate`, `list-workflows`, `explain`, `render` (`Application.php`) | `validate`, `run-workflow` |
| `run` flags | `-w/--workflow`, `-s/--step`, `--no-deps`, `--parallel`, `-i/--input` (JSON or `@file.json`), `--rate-limit`, `--rate-burst`, `--max-concurrency`, `--rate-limit-scope`, `--rate-limit-fail-fast` (`RunCommand.php:31-45`) | `-w/--workflow-id`, `--inputs` (`{json}` or YAML/JSON file), `--server <[source=]url>` (repeatable), `--no-validate-inputs`, `--timeout <ms>`, `--max-steps <n>`, `--verbose`, `--no-mask-secrets`, `--json`, `-r/--reporter <name=file>`, `-c/--config`, `--no-js-config` |
| `validate` flags | `-s/--severity`, `--disable-rule`, `--enable-rule`, `--strict`, `--no-strict`, `--conformance`, `-c/--config`, `--resolve-sources` (`ValidateCommand.php:32-84`) | `-f/--format <stylish\|json>`, `--json`, `-o/--output <file>`, `-c/--config`, `--no-js-config`, `--json-schema-validation`, `--max-problems <n>`, `--fail-severity <error\|warning\|info\|hint>` |
| Config loader | `ValidateConfigLoader.php:12-37`: `arazzo.validate.php` / `arazzo.json` only, returns `ValidatorPolicy` only; `RunExecutor` hardcodes `ExecutionPolicy::default()` (`RunExecutor.php:74`) and has **no config file support** | Unified `usearazzo.config.{js,mjs,cjs}` + `.?usearazzo.{yaml,yml,json}` covering both `languageService` and `runner.{load,execute}`, plus `--no-js-config` / `USEARAZZO_JS_CONFIG=false` |
| Reporters & masking | `RunOutputRenderer.php:20-46`: plain text lines + raw `json_encode($value)` outputs; **no JSON reporter, no file reporter, no exchange capture, no secret masking** | Streaming `stylish` + `json` + repeatable `-r name=file`, `--verbose` exchange capture, by-value + by-name redaction ON by default |
| Exit codes | `Command::SUCCESS` (`0`), `Command::FAILURE` (`1`), `Command::INVALID` (`2` only on bad `--severity` in `validate`) | `validate`: `0`/`1`; `run-workflow`: `0` (completed) / `1` (failed) / `2` (could not run) / `130` (SIGINT) |
| Remote URL documents | `RunPreflight.php:30-31` calls `chdir(dirname($file))` (breaks relative `@file.json`, tracked in `#562`); local file oriented | Native `http(s):` / `file:` / relative path resolution across `validate` and `run-workflow` |

---

## 4. Live GitHub Issue Audit & Overlap with Epic `#585`

Verified live via `gh issue view` on **2026-12-07** (plus blocker `#79`).

| Issue | Live State | Closed Date | Title | Labels | Overlap with Epic `#585` (`R1`–`R5`, `D1`–`D5`) & Disposition Notes |
|---|---|---|---|---|---|
| [#79](https://github.com/PHP-Arazzo/php-arazzo/issues/79) *(ref blocker)* | **CLOSED** | 2026-11-16 | `fix(validation,runner): reject ambiguous goto and retry actions declaring both stepId and workflowId` | — | **Resolved prerequisite** that previously blocked `#81` and `#82`. Both are now unblocked. |
| [#80](https://github.com/PHP-Arazzo/php-arazzo/issues/80) | **CLOSED** | 2026-11-17 | `feat(runner): preflight validate workflow outputs shape before prerequisite/step execution` | `package:runner`, `priority:high`, `level:story`, `kind:feature` | **Already shipped** (child of `#137`). No overlap remaining for `#585`. Note: `#80` validates output expression AST/targets (stronger than toolkit's map-shape check). |
| [#81](https://github.com/PHP-Arazzo/php-arazzo/issues/81) | **OPEN** | — | `feat(runner): support step-level goto to workflowId as one-way transfer` | `package:runner`, `priority:high`, `level:story`, `needs-info`, `kind:feature`, `arazzo:v1.0.0` | **Direct prerequisite for `#83` and `#585` `R4`/`D4`**. Child of `#137`. Currently labeled `needs-info` and still lists `#79` as blocker (stale — `#79` is closed). Note toolkit nuance: `result.outputs` stays `{}` on transferred caller while `settledStatus`/`transferredTo` expose target outcome (`#81` AC currently says "Final `ExecutionResult` yields outputs from the target workflow" — reconcile in `D4`). |
| [#82](https://github.com/PHP-Arazzo/php-arazzo/issues/82) | **OPEN** | — | `feat(runner): implement retry action repair reference execution with budget accounting` | `package:runner`, `package:runtime`, `priority:high`, `level:story`, `kind:feature` | **Direct overlap with `#585` `R4`/`D4`**. Child of `#137`; unblocked since `#79` is closed. **Critical spec mismatch to flag:** `#82` AC says *"if the repair reference itself fails, failure handling runs on that failure"*, whereas Arazzo 1.0.1 and `arazzo-toolkit` (`WorkflowExecutor.ts:1405-1410`) proceed with the retry upon reference *completion* regardless of reference success. |
| [#83](https://github.com/PHP-Arazzo/php-arazzo/issues/83) | **OPEN** | — | `feat(runner,sources): support cross-document workflow references ($sourceDescriptions.{name}.{workflowId})` | `package:runner`, `package:sources`, `priority:normal`, `level:story`, `kind:feature` | **100% overlap with `#585` `R4`/`S4`/`D4`**. Child of `#137`, blocked by `#81`. Covers `ArazzoWorkflowLocator` + `WorkflowLocatorNormalizer` across sub-workflow steps, `dependsOn`, `retry`, and `goto`. Should be aligned/linked under `D4` rather than duplicated. |
| [#84](https://github.com/PHP-Arazzo/php-arazzo/issues/84) | **OPEN** | — | `feat(document): implement Arazzo document bundling API and CLI command` | `package:cli`, `package:document`, `priority:normal`, `level:story`, `kind:feature` | **100% overlap with `#585` `R3`/`S3`/`D4`**. Currently scoped to `packages/document/src/Bundler/ArazzoBundler` + `arazzo bundle <path> --output --format [yaml\|json]`. **Key tension with `#585` `D4`:** `D4`'s default proposes `packages/sources` owning the bundler/resolver facade, whereas `#84` places `ArazzoBundler` in `packages/document`. Reconcile in `D4` and update/supersede `#84`. |
| [#85](https://github.com/PHP-Arazzo/php-arazzo/issues/85) | **OPEN** | — | `feat(cli): add stylish and json formatters to arazzo validate CLI command` | `package:cli`, `priority:low`, `level:story`, `kind:feature` | **Direct overlap with `#585` `R2`/`S2`/`D2`**. Covers `--format stylish\|json`, `JsonFormatter`, `StylishFormatter`, and `--max-warnings` (note: `@usearazzo/cli` uses `--fail-severity`, `--max-problems`, `--json`, `-o/--output` instead of `--max-warnings`). Expand/supersede `#85` under `D2` to avoid divergent flags. |
| [#86](https://github.com/PHP-Arazzo/php-arazzo/issues/86) | **OPEN** | — | `test(conformance): vendor cross-ecosystem control flow, retry, and cross-document test fixtures` | `testing`, `package:core`, `priority:low`, `level:story`, `kind:chore` | **Direct verification tail for `#585` `S4`** (and `#137`). Blocked by `#81`, `#82`, `#83`. Vendors `workflow-control-flow.arazzo.yaml`, `cross-document.arazzo.yaml`, and `cross-document-child.arazzo.yaml` from `arazzo-toolkit/packages/runner/test/fixtures/`. Keep as the closing conformance gate after `#81`–`#83`. |
| [#137](https://github.com/PHP-Arazzo/php-arazzo/issues/137) | **OPEN** | — | `[Epic] Runner execution semantics & cross-document references` | `level:epic`, `kind:feature` | **Sibling epic owning `#80`–`#83`**. `#585` `R4`/`S4` depends on `#137` completing (`#81`, `#82`, `#83` remain open; `#80` closed). Coordinate rather than duplicate runner implementation stories. |
| [#496](https://github.com/PHP-Arazzo/php-arazzo/issues/496) | **OPEN** | — | `chore(cli): Public release CLI ergonomics, runnable READMEs, and documentation readiness` | `package:cli`, `priority:high`, `level:epic`, `kind:chore` | **Sibling CLI epic (`DX-01`–`DX-07`)** owning `#562`, `#564`, `#565` plus README accuracy. Touches the same `packages/cli` files (`RunPreflight`, `ValidateCommand`, `RunExecutor`) as `#585` `R1`/`R2`. Sequence `#562` ahead of (or folded into) `#585` CLI config/URL refactors to avoid merge conflicts. |
| [#562](https://github.com/PHP-Arazzo/php-arazzo/issues/562) | **OPEN** | — | `fix(cli): fix RunPreflight chdir breaking relative --input @file.json and stop ValidateCommand swallowing --resolve-sources errors` | `package:cli`, `priority:high`, `level:story`, `kind:bugfix` | **High-conflict overlap with `#585` `R1`/`R2` (`D1`/`D2`)**. `RunPreflight::load()`'s `chdir()` breaks both relative `--input @file` and relative `--config`/`--reporter` paths; `ValidateCommand` silently swallowing `--resolve-sources` errors directly affects `R2` CI reliability. Land `#562` first or fold into the CLI preflight/config wave. |
| [#564](https://github.com/PHP-Arazzo/php-arazzo/issues/564) | **OPEN** | — | `fix(cli): fix RenderCommand write checks/unknown workflow, CliRunner retry delay, CliExecutionStore resume, and OpenAiClient/ArazzoGenerator errors` | `package:cli`, `priority:high`, `level:story`, `kind:bugfix` | **Low direct overlap with `#585`** (targets `RenderCommand`, `MermaidRenderer`, `CliRunner`, `CliExecutionStore`, `OpenAiClient`, `ArazzoGenerator`). Only shares `packages/cli` test suite and error-handling conventions. Can proceed independently under `#496`. |
| [#565](https://github.com/PHP-Arazzo/php-arazzo/issues/565) | **OPEN** | — | `chore(cli): support Composer $_composer_autoload_path in bin/arazzo, fix --rate-burst, refresh architecture docs, and clear fake-test violations` | `package:cli`, `priority:normal`, `level:story`, `kind:chore` | **Partial overlap with `#585` `R1`/`R5`**: touches `bin/arazzo`, `RunExecutor.php` (`--rate-burst` validation), and `docs/architecture/` + `ConformanceTest.php` (also touched by `#86`). Sequence cleanly with `#585` `RunExecutor` changes. |

---

## 5. Key Design Surprises & Actionable Takeaways for Epic `#585` (`D1`–`D5`)

1. **No `bundle` command exists in `@usearazzo/cli` yet — bundling lives only in `@usearazzo/resolver`:** And `bundleArazzo()` only hoists external JSON Schema `$ref` targets into `components.inputs` (leaving `sourceDescriptions[].url` intact). `D4` should decide explicitly whether `php-arazzo`'s `arazzo bundle` matches `bundleArazzo` (JSON Schema `$ref` hoisting only) or also offers an opt-in multi-document/OpenAPI bundling mode, and resolve the package-ownership conflict between `#84` (`packages/document`) and `#585` `D4` (`packages/sources`).
2. **Two spec-semantics mismatches exist in open issues `#81` and `#82`:**
   - `#82` says a failed retry repair reference triggers failure handling on the repair failure; `arazzo-toolkit` (`WorkflowExecutor.ts:1405-1410`) proceeds to retry upon repair completion regardless of repair success.
   - `#81` says the final `ExecutionResult` yields the target workflow's outputs directly; `arazzo-toolkit` keeps the caller's `outputs` as `{}` and nests the target under `transferredTo` while exposing `settledStatus` + `settledResult()`.
   Both should be explicitly decided in `D4` before `#81`/`#82` are implemented.
3. **`@usearazzo/cli` treats secret-leak prevention as a cross-cutting invariant, not a post-processing filter:** Even YAML/JSON parse errors (`parse.ts`) and missing `--inputs` file errors (`inputs.ts`) are deliberately written to avoid echoing input text or exception causes, and `withoutUndefined()` runs before redaction so unset outputs never become `"REDACTED"`. `D3` should carry these exact invariants into `php-arazzo`'s PSR-14 / redaction decorator design.
4. **Config security (`--no-js-config` / `USEARAZZO_JS_CONFIG=false`) uses strict tri-state env parsing:** Rejecting empty strings and typos (instead of defaulting to `true`) is a high-value CI safeguard for `D1`'s `--no-php-config` / `ARAZZO_PHP_CONFIG` guard.
5. **CLI ergonomics differences worth reconciling explicitly in `D2`:**
   - `@usearazzo/cli` rejects duplicate `--inputs`, `--workflow-id`, and duplicate `--server` for the same source (no silent "last one wins").
   - `@usearazzo/cli` distinguishes `validate` exit codes (`0`/`1`) from `run-workflow` (`0`/`1`/`2`/`130`), and makes `validate --output` write failure fatal (`1`) while `run-workflow --reporter` write failure is a non-fatal warning.
   - `@usearazzo/cli` prevents `--output` / `--reporter` from clobbering input/config/document files via device+inode checks (`wouldOverwriteInput`), and allows `--server source=https://{env}.example.com` templates without failing URL parsing.
   - `php-arazzo` already exceeds `@usearazzo/cli` on command breadth (`list-workflows`, `explain`, `render`, `--step`, `--parallel`, rate-limiting, multi-protocol) and validator rule customization (`--severity`, `--disable-rule`, `--enable-rule`, `--strict`, `--conformance`). `D2` should preserve all canonical `php-arazzo` flags (`C1`) while adding `@usearazzo/cli` parity options and optional aliases cleanly.
