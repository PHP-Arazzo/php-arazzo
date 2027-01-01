# Ecosystem Feed — Digest

> **Generated:** 2027-01-01T14:54:29+00:00 by `php scripts/ecosystem/poll.php` · **Internal · Daily · Repo-local** via `gh`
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
| `OAI/Arazzo-Specification#568` | [feat(spec): add actor-in-the-loop support](https://github.com/OAI/Arazzo-Specification/pull/568) | open | v1.2-dev | 2026-12-14 |  | 189 | evaluate |
| `OAI/Arazzo-Specification#410` | [1.2 - start of discussion/ideas/breaking changes](https://github.com/OAI/Arazzo-Specification/issues/410) | open | — | 2026-07-27 |  | — | watch |
| `OAI/Arazzo-Specification#590` | [Clarify how to read outputs of a workflow run by a `retry` failure action](https://github.com/OAI/Arazzo-Specification/issues/590) | open | — | 2026-10-02 | plan:phase-e-runner-oms | — | watch |
| `OAI/Arazzo-Specification#516` | [fix(spec): specify ECMA-262 dialect for regex Criterion condition type](https://github.com/OAI/Arazzo-Specification/pull/516) | open | v1.1-dev | 2026-10-10 | plan:expression-evaluation-parity-hardening | — | watch |
| `OAI/Arazzo-Specification#597` | [Meeting: Oct 14th, 2026](https://github.com/OAI/Arazzo-Specification/issues/597) | closed | — | 2026-10-28 |  | — | watch |

## Peer releases

_No peer releases in this window._

## Meeting agenda

_No scheduled meeting items._

## Watch — 22 collapsed

<details>
<summary>22 topic-matched items — click to expand</summary>

- `2027-01-01` [runner: payload replacement targets beyond JSON Pointer — JSONPath, XPath, targetSelectorType, media-type default (Arazzo 1.1.0)](https://github.com/usearazzo/arazzo-toolkit/issues/124) — `usearazzo/arazzo-toolkit` · `entity.created` · state → `open` · topics `criterion-regex`, `runner`, `xpath` → `plan:expression-evaluation-parity-hardening`, `plan:phase-e-runner-oms`, `spec:plugin-stack-oms-multiprotocol`
- `2027-01-01` [Define whether a workflow fails when a failure action of type `end` stops it](https://github.com/OAI/Arazzo-Specification/issues/711) — `OAI/Arazzo-Specification` · `entity.created` · state → `open` · topics `runner` → `plan:phase-e-runner-oms`
- `2027-01-01` [release: the SBOM leaves out the swagger-client bundled into the runner](https://github.com/usearazzo/arazzo-toolkit/issues/534) — `usearazzo/arazzo-toolkit` · `entity.created` · state → `open` · topics `runner` → `plan:phase-e-runner-oms`
- `2027-01-01` [runner: a nullable or composed string in a form body is split or dropped](https://github.com/usearazzo/arazzo-toolkit/issues/532) — `usearazzo/arazzo-toolkit` · `entity.created` · state → `open` · topics `runner` → `plan:phase-e-runner-oms`
- `2027-01-01` [runner: a path that repeats a parameter is refused](https://github.com/usearazzo/arazzo-toolkit/issues/531) — `usearazzo/arazzo-toolkit` · `entity.created` · state → `open` · topics `runner` → `plan:phase-e-runner-oms`
- `2027-01-01` [runner: add tests for the modules without their own](https://github.com/usearazzo/arazzo-toolkit/issues/529) — `usearazzo/arazzo-toolkit` · `entity.created` · state → `open` · topics `runner` → `plan:phase-e-runner-oms`
- `2027-01-01` [runner: step-level dependsOn (Arazzo 1.1.0) — prerequisite check for same-workflow, $workflows.<id>.steps.<stepId> and $sourceDescriptions.<name>.<id>.steps.<stepId> references](https://github.com/usearazzo/arazzo-toolkit/issues/104) — `usearazzo/arazzo-toolkit` · `entity.created` · state → `open` · topics `runner` → `plan:phase-e-runner-oms`
- `2027-01-01` [runner: a connection failure stops the run instead of failing the step](https://github.com/usearazzo/arazzo-toolkit/issues/528) — `usearazzo/arazzo-toolkit` · `entity.created` · state → `open` · topics `retry-outputs`, `runner` → `plan:phase-e-runner-oms`
- `2027-01-01` [runner: do not pass credentials and bodies on when a redirect leads to another host](https://github.com/usearazzo/arazzo-toolkit/issues/504) — `usearazzo/arazzo-toolkit` · `issue.state_changed` · state `closed` → `open` · topics `runner` → `plan:phase-e-runner-oms`
- `2027-01-01` [runner: treat runtime expression output references as implicit step dependencies (Arazzo 1.1.0)](https://github.com/usearazzo/arazzo-toolkit/issues/112) — `usearazzo/arazzo-toolkit` · `entity.created` · state → `open` · topics `runner` → `plan:phase-e-runner-oms`
- `2027-01-01` [runner: $workflows.<id> does not resolve for the workflow that is running](https://github.com/usearazzo/arazzo-toolkit/issues/527) — `usearazzo/arazzo-toolkit` · `entity.created` · state → `open` · topics `criterion-regex`, `runner` → `plan:expression-evaluation-parity-hardening`, `plan:phase-e-runner-oms`
- `2027-01-01` [runner: an embedded null is filled in as an empty string](https://github.com/usearazzo/arazzo-toolkit/issues/526) — `usearazzo/arazzo-toolkit` · `entity.created` · state → `open` · topics `runner` → `plan:phase-e-runner-oms`
- `2027-01-01` [runner: decide how dotted names such as $inputs.a.b are read](https://github.com/usearazzo/arazzo-toolkit/issues/525) — `usearazzo/arazzo-toolkit` · `entity.created` · state → `open` · topics `runner` → `plan:phase-e-runner-oms`
- `2027-01-01` [runner: the JSON Pointer in $inputs.<name>#/... is ignored](https://github.com/usearazzo/arazzo-toolkit/issues/524) — `usearazzo/arazzo-toolkit` · `entity.created` · state → `open` · topics `runner` → `plan:phase-e-runner-oms`
- `2027-01-01` [runner: a string payload for x-www-form-urlencoded is sent garbled](https://github.com/usearazzo/arazzo-toolkit/issues/523) — `usearazzo/arazzo-toolkit` · `entity.created` · state → `open` · topics `runner` → `plan:phase-e-runner-oms`
- `2027-01-01` [fix(docs): correct what the runner supports of Arazzo 1.1](https://github.com/usearazzo/website/commit/484de16c3f53540b619bc32ff1bf2170e1effebc) — `usearazzo/website` · `entity.created` · entity.created · topics `runner`, `xpath` → `plan:phase-e-runner-oms`, `spec:plugin-stack-oms-multiprotocol`
- `2027-01-01` [Clarify whether `workflowId` must be unique across connected documents](https://github.com/OAI/Arazzo-Specification/issues/713) — `OAI/Arazzo-Specification` · `entity.created` · state → `open`
- `2027-01-01` [Runtime expressions: is `$inputs.a.b` one name or a nested value?](https://github.com/OAI/Arazzo-Specification/issues/712) — `OAI/Arazzo-Specification` · `entity.created` · state → `open`
- `2027-01-01` [cli: a repeated --inputs prints its value, secrets included](https://github.com/usearazzo/arazzo-toolkit/issues/502) — `usearazzo/arazzo-toolkit` · `entity.created` · state → `open`
- `2027-01-01` [cli: a report written to /dev/stderr empties the log it is appended to](https://github.com/usearazzo/arazzo-toolkit/issues/533) — `usearazzo/arazzo-toolkit` · `entity.created` · state → `open`
- `2026-12-31` [Add the ExternalLinks kind registry](https://github.com/OAI/spec.openapis.org/pull/178) — `OAI/spec.openapis.org` · `entity.created` · state → `open`
- `2027-01-01` [OAI org diff: +1 -0](https://github.com/orgs/OAI/repositories) — `OAI/org` · `entity.created` · entity.created

</details>

suppressed: 4 bot PRs, 1 dependency/CI noise
