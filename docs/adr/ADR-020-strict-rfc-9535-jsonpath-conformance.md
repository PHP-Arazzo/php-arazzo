# ADR-020: Strict RFC 9535 JSONPath Conformance and Dialect Boundary

## Status

Accepted

## Context

`packages/expression` previously shipped non-RFC-9535 behaviors in its JSONPath engine (`Rfc9535Engine`) to accommodate legacy tests and authoring quirks in upstream OAI Arazzo 1.0.0 example documents (`bnpl-arazzo.yaml` uses `$[?count(@.products) > 0]` on a root object; `oauth.arazzo.yaml` uses `$[?@.access_token != null]` on a root object):

1. Object filters tested the object itself (`[$node]`) instead of iterating over its member values (RFC 9535 §2.3.5.2).
2. `count()` aliased `length()` (counting array/object elements) instead of counting nodes in a nodelist (RFC 9535 §2.4.5).
3. `match()` and `search()` forwarded raw arguments to `preg_match()` without PCRE delimiters or anchoring, expecting PCRE-delimited patterns (`"/^a/"`).
4. `FilterParser` accepted non-RFC-9535 extensions (`exists(...)`, `=~`, bare `.field`) and lacked full nested filter queries (`@.a.b`, `@.tags[0]`, `$.root`), RFC 9535 `Nothing` vs. `null` semantics, singular-query comparison rules, and §2.4 function type-checking.

Because `JsonPathCriterionConditionRule` also uses `JsonPathEvaluator` to validate Arazzo 1.1 `jsonpath` criteria, tolerating undocumented dialects silently hid invalid RFC 9535 queries and caused surprising runtime behavior for standard queries (`$[?@.isbn]`, `$[?@.p < 9.99]`, `$[?match(@.c, "[A-Z]{3}")]`).

## Decision

`Rfc9535Engine` enforces **strict RFC 9535** semantics everywhere with no legacy dialect fallback:

1. **Object member iteration**: Filter selectors (`[?...]`) on JSON objects iterate over member values (`array_values`), never testing the object itself as `@`.
2. **RFC 9535 function library & typing (§2.4)**:
   - `length(ValueType) -> ValueType` returns Unicode scalar count (`mb_strlen(..., 'UTF-8')`) for strings, member/element count for objects/arrays, and `Nothing` for all other values.
   - `count(NodesType) -> ValueType` counts nodes in the argument nodelist.
   - `value(NodesType) -> ValueType` unwraps a single-node nodelist or returns `Nothing`.
   - `match(ValueType, ValueType) -> LogicalType` and `search(ValueType, ValueType) -> LogicalType` accept raw un-delimited I-Regexp patterns translated pragmatically to PCRE `/u` (unescaped `.` outside `[...]` → `[^\n\r]`, `\A(?:...)\z` for `match`, unanchored for `search`, invalid regex → `false` with zero warnings).
   - Parse-time well-typedness and arity validation rejects misplaced `ValueType`/`NodesType`/`LogicalType` expressions.
3. **Filter queries & comparisons (§2.3.5)**: Full relative (`@`) and absolute (`$`) sub-queries share the outer `JsonPathBudget` (`$visited`, `$depth`); comparisons require singular queries, use a distinct `Nothing` sentinel (`Nothing == Nothing` is `true`, `Nothing == null` is `false`), forbid boolean `<` ordering, and compare JSON objects independent of key order.
4. **Strict lexical rules (§2.3.1.1, §2.3.5.1, §2.5.1.1)**: Quote-matched string escapes with UTF-16 surrogate pair decoding, rejection of unescaped control chars/invalid escapes/unterminated strings, `INT` vs. `NUMBER` distinction (brackets reject decimals, exponents, `-0`, and leading zeros), and non-ASCII UTF-8 shorthand member names.
5. **Removed non-RFC-9535 extensions**: `exists()`, `=~`, bare `.field`, and PCRE-delimited `match()`/`search()` patterns are removed rather than shimmed.

## Consequences

- Callers and tests targeting `JsonPathEvaluator` / `Expression::jsonPath()` get predictable, spec-conformant RFC 9535 evaluation and static validation.
- Existing tests using legacy syntax (`exists()`, `=~`, PCRE-delimited `match`/`search`, root-object self-filtering) are updated to RFC 9535.
- Vendored OAI 1.0.0 corpus conformance (`ConformanceManifestTest`) remains green: `bnpl-arazzo.yaml` terminates on its preceding action (`existingCustomerNotEligible == false`) under `OaiFixtureRunner`, and `oauth.arazzo.yaml`'s `$[?@.access_token != null]` evaluates to non-empty under RFC 9535 (`Nothing != null` is `true`). Future contributors must not "fix" `Rfc9535Engine` back to root-object self-filtering to match those OAI 1.0.0 examples.

## Related

- Issue #544 — RFC 9535 JSONPath conformance and `DomXpathEvaluator` error handling.
- [ADR-007](./ADR-007-expression-package-public-interface-and-plugin-registries.md) — expression package public contract.
- [ADR-019](./ADR-019-merge-evaluation-into-expression.md) — unified `Expression` facade.
