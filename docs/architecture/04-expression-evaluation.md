# 04 — Expression Evaluation

## Purpose

Technical deep-dive into how Arazzo runtime expressions (`{$inputs.foo}`, `{$steps.bar.outputs.id}`, `{$response.body#/id}`, ...) are parsed and resolved, how JSONPath/XPath/regex selectors fit in, and how state is preserved and read across steps — including concurrently-executed ones.

## Two resolution mechanisms: Expression vs Selector

The parser (doc 02) produces one of two types for any dynamic value:

- **`Spec\Expression`** — a runtime-expression *string* like `{$steps.step1.outputs.id}`, produced whenever a scalar value matches `/^\{\$.+\}$/` (or, for certain always-dynamic fields like `outputs` map values, unconditionally). Lazily compiled to an AST on first use via `Expression::ast()`.
- **`Spec\Selector`** — a structured `{selector, type, context}` object, used for `successCriteria` and `outputs` entries that need JSONPath (`$.foo.bar`), XPath, or regex extraction against a *context* (often a response body) rather than a fixed expression grammar. Evaluated by `Runner\Evaluation\SelectorEvaluator`, not `ExpressionEvaluator`.

Both ultimately read from the same source of truth: the current `WorkflowContext`.

## The expression grammar and AST

`Alama\Arazzo\Expression\` (note: **not** under `Runner/`) contains a small hand-written `Lexer`/`Parser`/`Token` pipeline that turns an expression's raw text into one of the AST node types under `Expression/Ast/`:

```mermaid
flowchart LR
    RAW["raw string<br/><small>'{$steps.auth.outputs.token}'</small>"] -->|"matches /^\{\$.+\}$/<br/>at parse time"| EXPR["Spec\\Expression<br/><small>lazy: compiled on first ast()</small>"]
    EXPR --> LEX["Expression\\Lexer<br/><small>→ Token[]</small>"]
    LEX --> PARSE["Expression\\Parser"]
    PARSE --> AST["Ast node<br/><small>InputRef · StepRef · WorkflowRef · …</small>"]
    AST --> EVAL["Evaluation\\ExpressionEvaluator<br/><small>reads WorkflowContext</small>"]
    EVAL --> VAL["value (or null)<br/><small>missing data never throws</small>"]

    INTERP["StringInterpolator<br/><small>'Bearer {$steps.a.outputs.t}'</small>"] -.->|embedded exprs| EXPR
```

| AST node | Matches |
|---|---|
| `InputRef` | `$inputs.name` (optionally with a JSON Pointer suffix) |
| `StepRef` | `$steps.stepId.<part>` — see below |
| `WorkflowRef` | `$workflows.workflowId.<inputs\|outputs>.name` |
| `ComponentRef` | `$components.parameters.name` |
| `SourceRef` | `$sourceDescriptions.name.<url\|type>` |
| `SelfRef` | `$self` |
| `HttpMetaRef` | `$statusCode`, `$method`, `$url` (of the *current* step) |
| `MessageRef` | `$message.<header\|payload>` (AsyncAPI steps) |

### Vendored ABNF grammar and oracle

The Arazzo runtime-expression grammar is vendored as an ABNF (RFC 5234) artifact, transcribed from the specification text:

- `packages/expression/resources/grammar/arazzo-runtime-expression-1.0.1.abnf` — Arazzo 1.0.1
- `packages/expression/resources/grammar/arazzo-runtime-expression-1.1.0.abnf` — Arazzo 1.1.0

Each file carries a provenance header (spec version, source URL, retrieval date). The grammar is executable in tests as an oracle:

- `AbnfGrammar` parses the ABNF and flags undefined rule references.
- `AbnfRecognizer` backtracking-matches inputs against a rule.
- `AbnfGenerator` seeds and depth-bounds generation of valid strings.
- `AbnfMutator` produces single-character edits for differential testing.

The `AbnfDifferentialTest` mechanically compares the hand-written `Parser` against the ABNF oracle: generated strings must be accepted by the parser, and mutated strings must produce oracle/parser agreement. Residual divergences are recorded in `packages/expression/tests/fixtures/conformance/divergences.json` with a class (`bug`, `leniency`, or `ambiguity`) and a reason.

### Conformance corpus

A language-agnostic conformance corpus lives at
`packages/expression/tests/fixtures/conformance/expressions/`, one JSON file per topic
(`inputs`, `steps`, `request-response`, `workflows`, `sources-components`, `embedded`, `invalid`).
Every entry carries an expected outcome and — for valid entries — the expected reference projection. The `ExpressionCorpusTest` runs every entry through `Parser::parse()` and `mapToExpressionReference()`, asserting valid entries parse and project as expected and invalid entries throw `ExpressionSyntaxException` with a real byte offset.

```mermaid
flowchart TD
    STEPREF["Ast\\StepRef<br/><small>stepId + part</small>"]
    STEPREF --> REQ["RequestPart"]
    STEPREF --> RESP["ResponsePart<br/><small>httpPart + jsonPointer</small>"]
    STEPREF --> OUT["OutputPart<br/><small>outputName + jsonPointer</small>"]
    STEPREF --> IN["InputPart"]

    style STEPREF fill:#e8f0fe,stroke:#4285f4;
