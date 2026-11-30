# Ecosystem Feed — Digest

> **Generated:** 2026-11-30T19:04:55+00:00 by `php scripts/ecosystem/poll.php` · **Internal · Daily · Repo-local** via `gh`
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

<details>
<summary><code>speakeasy-api/openapi</code> — 1</summary>

- `2026-11-27` [v1.28.1](https://github.com/speakeasy-api/openapi/releases/tag/v1.28.1) — version → `1.28.1`

</details>

<details>
<summary><code>speclynx/apidom</code> — 1</summary>

- `2026-11-26` [v7.1.1](https://github.com/speclynx/apidom/releases/tag/v7.1.1) — version → `7.1.1`

</details>

## Meeting agenda

_No scheduled meeting items._

## Watch — 13 collapsed

<details>
<summary>13 topic-matched items — click to expand</summary>

- `2026-11-27` [v1.28.1](https://github.com/speakeasy-api/openapi/releases/tag/v1.28.1) — `speakeasy-api/openapi` · `release.published` · version → `1.28.1` · topics `json-schema` → `plan:php-arazzo-spec-suite-plan-index`
- `2026-11-26` [v7.1.1](https://github.com/speclynx/apidom/releases/tag/v7.1.1) — `speclynx/apidom` · `release.published` · version → `7.1.1`
- `2026-11-30` [fix: gif not readable](https://github.com/OAI/Arazzo-Specification/pull/654) — `OAI/Arazzo-Specification` · `entity.created` · state → `open`
- `2026-11-30` [Specify supported AsyncAPI version(s) for `asyncapi` source descriptions (tighten to v3)](https://github.com/OAI/Arazzo-Specification/issues/563) — `OAI/Arazzo-Specification` · `entity.created` · state → `open`
- `2026-11-30` [feat(mcp): run the nonTextualResponseBody check in validate_spec](https://github.com/strefethen/arazzo-cli/commit/58847249a1688c903138c28ca41fa7a6c18faf79) — `strefethen/arazzo-cli` · `entity.created` · entity.created · topics `mcp` → `plan:phase-f-protocol-packages`
- `2026-11-26` [Before we release: update the links to the main spec to be versioned](https://github.com/OAI/sig-lifecycle/issues/17) — `OAI/sig-lifecycle` · `entity.created` · state → `open`
- `2026-11-30` [fix(validate): scan workflow-level actions for non-textual body reads](https://github.com/strefethen/arazzo-cli/commit/93c707d08ffdc60bbc17a6ad532887086973bf33) — `strefethen/arazzo-cli` · `entity.created` · entity.created · topics `criterion-regex`, `runner` → `plan:expression-evaluation-parity-hardening`, `plan:phase-e-runner-oms`
- `2026-11-30` [fix(runtime): name the last attempt's failure in an exhausted retry](https://github.com/strefethen/arazzo-cli/commit/bbade7f7e5e1c19759478419581a6828c5719997) — `strefethen/arazzo-cli` · `entity.created` · entity.created · topics `retry-outputs` → `plan:phase-e-runner-oms`
- `2026-11-29` [feat(validate): warn when a step reads a non-textual response body as text](https://github.com/strefethen/arazzo-cli/commit/a8966ff83716fde4db0b3e1d481e3adfac6a978e) — `strefethen/arazzo-cli` · `entity.created` · entity.created · topics `cli` → `plan:php-arazzo-spec-suite-plan-index`
- `2026-11-30` [fix(runtime): fail closed on a non-string x-response-charset](https://github.com/strefethen/arazzo-cli/commit/cfd5cc89e3455e05879ba7c04893d8413cc0d3f4) — `strefethen/arazzo-cli` · `entity.created` · entity.created
- `2026-11-29` [feat(runtime): read a bytes response as text when the step sets x-response-charset](https://github.com/strefethen/arazzo-cli/commit/a8ed5358feb0cf2784d20469ec3b5b115a393ce0) — `strefethen/arazzo-cli` · `entity.created` · entity.created
- `2026-11-30` [OAI org diff: +1 -0](https://github.com/orgs/OAI/repositories) — `OAI/org` · `entity.created` · entity.created
- `2026-11-25` [Fix issue with `Participating Membership - LFNM` members not showing (#254)](https://github.com/OAI/landscape/commit/689e5c64e4e503ad671925281e95351689e345b5) — `OAI/landscape` · `entity.created` · entity.created

</details>

suppressed: 13 bot PRs, 8 dependency/CI noise
