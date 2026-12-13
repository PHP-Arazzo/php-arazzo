# ADR-021: Source document cache identity and seeded-document target agreement

## Status

Accepted

## Date

2026-12-13

## Issue

#550 — `fix(sources): prevent cross-document cache poisoning in DefaultSourceResolver and OpenApiDocumentLoader`

## Context

`DefaultSourceResolver` cached resolved documents by `$source->name` and `OpenApiDocumentLoader` cached parsed `OpenApi` objects by `$sourceDesc->name`. Both keys are document-local aliases: Arazzo documents reuse names such as `api` freely. Reusing one `Sources` or `HttpProtocol` instance across two documents therefore served document A's spec to document B without any error. The same instance-level reuse is normal for long-lived workers and DI containers.

Three name-addressed stores existed, not two:

- `Sources::$documents` (seeded map, `packages/sources/src/Sources.php`).
- `DefaultSourceResolver::$seeded` plus `$cache` and the `$resolving` circular-reference guard (`packages/sources/src/Resolver/DefaultSourceResolver.php`).
- `OpenApiDocumentLoader::$cache` (`packages/protocol-http/src/Resolver/OpenApiDocumentLoader.php`).

`DefaultSourceResolver::$rawCache` already memoized raw bytes by resolved canonical URI. The parsed-document caches did not follow that precedent.

A cache key can only be computed before fetching, so it cannot use the Identity URI (`$self`), which is only known after decoding. The pre-fetch identity is the **Resolved target URI**.

## Decision

1. **Fetched-document caches key by Resolved target URI only.** `DefaultSourceResolver::$cache` and the `$resolving` guard key by `UriReferenceResolver::resolve($source->url, $basePath)`. Source type is excluded: the same bytes are the same document regardless of the declared or inferred type, and `SourceDescription::$type` is nullable.
2. **Parsed OpenAPI cache resolves first.** `OpenApiDocumentLoader` calls `SourceResolverInterface::resolve()` on every load (cheap once the resolver cache is fixed) and keys the parsed `OpenApi` by `$resolvedSource->canonicalUri` (the document's Retrieval URI). No canonicalization helper is duplicated in `protocol-http`. When `canonicalUri` is empty, the key is `hash('sha256', $json)` so distinct content cannot collide under one placeholder.
3. **Seed maps stay name-addressed, gated by target agreement.** `Sources::$documents` and `DefaultSourceResolver::$seeded` remain keyed by `SourceDocument::$name` because seeding is explicit programmer registration. A seed only wins when `SourceDocument::matchesTarget($resolvedTargetUri)` is true, matching either `canonicalUri` or `selfUri`. On mismatch the seed is ignored and resolution falls through to fetch. The facade's short-circuit stays because a custom injected resolver never sees `Sources::$documents`.
4. **`get(string $name)` is a best-effort alias lookup.** It reads seeded docs, then a by-name index maintained alongside the cache (last write wins). When one alias maps to several targets the result is deliberately unspecified. `resolve()` never uses it.
5. **Parse failures are not cached.** A cebe `Throwable` returns `null` and the next load retries, preserving current behaviour.

Both seed lookups call the same `SourceSeedMap::find()` helper, so the agreement rule has one implementation.

No normalization changes: keys are exactly as normalized as `UriReferenceResolver::resolve()` already produces.

## Considered options

- **Type in the cache key** (`target + type`): rejected. `type` is nullable and inferred after fetch, and identical bytes declared under two types would fetch and hold two documents that differ only in interpretation, which normalizers already own.
- **Loader-local canonicalization** (import `UriReferenceResolver` into `protocol-http`): rejected for production code. `sources` treats that helper as `@internal`, and the facade-seam policy forbids cross-package internal imports. Resolving first gives the same key without a second key function. Test harnesses may import it to construct seeds whose `canonicalUri` equals the resolver's target; they are not part of the shipped contract.
- **Canonical-only seed agreement**: rejected. An existing seed contract resolves a seeded document by its `$self` URL, so agreement must accept the Identity URI too.
- **Dropping the loader cache and re-parsing per step**: rejected. Parsing is the expensive half; the resolver cache already makes resolve cheap.
- **Content hash as the primary parsed-cache key**: rejected as primary. It costs a hash per load and loses the human-readable URI identity; it is retained only for the empty-URI fallback.

## Consequences

- One `Sources` / `HttpProtocol` instance can serve several Arazzo documents that reuse source names; a name collision no longer crosses documents.
- Same URL under different names resolves once while keeping the first document's `name`; downstream normalizers key work off the document's `SourceDescription`, not `SourceDocument::$name`, so aliasing is cosmetic.
- `SourceDocument` gains the pure `matchesTarget(string $resolvedTargetUri): bool` predicate (public contracts value type; regenerate `docs/generated/public-api.md`).
- **Behavioural change — seeded-placeholder fallthrough.** A seeded document whose `canonicalUri` and `selfUri` do not match the Resolved target URI no longer wins by name; resolution fetches instead. This is a deliberate break from name-only seeding and supersedes the issue's "BC break: no" note. The issue's R1 type component is also superseded: source type is excluded from the key.
- **Recorded risk — cache lifetime.** Both caches remain permanent and unbounded per instance, with no TTL or size bound. Reusing a changed remote spec is not observed until a new resolver instance exists. Lifetime policy belongs to #592.
- **Recorded risk — shared fetcher store.** A PSR `CachedFetcher` store keyed by `url|basePath` can be shared across `Sources` instances with different `FetchPolicy` or fetchers, so a cached byte payload can cross policy boundaries. Fetching is unauthenticated and `SourcePolicy` credentials are never used during fetch, so documents cannot cross credential boundaries. Not fixed here.
- **Recorded limitation — alias duplication.** Targets that differ only by absolute-URL scheme case or unresolved dot-segments produce duplicate cache entries, never poisoning. #551 owns deeper RFC 3986 normalization in `HttpFetcher`.

## Related

- Issue #551 — RFC 3986 relative resolution, uppercase schemes, WSDL/Protobuf sources (normalization deferred there).
- Issue #592 — resolver APIs, document bundling, cross-document workflow architecture (cache lifetime, bundling).
- Issue #83 — cross-document workflow references.
- [ADR-005](./ADR-005-validation-graceful-remote-source.md) — remote sources are advisory during validation.
- [ADR-014](./ADR-014-validation-source-reachability-data-carrier.md) — source reachability data carrier.
- [ADR-018](./ADR-018-transport-failure-typed-exceptions-and-http-policy.md) — transport failure typing and HTTP policy.