```

`StepRef` further carries a `part`, one of `RequestPart`, `ResponsePart`, `OutputPart`, or `InputPart` — e.g. `{$steps.step1.response.body#/data/id}` parses to a `StepRef(stepId: 'step1', part: ResponsePart(httpPart: 'body', jsonPointer: '/data/id'))`.

## Evaluating an AST: `ExpressionEvaluator`

`Runner\Evaluation\ExpressionEvaluator::evaluate(Expression $expression, EvaluationContext $context)` pattern-matches on the AST node type and reads from `EvaluationContext->workflowContext` (a `Runner\Context\WorkflowContext`) plus, where relevant, `EvaluationContext->currentStepId` and `->document`. Some representative cases:

- **`InputRef`** → `$context->workflowContext->getInputs()[$ast->name]`, optionally narrowed by `JsonPointer::resolve()` if the expression had a `#/...` suffix.
- **`StepRef` + `ResponsePart`** → reads `$stepData['response']['body'|'headers'|'statusCode']` from `WorkflowContext::getSteps()[$targetStepId]`, where `$targetStepId` defaults to the *current* step if the expression omitted an explicit step ID (self-reference, e.g. within a step's own `outputs`).
- **`StepRef` + `OutputPart`** → reads `$stepData['outputs'][$part->name]`, itself possibly narrowed by a JSON Pointer — this is how one step's declared `outputs` become readable as `{$steps.X.outputs.Y}` in a later step.
- **`WorkflowRef`** → reads `WorkflowContext::getWorkflows()[$workflowId][$partKind][$name]`, populated via `WorkflowContext::withWorkflowData()` when a (sub-)workflow's `inputs`/`outputs` are recorded.
- **`SourceRef`** → looks up `ArazzoDocument::$sourceDescriptions` by name and returns `url` or `type`.

All missing-data cases resolve to `null` rather than throwing — an expression referencing a step that hasn't run yet, or an output key that was never set, simply evaluates to `null`. Callers (e.g. `evaluateSuccessCriteria`) are expected to handle `null` meaningfully rather than relying on the evaluator to fail loudly.

### Component and source reference resolution

`ComponentRef` resolves entries under `WorkflowContext::getComponents()`, keyed by component type. The spec defines three component types:

| Form | Spec says | We resolve |
|------|-----------|------------|
| `$components.parameters.name` | parameter value | ✅ yes |
| `$components.successActions.name` | success action object | ✅ yes |
| `$components.failureActions.name` | failure action object | ✅ yes |

`SourceRef` resolves entries under `ArazzoDocument::$sourceDescriptions`, keyed by source name, then narrowed by sub-path:

| Form | Spec says | We resolve |
|------|-----------|------------|
| `$sourceDescriptions.name.url` | source URL | ✅ yes |
| `$sourceDescriptions.name.type` | source type | ✅ yes |

`SourceDescription` exposes only `name`, `url`, and `type`, so `url` and `type` are the only sub-paths — both are implemented.

`MessageRef` reads from the current step's HTTP response (headers via `$message.header.<name>`, body via `$message.payload#/json-pointer`). No separate message transport populates a `message` key in step data — see `StepReferenceResolver::message()`. This is by-design: if a future spec version or runner protocol introduces true message transports, `$message.*` resolution can be extended there without changing the expression grammar.

### Bounded AST cache and positioned errors

`ExpressionEvaluator` caches parsed ASTs in a bounded `AstCache` (per-engine, no static state, FIFO eviction at 256 entries) keyed by the raw expression string. `ExpressionDependencyProvider` holds one evaluator per engine, so the cache survives across `evaluate()` calls. `ConditionEvaluator` applies the same policy to parsed conditions through its bounded `ConditionCache`, keyed by the condition string. Only successful parses are cached; syntax errors are re-thrown fresh on each call. This means repeated evaluation of the same expression or condition parses once — important for long-lived queue workers — without leaking memory.

Syntax errors (`ExpressionSyntaxException`) now carry a real zero-based byte offset of the offending token and the offending fragment text, instead of the previous `-1` offset and empty fragment. Offsets are sourced from lexer tokens, so every parse failure reports exactly where it occurred.

### Embedded expression splitting

`ExpressionInterface::parseEmbedded(string $raw, SpecVersion $version = SpecVersion::V1_0)` returns ordered `EmbeddedSegment` records (literal vs expression, bare text, byte offset). Each expression segment is validated with the same `Parser` used for bare expressions, and unterminated or invalid expressions throw `ExpressionSyntaxException` with the absolute offset of the opening delimiter. The splitting policy is version-explicit because the vendored grammars disagree:

| Spec version | Grammar source | Embedded form | `${...}` spelling | `}` inside a JSON Pointer |
| --- | --- | --- | --- | --- |
| 1.0.x | `arazzo-runtime-expression-1.0.1.abnf` has no `embedded-expression` rule; prose only | `{$expression}`; first `}` closes | accepted as a legacy compatibility extension | legal in the 1.0.1 `json-pointer` ABNF, but the prose defines no delimiter, so the first `}` still closes; use a bare expression for such a pointer |
| 1.1.x | `embedded-expression = "{" expression "}"`; pointer `CHAR`/`unescaped` exclude `{`/`}` "for unambiguous embedded expression parsing" | `{$expression}`; first `}` closes | left as literal text | always terminates the expression |
| 1.2.x | no 1.2 ABNF vendored yet | follows the 1.1.x rule set | left as literal text | always terminates the expression |

`StringInterpolator` consumes the same splitter, so runtime interpolation and expression validation agree on boundaries rather than each carrying its own regex.

## JSONPath, XPath, and the Selector path

Two independent evaluators exist for structured extraction, used differently:

- **`JsonPathEvaluator::evaluate(string $expression, array|object $data)`** wraps `softcreatr/jsonpath`'s `Flow\JSONPath\JSONPath`. It's invoked directly by `ArazzoOutputExtractor` whenever an `outputs` expression's raw text starts with `$.` (a bare JSONPath against the current step's response body), and by `SelectorEvaluator` for `type: jsonpath` selectors. A single-match result is unwrapped from its one-element array for ergonomics; multi-match results stay as a list.
- **`Xpath\DomXpathEvaluator`** (implementing `XpathEvaluator`) supports `type: xpath` selectors against XML response bodies.

`SelectorEvaluator` (constructed with a `DomXpathEvaluator` and an `ExpressionEvaluator`) dispatches on `Selector::$type` (`simple` | `regex` | `jsonpath` | `xpath`), first resolving `Selector::$context` (itself often an `Expression`, e.g. `{$response.body}`) via the injected `ExpressionEvaluator`, then applying the selector's extraction logic against that resolved context value.

```mermaid
flowchart TD
    SEL["Spec\\Selector<br/><small>selector + type + context</small>"] --> CTX["resolve context via<br/>ExpressionEvaluator"]
    CTX --> TYPE{"Selector::type"}
    TYPE -->|simple| S["value as-is / comparison"]
    TYPE -->|regex| R["preg_match against string"]
    TYPE -->|jsonpath| J["JsonPathEvaluator<br/><small>(softcreatr/jsonpath)</small>"]
    TYPE -->|xpath| X["DomXpathEvaluator"]

    style S fill:#e6f4ea,stroke:#34a853;
    style J fill:#e8f0fe,stroke:#4285f4;
```

## Success criteria and the Criteria/Condition sub-language

```mermaid
flowchart LR
    C["condition string<br/><small>e.g. $statusCode == 200 && $response.body#/status == 'ok'</small>"] --> L2["Condition\\Lexer → Token[]"]
    L2 --> P2["Condition\\Parser"]
    P2 --> A2["Condition AST<br/><small>Comparison · LogicalOp · UnaryNot ·<br/>RuntimeExpr · Literal</small>"]
    A2 --> CEV["ConditionEvaluator"]
    RE["RuntimeExpr leaves resolved through the<br/>same ExpressionEvaluator as everywhere else"] -.-> CEV
    CEV --> BOOL["true / false"]

    style BOOL fill:#e6f4ea,stroke:#34a853;
```

`successCriteria` entries are evaluated by `ArazzoCriteriaEvaluator`, which for `condition`-bearing criteria delegates to a **separate** small grammar under `Runner/Evaluation/Condition/` (`Lexer`, `Parser`, `ConditionEvaluator`, and an AST of `Comparison`, `LogicalOp`, `UnaryNot`, `RuntimeExpr`, `Literal`). This lets a single criterion express boolean logic like `$statusCode == 200 && $response.body#/status == 'ok'`, where each `RuntimeExpr` leaf is itself resolved through the same `ExpressionEvaluator` described above. This is a distinct parser from the top-level `Expression\Parser` — don't confuse the two when navigating the codebase.

### Criterion diagnostics

`CriteriaEvaluator` exposes a detailed per-criterion result API via `evaluateCriteriaDetailed()`, returning one `CriterionResult` per criterion with:
- `criterion` — the `SuccessCriterion` being evaluated
- `outcome` — `CriterionOutcome::Passed`, `::Failed`, or `::Error`
- `reason` — `CriterionReason::Evaluated`, `::SyntaxError`, `::ContextUnresolved`, `::SelectorError`, or `::PluginError`
- `message` — optional human-readable error message

This lets callers distinguish "criterion evaluated to false" from "criterion could not be evaluated" (e.g. a syntax error or an unresolvable context). The boolean `evaluateCriteria()` delegates to the detailed API and preserves its existing behavior (`true` when all criteria pass, `false` otherwise). An optional `CriterionObserverInterface` receives one `CriterionEvaluatedEvent` per criterion, modelled on arazzo-cli's observer events.

### Default success outcomes

`Expression::evaluateSuccessCriteria()` delegates to `CriteriaEvaluator`, so default outcomes apply at runtime:

- **Operation step** (`operationId`/`operationPath`) with no `successCriteria`: passes on any 2xx response status code.
- **AsyncAPI `receive` step** with no `successCriteria`: passes only when the step's persisted record carries `messageReceived => true`. `CorrelationResumer` sets that marker when a message resumes the step; no record, a non-array record, or a marker that is not `true` fails the step. This keeps a receive step from silently passing when no message arrived.
- Explicit `successCriteria` always win: they are evaluated normally and the default does not apply.

## String interpolation

Not every dynamic value is a bare expression — a `Parameter`'s value or a header can be a literal string with an expression *embedded*, e.g. `"Bearer {$steps.auth.outputs.token}"`. `StringInterpolator::interpolate()` iterates the segments from `parseEmbedded()`, re-wraps each expression segment as an `Expression`, evaluates it, and stringifies the result (`json_encode` for non-scalars); literal segments pass through untouched. `StepExecutor::resolveValue()` decides which path to take: a bare `Expression` instance goes straight to `ExpressionResolverInterface::evaluate()`; a string merely *containing* `{$` is routed through the interpolator instead.

## Output extraction and schema-aware casting

`ArazzoOutputExtractor::extractOutputs()` is the point where a step's declared `outputs` map becomes concrete values written into context:

```mermaid
flowchart TD
    OUT["step.outputs entry"] --> K{"value type"}
    K -->|Selector| SEL["SelectorEvaluator<br/><small>simple · regex · jsonpath · xpath</small>"]
    K -->|"Expression starting '$.'"| JP["JsonPathEvaluator against<br/>the current step's response body"]
    K -->|other Expression| EVALV["ExpressionEvaluator.evaluate"]
    K -->|literal value| LIT["passthrough unchanged"]
    EVALV --> CAST{"AST is StepRef →<br/>ResponsePart(body, jsonPointer)?"}
    CAST -->|no| KEEP["value kept as-is"]
    CAST -->|yes| SCHEMA["resolve operation schema at actual statusCode<br/>(falling back to default), walk JSON pointer,<br/>TypeCaster::asInteger/asFloat/asString/<br/>asBoolean/asArray"]
    SCHEMA -->|"cast fails"| WARN["log warning, keep raw value"]

    style WARN fill:#fef7e0,stroke:#f9ab00;
    style SCHEMA fill:#e8f0fe,stroke:#4285f4;
```

1. `Selector` values → `SelectorEvaluator`.
2. `Expression` values starting with `$.` → direct `JsonPathEvaluator` against the response body.
3. Other `Expression` values → `ExpressionEvaluator`, then — **if** the expression was a `StepRef` into `response.body` at a specific JSON Pointer — the extractor looks up the matching OpenAPI response schema (via `OpenApiOperationResolver`) at that pointer and casts the raw value to the schema's declared type (`TypeCaster::asInteger/asFloat/asString/asBoolean/asArray`). This is what turns a JSON-decoded string `"42"` in a response body into an actual PHP `int` when the OpenAPI schema says `type: integer`, without requiring the workflow author to cast manually. A cast failure is logged as a warning and the raw value is kept rather than thrown.
4. Literal (non-expression) values pass through unchanged.

## State preservation across sequential and parallel steps

All expression evaluation reads from a single `WorkflowContext` (or, in the persisted path, an `ExecutionState` reconstituted into one — see doc 02). Its internal `$steps` map is keyed by `stepId`, and each entry accumulates `request`, `response`, `outputs`, `inputs`, `status`, and `attempts` sub-keys as the step progresses — see `WorkflowContext::withStepRequest/withStepResponse/withStepOutput/withStepResult`. Because every mutator returns a *new* `WorkflowContext` rather than mutating in place, "state" in the sequential in-process path (doc 02, Stage 3A) is simply the latest returned instance threaded through the loop.

For the queue-driven path, where steps may execute on different worker processes (including concurrently, per doc 03's DAG fan-out), durability and consistency come from two things working together:

- **`ExecutionState`** is the serializable snapshot persisted to `StateStoreInterface` after every transition (doc 06). Its `$stepResults` array is exactly the `$steps` shape `ExpressionEvaluator` reads from — reconstructed as a `WorkflowContext` (`new WorkflowContext($state->definitionId, $state->inputs, $state->stepResults, ...)`) whenever an expression needs evaluating.
- **`StepExecutionWorker::reconcileWithPersistedState()`** merges a job's in-flight context with whatever's currently persisted (`array_merge($context->getSteps(), $persisted['steps'] ?? [])`) before doing any work, so a worker that picked up a job dispatched slightly before a sibling branch's completion was persisted still sees that sibling's output once available. Combined with the per-execution lock from doc 03, this means an expression like `{$steps.branchA.outputs.x}` evaluated while processing `branchB` reliably sees `branchA`'s committed output rather than a stale or partial value, as long as `branchA` had already transitioned to `Succeeded` (which is exactly the precondition `DependencyAnalyzer` enforces before `branchB` — if it depends on `branchA` — is ever dispatched in the first place).
