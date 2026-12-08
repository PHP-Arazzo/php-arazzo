# Ecosystem Feed — Digest

> **Generated:** 2026-12-08T18:16:13+00:00 by `php scripts/ecosystem/poll.php` · **Internal · Daily · Repo-local** via `gh`
> **Sources:** `config/ecosystem/sources.json` + `config/ecosystem/sources.oai.json` · **Watchlist:** `config/ecosystem/watchlist.json`
> **Legend:** **Act** = worth a decision · **Watch** = context, collapsed · **Noise** = counted only

## Act — since last digest (0)

_No Act events since the last digest._

## Watchlist — tracked upstream items

| Ref | Title | State | Base | Last change | Roadmap | Our issue | Stance |
|---|---|---|---|---|---|---|---|
| `OAI/Arazzo-Specification#533` | [feat(spec): add SOAP support](https://github.com/OAI/Arazzo-Specification/pull/533) | merged | v1.2-dev | 2026-09-30 | spec:plugin-stack-oms-multiprotocol, plan:phase-f-protocol-packages | — | shipped |
| `OAI/Arazzo-Specification#556` | [feat(spec): add Protocol Buffer RPC support](https://github.com/OAI/Arazzo-Specification/pull/556) | open | v1.2-dev | 2026-11-13 | plan:phase-f-protocol-packages | — | plan-to-support |
| `OAI/Arazzo-Specification#567` | [feat(spec): add GraphQL operation support](https://github.com/OAI/Arazzo-Specification/pull/567) | open | v1.2-dev | 2026-11-11 | plan:phase-f-protocol-packages | — | plan-to-support |
| `OAI/Arazzo-Specification#568` | [feat(spec): add actor-in-the-loop support](https://github.com/OAI/Arazzo-Specification/pull/568) | open | v1.2-dev | 2026-10-28 |  | 189 | evaluate |
| `OAI/Arazzo-Specification#410` | [1.2 - start of discussion/ideas/breaking changes](https://github.com/OAI/Arazzo-Specification/issues/410) | open | — | 2026-07-27 |  | — | watch |
| `OAI/Arazzo-Specification#590` | [Clarify how to read outputs of a workflow run by a `retry` failure action](https://github.com/OAI/Arazzo-Specification/issues/590) | open | — | 2026-10-02 | plan:phase-e-runner-oms | — | watch |
| `OAI/Arazzo-Specification#516` | [fix(spec): specify ECMA-262 dialect for regex Criterion condition type](https://github.com/OAI/Arazzo-Specification/pull/516) | open | v1.1-dev | 2026-10-10 | plan:expression-evaluation-parity-hardening | — | watch |
| `OAI/Arazzo-Specification#597` | [Meeting: Oct 14th, 2026](https://github.com/OAI/Arazzo-Specification/issues/597) | closed | — | 2026-10-28 |  | — | watch |

## Peer releases

_No peer releases in this window._

## Meeting agenda

_No scheduled meeting items._

## Watch — 33 collapsed

<details>
<summary>33 topic-matched items — click to expand</summary>

- `2026-12-07` [fix(mcp): bound the pre-start drain and count drained calls against the queue limit](https://github.com/strefethen/arazzo-cli/commit/4c0f69579c3c102edfff75d38e1a264c5756182e) — `strefethen/arazzo-cli` · `entity.created` · entity.created · topics `mcp` → `plan:phase-f-protocol-packages`
- `2026-12-07` [fix(mcp): remove a cancelled queued tool call before it starts](https://github.com/strefethen/arazzo-cli/commit/ddb5a65bad028dbfaffa0f543a54786657ba1712) — `strefethen/arazzo-cli` · `entity.created` · entity.created · topics `mcp` → `plan:phase-f-protocol-packages`
- `2026-12-08` [cli: support running usearazzo on Deno](https://github.com/usearazzo/arazzo-toolkit/issues/450) — `usearazzo/arazzo-toolkit` · `entity.created` · state → `open`
- `2026-12-08` [cli: support running usearazzo with Bun](https://github.com/usearazzo/arazzo-toolkit/issues/449) — `usearazzo/arazzo-toolkit` · `entity.created` · state → `open`
- `2026-12-08` [cli: support running usearazzo with Yarn](https://github.com/usearazzo/arazzo-toolkit/issues/448) — `usearazzo/arazzo-toolkit` · `entity.created` · state → `open`
- `2026-12-08` [cli: support running usearazzo with pnpm](https://github.com/usearazzo/arazzo-toolkit/issues/447) — `usearazzo/arazzo-toolkit` · `entity.created` · state → `open`
- `2026-12-07` [fix(runtime): count inherited workflow retries beside step failure actions](https://github.com/strefethen/arazzo-cli/commit/7bc4bc0e6b1a47fb34d33f979ed787466c24006e) — `strefethen/arazzo-cli` · `entity.created` · entity.created · topics `loop`, `retry-outputs`, `runner` → `plan:phase-e-runner-oms`
- `2026-12-07` [Can You Trust a Tool With Your API Keys?](https://usearazzo.com/blog/can-you-trust-a-tool-with-your-api-keys/) — `usearazzo/website.feed` · `entity.created` · entity.created · topics `runner` → `plan:phase-e-runner-oms`
- `2026-12-07` [fix(generate): refuse OpenAPI documents nested deeper than 48 levels](https://github.com/strefethen/arazzo-cli/commit/94943c2ee78413b70274a78346eebaa5d786fd9e) — `strefethen/arazzo-cli` · `entity.created` · entity.created
- `2026-12-07` [feat(blog): add the post on trusting a tool with your API keys](https://github.com/usearazzo/website/commit/07b5c0aa4489043aa2fe9d36a1f1e8efd6d5bc83) — `usearazzo/website` · `entity.created` · entity.created
- `2026-12-07` [fix(spec): meter the typed YAML parse against the admission budgets](https://github.com/strefethen/arazzo-cli/commit/c77b58b62440d96908de3621980d273a15db8e99) — `strefethen/arazzo-cli` · `entity.created` · entity.created
- `2026-12-07` [fix(cli): redact schema-declared secret inputs in the run export](https://github.com/strefethen/arazzo-cli/commit/6a1ce2f0b348630a7af7eed3bf4cba4a7e59ad81) — `strefethen/arazzo-cli` · `entity.created` · entity.created
- `2026-12-07` [fix(spec): lower the YAML node budget to 2 nodes per input byte](https://github.com/strefethen/arazzo-cli/commit/d06136c97aa8defd252100220422d616aa781a26) — `strefethen/arazzo-cli` · `entity.created` · entity.created
- `2026-12-07` [fix(spec): bound the text YAML aliases materialize with a byte budget](https://github.com/strefethen/arazzo-cli/commit/8233b9fd6df3438bc46bd1a829434b330bf7dccb) — `strefethen/arazzo-cli` · `entity.created` · entity.created
- `2026-12-08` [v3.3: move some path parameter constraints outside a schema-dependent conditional](https://github.com/OAI/OpenAPI-Specification/pull/5621) — `OAI/OpenAPI-Specification` · `entity.created` · state → `open`
- `2026-12-08` [v3.2: move some path parameter constraints outside a schema-dependent conditional](https://github.com/OAI/OpenAPI-Specification/pull/5622) — `OAI/OpenAPI-Specification` · `entity.created` · state → `open`
- `2026-12-07` [\[v3.1-dev\] Add required true to style-defaults path parameter](https://github.com/OAI/OpenAPI-Specification/issues/5606) — `OAI/OpenAPI-Specification` · `entity.created` · state → `closed`
- `2026-12-07` [\[test suite\] Pass test cases contain Link targets that do not conform to the spec](https://github.com/OAI/OpenAPI-Specification/issues/5620) — `OAI/OpenAPI-Specification` · `entity.created` · state → `open`
- `2026-12-07` [\[v3.1-dev\] Make allowReserved fail fixtures isolate the 3.1 rule](https://github.com/OAI/OpenAPI-Specification/issues/5610) — `OAI/OpenAPI-Specification` · `entity.created` · state → `open`
- `2026-12-07` [Clarify whether allowReserved is invalid outside applicable parameters](https://github.com/OAI/OpenAPI-Specification/issues/5615) — `OAI/OpenAPI-Specification` · `entity.created` · state → `open`
- `2026-12-07` [\[v3.2-dev\] Clarify whether allowReserved is invalid outside applicable parameters](https://github.com/OAI/OpenAPI-Specification/issues/5614) — `OAI/OpenAPI-Specification` · `entity.created` · state → `closed`
- `2026-12-07` [\[v3.1-dev\] Clarify whether allowReserved is invalid outside query parameters](https://github.com/OAI/OpenAPI-Specification/issues/5613) — `OAI/OpenAPI-Specification` · `entity.created` · state → `closed`
- `2026-12-07` [\[v3.1-dev\] Specify RFC 9110 field-name syntax for header names](https://github.com/OAI/OpenAPI-Specification/issues/5617) — `OAI/OpenAPI-Specification` · `entity.created` · state → `closed`
- `2026-12-07` [Add normative field-name requirement for header names](https://github.com/OAI/OpenAPI-Specification/issues/5619) — `OAI/OpenAPI-Specification` · `entity.created` · state → `open`
- `2026-12-07` [\[v3.2-dev\] Add normative field-name requirement for header names](https://github.com/OAI/OpenAPI-Specification/issues/5618) — `OAI/OpenAPI-Specification` · `entity.created` · state → `closed`
- `2026-12-07` [\[v3.1-dev\] Enforce required on path parameters using content](https://github.com/OAI/OpenAPI-Specification/issues/5607) — `OAI/OpenAPI-Specification` · `entity.created` · state → `closed`
- `2026-12-07` [\[v3.3-dev\] Enforce required on path parameters using content](https://github.com/OAI/OpenAPI-Specification/issues/5609) — `OAI/OpenAPI-Specification` · `entity.created` · state → `closed`
- `2026-12-07` [Enforce required on path parameters using content](https://github.com/OAI/OpenAPI-Specification/issues/5608) — `OAI/OpenAPI-Specification` · `entity.created` · state → `open`
- `2026-12-07` [Fix unresolved defaultMapping in mega pass fixture](https://github.com/OAI/OpenAPI-Specification/issues/5612) — `OAI/OpenAPI-Specification` · `entity.created` · state → `open`
- `2026-12-07` [\[v3.2-dev\] Fix unresolved defaultMapping in mega pass fixture](https://github.com/OAI/OpenAPI-Specification/issues/5611) — `OAI/OpenAPI-Specification` · `entity.created` · state → `closed`
- `2026-12-07` [Add support for recursive deletions of references](https://github.com/OAI/Overlay-Specification/issues/431) — `OAI/Overlay-Specification` · `entity.created` · state → `open`
- `2026-12-07` [\[3.0.x\] Specify RFC 9110 field-name syntax for header names](https://github.com/OAI/OpenAPI-Specification/issues/5616) — `OAI/OpenAPI-Specification` · `entity.created` · state → `open`
- `2026-12-08` [OAI org diff: +1 -0](https://github.com/orgs/OAI/repositories) — `OAI/org` · `entity.created` · entity.created

</details>

suppressed: 12 bot PRs, 6 dependency/CI noise
