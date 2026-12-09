# JSON-LD Delivery for Aivis-OS (WordPress plugin) — Specification

| Field | Value |
|---|---|
| Specification version | **1.3.0** (adds §11b, pages that no longer exist on the site, and makes *Disable here* a lasting decision, R-04; supersedes 1.2.0 of 21 Nov 2026, 1.1.0 of 09 Sep 2026, 1.0.0 of 05 Sep 2026 and adapted rev 1 of 08 Aug 2026) |
| Target plugin version | 1.2.0 |
| Date | 09 Dec 2026 |
| Repository | `aivis-wordpress-connector` |
| Plugin slug / text domain | `aivis-os` (bootstrap `aivis-os.php`) |
| License | GPL-2.0-or-later (deliberately different from the edge connector's Apache-2.0) |
| API contract | Aivis-OS Public API **1.11.0** vendored. Everything works from 1.9.0 except the pipeline choice of §06a, which needs 1.11.0 (works down to 1.0.0 through the prose fallback of §04; business-bound tokens need ≥ 1.3.0) |
| Platforms | WordPress 6.5 – 7.1, PHP 8.1 – 8.5 |
| Companion | [API-REQUIREMENTS.md](API-REQUIREMENTS.md) — extensions requested from the Aivis-OS team |
| Process board | [Aivis-OS Connector — Program Map](https://www.figma.com/board/zQo3mgU7G8eRrVqsBa2LnP) — sync loop, retraction tree, edge composition, API dependencies |

**Provenance.** Developer draft 0.9.0 (08 Aug 2026) → adapted rev 1, published as the artifact
[40cc266c](https://claude.ai/code/artifact/40cc266c-ef32-47d0-8775-bd47a3a481fa) → this document.
The artifacts remain the historical record; **this file is the source of truth** and versions with
the code.

**Verified against reality on 05 Sep 2026**, which adapted rev 1 was not: the live OpenAPI document of the Test instance
(`/api/public/v1/openapi.json`) and the merged implementation on
`epoint-digital/aivis@e96b89c` (the Public API shipped as #142 on 2026-08-11, after rev 1 was
written). Every API statement below carries a source. Changes from rev 1 are listed in §01.

**Re-verified on 09 Sep 2026** against contract **1.9.0** on the Test instance: all eleven asks in
[API-REQUIREMENTS.md](API-REQUIREMENTS.md) shipped between 1.1.0 and 1.9.0 (all dated 2026-09-08),
and this revision adopts them — stable error codes, the compatibility policy, business-bound
tokens, chain language, explicit retraction, the per-URL lookup, the change feed, conditional
requests and rate limits. The Production instance was not in service on that date.

**Re-verified on 21 Nov 2026** against contract **1.11.0** on the Test instance and the platform
source at `epoint-digital/aivis@7faf505`: two more artifact routes serve the document of the
Universal Pipeline (v2), and nothing about v2 reaches the inventory or the change feed. §06a is
the connector's answer; [API-12](API-REQUIREMENTS.md) records the gap.

---

## §00 · Status and prerequisites

**Ship restriction (v1) — lifted for bound tokens (2026-09-09).** With a **business-bound token**
(API-1, contract ≥ 1.3.0: created in Aivis-OS for one business, reads nothing else) the connector may
run on **customer-managed installs**. With an **account-wide token** it stays restricted to
installs controlled or operated by Aivis-OS, because such a token in a customer's database exposes
every business on the account. The Settings screen says which kind is in use (§13); the install
guide asks for a bound token.

Rev 1 recorded business-scoped tokens as a prerequisite expected to land; 1.0.0 of this
specification shipped without them under the restriction above; they exist since 2026-09-08.

**Delivery-only principle (decision 2026-09-07, WP-I12).** The plugin is a delivery method and
carries no more business logic than the API forces on it. Logic it holds today only because Aivis-OS
cannot yet provide it, and what removes it:

| Interim logic in the plugin | Why it exists | Removed when |
|---|---|---|
| ~~Retraction inference R-01…R-02a (§06)~~ | ~~No withdrawal signal in the API~~ | **Removed 2026-09-09.** The plugin obeys `410 withdrawn` and `suppressedAt` (R-01b, R-02a). R-01/R-02 remain only for *deleted* rows, which Aivis-OS leaves without a tombstone by design |
| ~~Language hint sampling (§07a)~~ | ~~Chains carry no language~~ | **Removed 2026-09-09.** The chain's own `languageCode` is the source; the Settings table stays for overrides and for chains Aivis-OS reports as mixed |
| Conflict scan of the site's own pages (§09a) | Aivis-OS does not yet verify delivery from the public page | Aivis-OS fetches pages itself and sees `data-aivis-hash`; the plugin keeps the "active plugins" fact and the switch-off guidance |
| Loopback verification (§11) | A delivery diagnostic — is the cache purged? — which only the site can run | Stays; it is a fact about delivery, not a judgment |

Already removed under the principle: email notifications about conflicts (notification policy is
Aivis-OS's; the status document carries the conflicts). Moved to Aivis-OS without any API change, and
therefore not filed as asks: conflict analysis and duplicate-type severity from the public page,
cache-busting self-tests, coverage against the public sitemap, artifact versioning and restore,
and what to do with an address the site reports as gone (§11b).

**Marked `verify at build`** — one item remains (rev 1 had three):

- §11 live verification uses a loopback self-fetch, which some hosts block. Fallback: admin-browser
  check or WP-CLI `verify`. This is a hosting fact, not an API question, and can only be settled on
  real infrastructure.

The two rev-1 markers on Aivis-OS behaviour are now **confirmed** and no longer conditional: the
multi-chain winner rule and trailing-slash matching (§03).

---

## §01 · What changed from adapted rev 1

| # | Change | Why |
|---|---|---|
| 1 | Ship restriction stated outright; Q-02 resolved | Business-scoped tokens do not exist. `ApiToken` carries only `userId` |
| 2 | **Retraction redesigned** (§06) | A bare 404 is not proof of withdrawal. The route distinguishes two 404 causes; only one is evidence |
| 3 | URL handling split into outbound vs local (§07) | Aivis-OS applies no normalization, deliberately. Normalizing before the lookup loses real pages |
| 4 | Inventory row fields `layer` and `captureStatus` adopted (§03, §06) | Neither existed in rev 1; `captureStatus` separates regenerating from withdrawn |
| 5 | **Domain-matched business binding** (§06, §07, §11) | A business has exactly one domain (`Business.baseUrl`). Binding requires a host match; rev 1 made the admin pick blind from every business on the account |
| 6 | `hasMore` / `total` used for authoritative-run completion (§06) | Rev 1 had only `nextCursor` and no completion denominator |
| 7 | Serve-gate expectations dropped (§03) | Edge V-04 is a schema change, not a policy flag: `UrlJsonLdArtifact.urlId` is `@unique` |
| 8 | Platform matrix widened to WP 7.1 / PHP 8.5 | WordPress 7.1 and PHP 8.5.9 are current |
| 9 | Rate-limit wording corrected (§04) | No rate limiting exists; the real throttle is ours |
| 10 | Gaps closed: option keys, cron hooks, GC job, `PurgeResult`, depth limit, text domain, negative-cache naming, `url_key` canonicalisation | All were undefined in rev 1 |
| 11 | `data-aivis` marker documented as a shared contract (§14) | The edge worker depends on it; no document stated it |
| 12 | **Contract 1.9.0 adopted** (§03, §04, §06, §07a, §13, §19; spec 1.1.0, 2026-09-09) | All eleven API asks shipped: classification by `error.code`, 410 `withdrawn`, 426 and the version headers, bound tokens, chain `languageCode`, `?url=`, `?updatedSince=`, rate limits |
| 13 | **Connection test names the host and the reason; one settings form** (§11, #69) | On marketos.ro every failure read "Token invalid or revoked" — including an unreachable production host and a token that was never saved because nested forms broke the page |
| 14 | **Pipeline choice** (§06a; spec 1.2.0, 2026-11-21, #81) | Contract 1.11.0 serves the Universal Pipeline's document on routes of its own |
| 15 | ***Disable here* is a lasting decision, and bulk actions work** (§06 R-04, §11; spec 1.3.0, 2026-12-09, #82) | A disabled page was delivered again by the next full walk, and every bulk action on the Pages screen failed on a doubled security token |
| 16 | **Pages that no longer exist on the site are reported** (§11b; spec 1.3.0, 2026-12-09, #83) | Aivis-OS goes on listing a page that was deleted on the website. Only the site knows; until now it said nothing and showed such rows as needing attention |
| 17 | **The run id of a single-page refresh fits its column** (§06; spec 1.3.0, 2026-12-09, #84) | It was `manual-` plus a UUID, 43 characters for a `char(36)` column. The database layer refuses such a write, so *Refresh now* and the on-demand lookup could not store a new document |

---

## §02 · Invariants

Each maps to at least one automated test (§16).

| ID | Invariant |
|---|---|
| **WP-I1** | **Fail open.** Any connector failure returns the normal WordPress page. Never an error, redirect, maintenance page or non-2xx on the public path |
| **WP-I2** | **Local-only render path.** No blocking network call to Aivis-OS on a public request. At most one indexed local lookup plus serialization |
| **WP-I3** | **User-agent parity.** Identical JSON-LD for humans, search crawlers, AI crawlers, logged-in and anonymous, per canonical URL |
| **WP-I4** | **Additive output only.** Exactly one tagged Aivis-OS script when a valid artifact matches; nothing else modified or removed |
| **WP-I5** | **No content mutation.** Never `wp_update_post()`, status changes, revisions, or `post_modified` updates from sync or invalidation |
| **WP-I6** | **Secret containment.** The bearer token never appears in HTML, JS, REST responses, logs, exceptions, Site Health, or support bundles |
| **WP-I7** | **Zero-trust artifact handling.** Size-limited, strictly decoded, schema-checked, business- and host-bound, re-serialized, escaped (§08) |
| **WP-I8** | **Last-known-good, bounded by retraction.** A failed refresh never overwrites a valid artifact. An artifact is withdrawn only on admin disable, confirmed withdrawal (R-01), or inventory retirement (R-02) |
| **WP-I9** | **Nothing leaves the site.** No visitor, crawler, page-view, IP, UA or WP-user data goes to Aivis-OS — permanent (§13) — and the connector **pushes nothing at all**: its only requests to Aivis-OS are reads. The status of publishing is stored in the plugin and **fetched** by Aivis-OS from a read-only, key-gated endpoint (§11a) |
| **WP-I10** | **Honest cache status.** "Live on the site" is claimed only after adapter-confirmed invalidation or a public-page verification that finds the marker and the expected hash |
| **WP-I11** | **One chain per language.** Aivis-OS has no multilingual model — a chain is one language. An artifact is stored only from a chain the administrator assigned to the page's WordPress language; a language with no assigned chain receives nothing, and says so (§07a) |
| **WP-I12** | **Delivery, not judgment.** The plugin holds facts only the site can know (which object a URL is, the site's languages, what the page serves, which plugins are active, what the cache did) and performs actions only the site can perform (inject, purge, record). Judgments — whether a page is right, when to withdraw, what counts as a conflict, which version was correct, who to notify — are Aivis-OS's, reached from the status document and the public page. Where the plugin holds a judgment today it is interim, listed in §00 with the change that removes it |

---

## §03 · API contract

**Two instances.** Production and Test (their addresses are in `Options::ENVIRONMENTS` and nowhere
else, §11) serve the same contract from different accounts and data. A site talks to exactly one, chosen in
Settings (Q-01); a token issued on one instance is invalid on the other, and switching lets go of
everything that came from the previous one.

Base `<instance>/api/public/v1`; `AIVIS_API_BASE_URL` overrides it for custom hosts. Every request carries `Authorization: Bearer aivis_…`,
`Accept: application/json` and `User-Agent: aivis-os/<plugin semver> (…)` — the server compares that
version with its minimum client. Errors are `{"error":{"code","message","details"?}}`
(contract ≥ 1.1.0): `code` is stable and the connector branches on it; `message` is prose and may
change. A 1.0.0 envelope has no `code`; §04 keeps the two prose messages as a fallback.

**Authentication** (`lib/public-api/auth.ts`). Token format is `aivis_` + 32 random bytes base64url.
Only the SHA-256 digest is stored; the plaintext is shown once at creation. Two kinds of token
(contract ≥ 1.3.0, API-1): an **account-wide** token resolves to a user and reads every business
on the account; a **business-bound** token is created for one business — `/businesses` lists only
it and every other endpoint answers 404 outside it, exactly as for another account's data. `/me`
tells them apart: a bound token has `businessId` and `business{id,name,baseUrl}` and `email`/`name`
null; `permissions` is `["jsonld:read"]` for every token today (an open list). No expiry on either.
Revocation is a row delete; rotation is manual (create, swap, delete).

**Compatibility policy (contract ≥ 1.2.0, API-11).** The contract version is semver, published as
`info.version` and as `X-Aivis-Api-Version` on every response; additive changes bump the minor
within `/v1`, breaking ones go to `/v2` with six months of overlap. Every response also carries
`X-Aivis-Min-Client`; a `User-Agent: aivis-os/<semver>` below it is answered `426 Upgrade Required`
with `error.code: client_too_old` (the documentation routes `/openapi.json`, `/docs`, `/changelog`
never 426). `GET /changelog` publishes the version, minimum client, a raised minimum announced ahead
of enforcement (`nextMinClient{version,effectiveFrom}`), the rate limits and current deprecations;
retiring endpoints carry `Deprecation`, `Sunset` and `Link rel="deprecation"` headers, and
`GET /deprecation-probe` carries them permanently for testing. **Enums are open** (`state`, `layer`,
`captureStatus`, `error.code`, `permissions`): the document lists known values in descriptions, and
the connector treats an unknown value conservatively — an unknown `state` is not `ready`, an unknown
`captureStatus` means hold, an unknown `error.code` is handled by its HTTP status alone.

### Endpoints

| Endpoint | Plugin use |
|---|---|
| `GET /me` | Validate the token; `tokenName`, and either `email`/`name` (account-wide) or `businessId`/`business{id,name,baseUrl}` (bound); `permissions` |
| `GET /changelog` | Contract version, `minClientVersion`, `nextMinClient`, `rateLimits`, `deprecations`, entries. Read on every connection test (§11) |
| `GET /deprecation-probe` | Deprecated on purpose; carries the deprecation headers so a client can test its handling. Not used in production code |
| `GET /businesses` | Business selector. Returns `id`, `name`, `baseUrl`, `industry{key,name}`, `chainCount`, `createdAt`. A bound token sees one |
| `GET /businesses/{businessId}/chains` | Non-archived chains. Returns `id`, `name`, `description`, `state`, `currentStep`, `knowledgeGraphReady`, `graphScore`, `urlCount`, `createdAt`, and (≥ 1.4.0, API-10) **`languageCode`** — the one language its rows use, null when mixed or undeclared — with `urlLanguageCodes` and `declaredLanguageCodes` |
| `GET /chains/{chainId}/urls` | Inventory. Returns `id`, `url`, `chainId`, `businessId` (≥ 1.6.0), `languageCode`, `layer`, `captureStatus`, `jsonLd{ready,stale,generatedAt,suppressedAt}`. `?url=` (≥ 1.6.0, API-5) narrows to one page — exact plus trailing-slash variant, a miss is an empty page; `?updatedSince=<RFC 3339 with zone>` (≥ 1.7.0, API-6) is the change feed |
| `GET /urls/{urlId}` | One inventory row by id (≥ 1.6.0) |
| `GET /jsonld?url={absoluteUrl}` | Artifact by permalink: the freshest published copy across every chain and business the token reads. **Not used by the connector any more** — it cannot pin the chain (§07a) |
| `GET /urls/{urlId}/jsonld` | Artifact by inventory row: the path the connector fetches on, because it pins the chain |
| `GET /urls/{urlId}/jsonld/v2` | (≥ 1.11.0) The Universal Pipeline's document for the same row: the same envelope, the same errors. Fetched instead of the route above when the site delivers v2 (§06a) |
| `GET /jsonld/v2?url={absoluteUrl}` | (≥ 1.11.0) As `/jsonld`, over v2 documents. Not used, for the same reason |

**Enums (open).** `state`: `empty` \| `building` \| `ready` \| `re_ingesting`. `layer`: `structural_core`
\| `editorial`. `captureStatus`: `draft` \| `processing` \| `processed` \| `failed` \| `null`.
`error.code`: `bad_request`, `unauthorized`, `missing_token`, `invalid_token`, `forbidden`,
`account_deactivated`, `not_found`, `business_not_found`, `chain_not_found`, `url_not_found`,
`jsonld_not_generated`, `withdrawn`, `client_too_old`, `rate_limited`, `internal_error`. New values
may appear within v1 (see the compatibility policy above).

**Artifact envelope**, from both artifact endpoints — all eight fields required; since 1.1.0 the
published schemas allow additive fields, which the connector ignores (ZT-02 checks the eight):

```
urlId, chainId, businessId, url, languageCode, stale (bool), generatedAt (ts), jsonLd (object|array)
```

`jsonLd` is the Schema.org document itself, ready to embed. `stale` means the source page changed
after generation; stale documents are still served and **must still be used** — old structured data
beats none.

**Pagination.** All list endpoints: `?cursor=` + `?limit=` (default 100, **max 200** — request 200).
Responses carry `items`, `nextCursor`, `hasMore`, `total`. Follow `nextCursor` until null; `total`
gives the completion denominator a sync needs (§06).

**Confirmed behaviours** (rev 1 marked both `verify at build`):

- **Matching is exact plus a trailing-slash variant.** Nothing else — scheme swaps, host case and
  query strings are misses *by design* (`lib/public-api/lookup.ts`: "silently matching the wrong page
  would be worse than a 404"). See §07.
- **Multi-chain winner:** non-stale first, then newest (`compareJsonLdCandidates`).

**Present since 2026-09-08** (each was "absent by design" in 1.0.0 and requested in
[API-REQUIREMENTS.md](API-REQUIREMENTS.md)): unpublish as a publication state — `410 withdrawn` on
the artifact endpoints and `jsonLd.suppressedAt` + `ready:false` on inventory rows (≥ 1.5.0); a
strong `ETag` on every 200 with `If-None-Match` → `304` (≥ 1.8.0), `Cache-Control: private,
no-cache` and `Vary: Authorization`; the change feed `?updatedSince=` (≥ 1.7.0); rate limits — 600
requests per 60 s per token, `429 rate_limited` with `Retry-After`, `X-RateLimit-Limit`/`-Remaining`/
`-Reset` on every response (≥ 1.9.0).

**Still absent, by design.** No serve-gate (`validated` vs `latest`): one artifact per URL is an
enforced invariant (`UrlJsonLdArtifact.urlId @unique`), so there is no previous version to fall back
to. No tombstone for a *deleted* URL row — it simply disappears from the inventory, which is why the
periodic full walk (§06) still exists; "unpublish instead when consumers must learn about it". No
outbound refresh ping (API-6 part 2) in v1. No server-side URL normalization (API-8, declined). The
connector does not send `If-None-Match`: its inventory diff already avoids re-fetching an unchanged
artifact, and a 304 saves the transfer, not the lookup.

---

## §04 · HTTP status handling

| Status | Behaviour |
|---|---|
| `200` | Validate through §08 before storing or displaying anything |
| `304` | The answer to an `If-None-Match` the connector sent (§06a, P-06): the stored document is current. Nothing is written; the page counts as seen |
| `400` | Mark the URL request invalid; no retry without changing the request |
| `401` (`missing_token`, `invalid_token`, `unauthorized`) | Stop the sync, keep last-known-good rows. The connection test names the host that rejected the token (§11) |
| `403` (`account_deactivated`, `forbidden`) | Stop the sync, keep rows, show "Aivis-OS account deactivated" |
| `404 url_not_found` | New URL: negative-cache the miss (§06). Previously-stored URL: **deletion candidate**, R-01 |
| `404 jsonld_not_generated` | Never deactivate. Hold last-known-good; the page exists and only the artifact is missing (R-01a) |
| `404` with any other code (`business_not_found`, `chain_not_found`, `not_found`, a future one), or no code and an unrecognised body | Conservative branch: hold last-known-good, confirm via inventory (R-01a) |
| `410 withdrawn` | **Unpublished in Aivis-OS.** Deactivate now, purge, keep the row; it comes back through the inventory when republished (R-01b). No reachability proof needed: only Aivis-OS emits the code |
| `426 client_too_old` | Stop the sync, keep rows, record `AIVIS_CLIENT_TOO_OLD` once per hour, show "update required" on Status, in Site Health and as an admin notice. `X-Aivis-Min-Client` is remembered from every response so the comparison survives a plugin update |
| `429 rate_limited` | Honour `Retry-After`: the tick yields and continues a minute later; never sleep in-process. The tick also yields when `X-RateLimit-Remaining` drops below 20, leaving headroom for on-demand lookups and Aivis-OS's own status fetch |
| `5xx` (`internal_error`) / network / timeout | Keep last-known-good; retry via scheduled backoff. A 5xx *reached* Aivis-OS and is reported as such; status 0 (DNS, TLS, timeout) as "could not reach" |

Classification branches on `error.code` (contract ≥ 1.1.0). A 1.0.0 envelope carries no code, and
the two prose messages of that contract — `URL not found in your businesses`, `JSON-LD not generated
yet for this URL` — remain as the fallback; a code always wins over the message. An unknown code is
handled by its HTTP status alone, as the compatibility policy asks (§03).

**Transport.** `wp_safe_remote_get()`, TLS verified, **zero redirects** (a redirect would forward
the bearer token), fixed Aivis-OS host, 10 s timeout, 1 MiB response cap, connector version in the user
agent, JSON content type (charset parameter allowed), never on the public render path.

**Self-throttle.** Max 20 artifact requests per job (filter `aivis_connector_artifacts_per_job`);
batch scheduling; no in-process sleeps. Aivis-OS allows 600 requests per 60 s per token (§03), so the
cap is about not monopolising the window — the connection test, on-demand lookups and Aivis-OS's own
status fetcher share it — not about surviving without one.

---

## §05 · Data model

### Table `{$wpdb->prefix}aivis_jsonld`

Created and upgraded with `dbDelta()` plus a schema-version option.

| Column | Type | Purpose |
|---|---|---|
| `id` | bigint unsigned | Primary key |
| `url_key` | char(64) | SHA-256 of the normalized URL (§07) — unique index |
| `source_url` | text | Absolute URL as returned by Aivis-OS (audit) |
| `url_id`, `chain_id`, `business_id` | varchar(191) | Aivis-OS identities; winning chain |
| `language_code` | varchar(16) | Aivis-OS language |
| `published_at` | datetime | When what the page serves last changed: a new hash, or the row coming back into service (§11a) |
| `object_type`, `object_id` | varchar(16), varchar(191) | The WordPress object the URL last resolved to — `post`, `term` or `archive` — as a **fact**, never as identity (§11 moved pages, §11b gone pages, edit-screen box). Kept when a later sync resolves the address to nothing (G-11). Null when the address never resolved |
| `verified_at`, `verified_hash` | datetime, char(64) | When a loopback fetch last found the stored bytes on the page, and which bytes (§11a) |
| `json_ld` | longtext | Safely re-serialized document (ZT-05) |
| `content_hash` | char(64) | SHA-256 of the exact stored serialization |
| `source_generated_at` | datetime | Aivis-OS generation time, UTC |
| `source_stale` | tinyint(1) | Mirrors the API `stale` boolean. Stale artifacts remain serviceable |
| `active` | tinyint(1) | Runtime injection permitted |
| `local_post_id` | bigint unsigned null | Set when the URL resolves to a WP object via `url_to_postid()`, for cache invalidation; null for archives, terms and unresolvable URLs |
| `last_seen_sync_id` | char(36) | Last job that observed the URL |
| `missing_complete_runs` | smallint unsigned | Consecutive authoritative absences (R-02) |
| `last_synced_at` | datetime | Last successful validation |
| `suspended_at` | datetime null | Set by R-01: injection stopped, row kept pending inventory confirmation |
| `retired_at` | datetime null | Soft-retirement time |
| `last_error_code` | varchar(32) null | Why a row is holding or suspended — the status screen shows it |
| `pipeline` | varchar(8), default `v1` | Which pipeline built the stored document (§06a) |
| `source_etag` | varchar(191) null | The ETag the document came with, offered back only to the same pipeline's route (§06a, P-06) |

**Indexes:** primary key; unique `url_key`; `(business_id, active)`; `url_id`; `last_seen_sync_id`;
`retired_at`.

### Options — all non-autoloaded

| Key | Contents |
|---|---|
| `aivis_os_token_status` | Validation state, `tokenName`, and what `/me` said: `email` (account-wide) or the bound business (`bound`, `business_id`, `business_name`, `business_base_url`, `permissions`); on failure `failure{kind,status,detail,host}` — what went wrong and which host answered (§11) |
| `aivis_os_api_info` | The contract observed on the wire (§03, §19): `version`, `min_client`, `too_old` (a 426 was seen), `next_min_client{version,effective_from}` and `rate_limit` from `/changelog`, `seen_at` |
| `aivis_os_token` | The token, only when no constant is defined |
| `aivis_os_environment` | `production` \| `test` — which of the two Aivis-OS instances the site talks to (§03). Ignored when `AIVIS_API_BASE_URL` is defined |
| `aivis_os_pipeline` | `v1` \| `v2` — which pipeline's documents the site delivers (§06a). Default `v1` |
| `aivis_os_business` | Selected `businessId`, `baseUrl`, allowed hosts, and `chains`: the chain → language assignment (§07a) |
| `aivis_os_delivery` | Injection switch. A per-URL disable is not kept here: it is the row's own state (R-04) |
| `aivis_os_sync_state` | Cursors, current sync id and its `mode` (`full` \| `incremental`) and `since`, last completion, last full walk (`last_full_at`), `last_run_started_at` (the next feed's `updatedSince`), `force_full`, lock; and the results of the daily checks: `moved` (§11) and `gone` (§11b), each with its check time |
| `aivis_os_diagnostics` | Capped recent errors (100 entries, ring buffer) |
| `aivis_os_schema_version` | DB schema version |
| `aivis_os_status_key` / `aivis_os_status_disabled` | The read-only key Aivis-OS presents to fetch the status document (§11a); the explicit "disabled" marker |
| `aivis_os_uninstall_retention` | Whether uninstall drops data |

Transients may vanish before expiry and are never the only artifact store.

### Constants

`AIVIS_API_TOKEN` (preferred token location — §13), `AIVIS_API_BASE_URL` (a custom host for
development; it overrides and disables the environment switch). The base is never a free-text
setting, since an arbitrary endpoint would receive the bearer token: the UI offers exactly the two
Aivis-OS instances (§03).

### Cron

| Hook | Schedule | Work |
|---|---|---|
| `aivis_os_sync` | `aivis_os_interval` (default 15 min; options 5 min, hourly, manual) | Inventory and artifact sync |
| `aivis_os_gc` | daily | Delete rows whose `retired_at` is older than 30 days |
| `aivis_os_verify` | daily | Live verification of a sample, the conflict scan, the gone check and the moved check (§11, §11b) |
| `aivis_os_sync` (single event, arg `continue`) | +60 s, while work remains | Continuation of an unfinished inventory walk or artifact backlog (R-03) |

Custom schedules registered as `aivis_os_5min`, `aivis_os_15min`. Interval filterable via
`aivis_connector_sync_interval`. **One per-site lock, claimed atomically** in its own option row
(`aivis_os_sync_lock`, `INSERT IGNORE` — the mechanism core's own upgrader uses), taken over by
compare-and-swap only when older than 15 minutes (recovery recorded), released only by its owner.
The lock never lives inside the mutable sync state. WP-Cron is traffic-driven — the docs recommend system cron
hitting `wp-cron.php`, or WP-CLI.

**Two distinct negative caches, named separately** (rev 1 gave both the same name):

- `aivis_os_miss_{url_key}` — a `/jsonld` 404 for an unknown URL. TTL 6 h; cleared by any inventory
  change touching that URL.
- `aivis_os_sched_{url_key}` — the on-demand "already scheduled a fetch" guard. TTL 15 min.

---

## §06 · Synchronisation and retraction

### Sync

1. **Business binding — domain-matched.** A business has exactly one domain
   (`Business.baseUrl`, a single non-null string; there is no alias or multi-domain concept), so the
   selected business's `baseUrl` host **must** equal this site's `home_url()` host, modulo
   www-equivalence. The plugin auto-selects when exactly one business matches and refuses to bind to
   any business that does not (§11). Allowed hosts derive from `home_url()` / `site_url()` plus
   configurable aliases.
2. **Inventory walk.** `/businesses/{id}/chains` → for each chain **assigned to a WordPress
   language** (§07a; unassigned chains are listed for the status screen but never walked),
   `/chains/{id}/urls` with `limit=200`, following `nextCursor`. An assignment to a chain that no
   longer exists is dropped and recorded. A row naming another `businessId` is skipped and
   reported (ZT-03 on the row itself).
   **Two walk modes (contract ≥ 1.7.0, API-6).** A **full walk** reads every row; it runs on a
   fresh install, when `wp aivis sync --full` asks for one, and whenever the last full walk is
   older than six hours (`FULL_WALK_EVERY`, filter `aivis_connector_full_walk_every`, floor 15
   minutes). Between full walks the sync asks the **change feed** — `?updatedSince=` set to the
   previous run's start minus five minutes — which returns only rows that changed: added,
   edited, captured, (re)generated, marked stale, unpublished or republished. A deleted row leaves
   no trace in the feed, by Aivis-OS's design, which is why the full walk stays.
3. **Authoritative run.** A sync is *authoritative* only when it is a full walk in which every page
   of every chain completed and the row count reconciles with `total`. A partial traversal, and
   every change-feed walk, **never** retires anything for absence — but a row either walk *saw* is
   authoritative for itself (R-02a): an unpublish arrives through the feed as `ready:false` +
   `suppressedAt` and takes the block down within one interval.
4. **Target set.** The distinct absolute URLs with at least one row where `jsonLd.ready = true`.
5. **Artifact fetch.** `/urls/{urlId}/jsonld` per inventory row, max 20 per job, resuming from
   persisted cursors, yielding early when `X-RateLimit-Remaining` drops below 20. Fetching by id
   pins the chain; `/jsonld?url=` returns the freshest artifact across every chain on the account,
   which with one chain per language can be another language's page. "Refresh this URL now" and
   on-demand lookups therefore go through the inventory too: each chain assigned to the page's
   language is asked for its row (`/chains/{id}/urls?url=`, API-5), which also carries
   `captureStatus`; a ready row is fetched by id, an unready one applies R-02a for that row, and no
   row in any of those chains is R-01. `/jsonld?url=` (§07 outbound form) is not used.
6. **Store.** Validate through §08, then atomically upsert. Purge caches only after a successful
   commit and only when `content_hash` or `active` changed. Every run, the single-page refresh
   included, names itself with a plain UUID: the id is written to `last_seen_sync_id`, `char(36)`,
   and `$wpdb` refuses a write whose value does not fit its column instead of shortening it. Before
   1.2.0 the single-page refresh used a longer id and could not store anything (#84).

### Retraction

Rev 1 treated any confirmed 404 as proof of withdrawal. It is not: the API returns 404 both when a
URL is unknown *and* when its artifact merely does not exist yet, and the second happens during
ordinary operation — regeneration, a covering intent leaving the `deployment` phase, or an
`is_editable = false` page. Acting on it would pull live structured data off customer sites.

| ID | Rule |
|---|---|
| **R-01** | **Deletion, suspected.** A stored URL returns `404 url_not_found`, and API reachability is confirmed in the same run (another request succeeded, or a `/me` probe passes). The `Url` row is gone — Aivis-OS leaves no tombstone for a deleted row. **Suspend injection immediately and purge that URL's cache**, then confirm on the next authoritative inventory pass before setting `retired_at`. The delay before deletion exists because the same 404 appears when the token's binding or the business selection changes, which is not a retraction |
| **R-01a** | **Not a withdrawal.** `404 jsonld_not_generated`, a 404 with any other code, or an unrecognised 1.0.0 body: hold last-known-good, keep serving, re-check next run. Never deactivate |
| **R-01b** | **Unpublished, explicit.** `410 withdrawn` from either artifact endpoint (contract ≥ 1.5.0, API-2): **deactivate now** (`active` → 0, `AIVIS_RETRACTED`), purge, keep the row. No confirmation round and no reachability proof — only Aivis-OS emits the code. When the page is republished its inventory row is `ready` again, it becomes a fetch target, and the artifact re-activates the row |
| **R-02** | **Inventory retirement, in two steps.** A URL absent from one complete, authoritative sync is **suspended** — injection stops and its cache is purged — when its chain's pipeline is idle (`ready` or `empty`); while the chain is `building` or `re_ingesting` it is held through the first absence, because rows can be transiently missing mid-pipeline. Absent from a second consecutive authoritative sync it is **retired**: `active` → 0, `retired_at` set. Inactive rows are kept 30 days for rollback, never injected, then deleted by `aivis_os_gc`. A chain that disappears from a successful chain listing retires its rows at once. An empty chain reconciles to zero |
| **R-02a** | **Ready-flag withdrawal.** An inventory row reporting `jsonLd.ready = false` for a URL that was previously `true` deactivates it — unless `captureStatus` is `processing` (regeneration in flight) or a value the connector does not know (open enum: hold), in which case last-known-good is held. A row with `suppressedAt` set (unpublished, ≥ 1.5.0) deactivates whatever the capture is doing. A row the walk *saw* is authoritative for itself in both walk modes — an unpublish arrives through the change feed this way; only *absence* needs the full walk (R-02) |
| **R-03** | **Latency honesty.** A page **unpublished** in Aivis-OS stops being served within `sync interval + cache purge` (the change feed carries it, R-02a; a refresh sees the 410, R-01b). A page **deleted** in Aivis-OS is only noticed by a full walk: within `full-walk period (6 h) + sync interval + cache purge` while its pipeline is idle; while its chain is rebuilding, one full walk later. A sync backlog adds to it: artifacts are fetched at most 20 per tick, but a tick with work left schedules a **continuation a minute later** rather than waiting a whole interval, and the Status screen shows the pending count. The R-01 fast path applies only to URLs the plugin re-fetches. All of this presumes a real system cron; WP-Cron only runs on traffic. 5-minute intervals are recommended for retraction-sensitive sites; "Refresh this URL now" forces an immediate check |

Other retirement paths, unchanged: admin disconnect with explicit clear, business change, per-URL
admin disable (R-04).

**R-04 — Disabled here.** *Disable here* on the Pages screen (row link or bulk action) retires the
row with `AIVIS_ADMIN_DISABLED` and purges the page. The decision holds until *Restore*:

- the sync does not fetch the row, in either pipeline, even when Aivis-OS lists a newer document;
- *Refresh now*, a bulk refresh and an on-demand lookup do not ask Aivis-OS about it, and say so;
- no other outcome overwrites the reason the row carries;
- the clean-up that deletes rows Aivis-OS dropped after 30 days keeps it, because deleting the row
  would forget the decision.

A row retired because Aivis-OS no longer lists the page (R-02) is different: it comes back by
itself when Aivis-OS lists the page again. Before 1.2.0 the two were not told apart, and the next
full walk delivered a disabled page again.

**Why this matters more here than at the edge.** The edge worker cannot retract a block that the
origin shipped — removing origin markup is modification, fenced out by its I4/D6. WordPress owns its
retraction path completely; nothing downstream will catch a mistake made here.

---

## §06a · Pipelines — which document a site delivers

Aivis-OS builds JSON-LD with two pipelines. The standard one (**v1**) is what §03 to §06 describe.
The Universal Pipeline (**v2**) runs beside it as a test and writes its own document per page. From
contract 1.11.0 the API serves the v2 document on two routes that answer exactly like the v1 ones
(§03): the same envelope, the same two 404 codes, the same 410.

**One choice per site** (`aivis_os_pipeline`: `v1` or `v2`, default `v1`), under Settings →
Delivery and with `wp aivis pipeline`. The site delivers the documents of the chosen pipeline. It
is a choice of source, not a judgment (WP-I12): the plugin does not compare the two documents and
never chooses between them by itself.

**What the API tells a client about v2, and what it does not.** Verified against the platform
source (`epoint-digital/aivis@7faf505`, 20 Nov 2026):

| Question | v1 | v2 |
|---|---|---|
| Is there a document? | `jsonLd.ready` on the inventory row | Only the artifact route says: 200, or 404 `jsonld_not_generated` |
| Did it change? | `jsonLd.generatedAt` and `stale` on the row, and the row appears in the change feed | Only the artifact route says. A v2 document that is built or rebuilt changes nothing on the row and does not appear in the change feed |
| Is the page unpublished? | `jsonLd.suppressedAt` on the row; 410 on the route | The same field and the same 410: one decision for both pipelines |
| Is the page gone? | Absent from a complete full walk (R-02) | The same |

With v2 selected the connector cannot be told what changed. It has to ask.

**Rules with v2 selected.**

| ID | Rule |
|---|---|
| **P-01** | **Every run is a full walk.** The change feed is not used: it reports changes of the v1 document only |
| **P-02** | **Every published page is asked** for its v2 document on every run, by id (`/urls/{urlId}/jsonld/v2`), whatever `ready`, `stale` and `generatedAt` say. An unpublished page is not asked |
| **P-03** | **The inventory row decides presence and unpublish, never readiness (R-02b).** `suppressedAt` deactivates (R-02a). Absence suspends and retires as in R-02. `ready: false` does nothing here: it describes the v1 document |
| **P-04** | **The route's answer decides the document.** 200 is stored after the zero-trust pipeline of §08, unchanged. 404 `jsonld_not_generated` holds (R-01a). 404 `url_not_found` suspends (R-01). 410 deactivates (R-01b) |
| **P-05** | **A page keeps the block it has until the chosen pipeline has a document for it.** Switching pipelines takes nothing down (WP-I8). Each row records which pipeline built its document (`pipeline`). A page that still carries the other pipeline's block is marked `AIVIS_NOT_GENERATED` once, appears under *Holding last good*, and is counted on Status |
| **P-06** | **Conditional requests.** The ETag a stored v2 document came with is sent as `If-None-Match`; a 304 means unchanged and nothing is written. An ETag is offered only to the route of the pipeline that built the document, and only for a healthy row |
| **P-07** | **Quiet polling.** "No v2 document" is the ordinary answer for part of a site. A page with nothing stored is not reported; a page that keeps the other pipeline's block is reported once, not on every run |
| **P-08** | **Contract floor.** When the instance reports a contract below 1.11.0, nothing is asked on the v2 routes, `AIVIS_PIPELINE_UNAVAILABLE` is recorded once, and what is served stays served. An unknown contract version counts as "ask": a route an instance does not have answers a 404 the connector cannot attribute, which holds (§04) |

**Back on v1** the rules of §06 apply again, with one addition: a row whose document v2 built is
fetched through the v1 route even when the dates agree. A page v1 has no document for is treated
by R-02a like any other row: it keeps its block while its capture is processing and loses it
otherwise.

**Switching** records `AIVIS_PIPELINE_SWITCHED`, drops a run in flight and requests a full walk.
Nothing is purged at the switch itself; a page is purged when its block changes.

**Unpublish first (R-03).** Rows the walk reports as unpublished stop serving before any document
is fetched, in either pipeline. With v2 the queue of pages to ask is the whole site, and an
unpublish must not wait behind it.

**Cost, stated honestly.** v1 costs requests in proportion to what changed. v2 costs one request
per published page per run: 87 pages at a 15-minute interval are 87 conditional requests every
quarter hour, asked 20 per tick. A site with thousands of pages cannot hold a 15-minute interval
with v2; the Status screen shows the backlog. A rebuilt v2 document reaches its page within one
complete round. The cure is on the API side,
[API-12](API-REQUIREMENTS.md#api-12--v2-state-in-the-inventory-and-the-change-feed): v2 state on
the inventory row and v2 changes in the change feed.

**Test cases.** `tests/php/PipelineTest.php` holds TC-01 to TC-17; `tests/unit/run.mjs` covers
R-02b in the reference logic; `tests/contract/run.mjs` covers the v2 routes of the mock, validated
against the vendored contract.

---

## §07 · URL handling — two different jobs

Rev 1 conflated these. They are separate, and the distinction is load-bearing because Aivis-OS applies
**no normalization at all**, on purpose.

### Outbound — what goes in `?url=`

Send the page's canonical permalink **unmodified**: the exact absolute URL WordPress would emit as
`rel="canonical"`, including any meaningful query string. Do not strip, reorder or lowercase
anything. Aivis-OS matches exact plus trailing-slash only, so "helpful" normalization turns a hit into
a silent miss.

### Local — what becomes `url_key`

For the local index only: scheme `http`/`https` only; lowercase scheme and host; strip default ports
and fragments; drop tracking-only parameters (`utm_*`, `gclid`, `fbclid`, `msclkid`, `_ga`); keep
semantically meaningful parameters, sorted deterministically; preserve path and percent-encoding
semantics. **Trailing slash canonicalises to the form without it** — both variants map to the same
key. `url_key` = SHA-256 of the result.

### Binding, before any row is stored (ZT-03)

- The selected business's `baseUrl` host equals this site's host — checked at bind time and
  re-checked on every authoritative sync, so a business edited in Aivis-OS to point elsewhere unbinds
  instead of quietly serving another site's data.
- Response `businessId` equals the selected business — **always**.
- Response `chainId` belongs to the selected business's known chain set — **when inventory context
  exists**. Strictly stronger than the business check, since `Chain` has a hard FK to `Business`, but
  unavailable on the on-demand path for an unsynced URL, which is why both checks exist.
- Response `url` host is in the allowed hosts.
- Requested URL and returned URL are equal or an approved trailing-slash alias.
- `urlId` and `chainId` are non-empty.

The business check is not ceremony, and the domain check does not replace it. `Business.baseUrl` is
**not unique**, so two businesses on one account can carry the same domain — a live business and a
rebuild is the ordinary way that happens. `/jsonld?url=` gathers candidates across **every business
on the account** and returns the freshest, so domain matching alone would still let the wrong
business's structured data onto the site, with no error anywhere. Domain match picks the right
candidate set; `businessId` equality pins the one the admin actually chose.

---

## §07a · Languages — one chain per language

**Decision (2026-09-06).** Aivis-OS has no multilingual capability: intents and forensic prompts
are bound per language, so **each chain is one language**. The connector assumes each WordPress
language has its own chain, and the administrator states which chain serves which language.

### How WordPress manages languages

WordPress core has **one locale per site** (`WPLANG`, `determine_locale()`) and no multilingual
content model — as of 7.1 that is still Gutenberg phase 4, targeted for 2027+. Languages therefore
come from a plugin, each with its own API and URL scheme:

| System | Language list / current | Post-level language | URL schemes |
|---|---|---|---|
| **WPML** | `wpml_active_languages`, `wpml_current_language`, `wpml_default_language` filters | `wpml_post_language_details` | directory `/de/`, subdomain `de.example.com`, separate domain, `?lang=` |
| **Polylang** | `pll_languages_list()`, `pll_current_language()`, `pll_default_language()`, `pll_home_url()` | `pll_get_post_language()` | directory, subdomain, domain, `?lang=` |
| **TranslatePress** | `trp_settings` option (`publish-languages`, `default-language`, `url-slugs`) | none — same post, translated in place | directory only |
| **Weglot** | `weglot_get_original_language()`, `weglot_get_destination_languages()` | none — same post | directory only |
| **MultilingualPress / multisite** | one site per language | n/a | one domain or subdomain per site |
| **Core only** | `determine_locale()` | n/a | single language |

`Delivery\Language` detects the provider in that order and exposes the site's languages
(`code`, native name, locale, home URL, default flag), the language of a URL **resolvable from
cron** (post language where the provider has one, else the longest matching language home URL,
else the default), and the hosts language home URLs use. Two filters cover anything else:
`aivis_connector_site_languages` and `aivis_connector_url_language`.

### Assignment

- Stored as `aivis_os_business['chains']` = `chain_id → language code`. A chain serves exactly
  one language; a language may have several chains (structural core + editorial, say).
- **Automatic only where there is nothing to decide:** one site language → every chain is
  assigned to it, except a chain Aivis-OS itself reports as another language; several languages →
  a chain is assigned only when the language Aivis-OS reports for its pages matches exactly one of
  them. Anything else waits for the admin, and nothing syncs until then.
- "What Aivis-OS reports" is the chain's own `languageCode` (contract ≥ 1.4.0, API-10): the one
  language its URL rows use, or its single declared language while it has no rows. It is **null
  for a mixed chain** — rows in several languages, or declared with several — and the connector then
  shows the languages it holds (`urlLanguageCodes`) and leaves the decision to the admin: assign the
  one language this site should take from it, or split the chain in Aivis-OS. Chains are many-to-many
  with languages in Aivis-OS's own schema; this connector's one-chain-one-language model is the
  recommended shape, not a constraint Aivis-OS enforces (product caveat, open with the Aivis-OS team).
- **Unassigning a chain stops it now:** its rows are deactivated (`AIVIS_LANGUAGE_UNASSIGNED`)
  and their caches purged; re-assigning brings them back on the next sync.

### Enforcement (ZT-03, extended)

- The inventory walk covers assigned chains only, and reconciles over that set.
- Every inventory target is fetched by `urlId`, and the envelope's `chainId` must be one of the
  chains assigned to **the page's WordPress language**. A refresh or on-demand lookup asks each
  chain of the page's language for its row (`/chains/{id}/urls?url=`, API-5) and fetches by
  `urlId` from there; `/jsonld?url=` is not used, because it answers with the freshest copy across
  every chain and business the token reads. Inventory rows naming another `businessId` are skipped
  and reported (`AIVIS_SCOPE_MISMATCH`).
- Aivis-OS's per-URL `languageCode` disagreeing with the assignment is **reported, not acted on**
  (`AIVIS_LANGUAGE_MISMATCH`, per chain per run, shown on Status and in Site Health) — the
  assignment is the admin's decision, and the chain's own language stands next to it on Settings.
- **How Aivis-OS finds a chain's pages:** by following links, or by URLs entered manually. There is no
  host, subdomain or URL-scheme concept on the Aivis-OS side, and **no correlation between the URLs of
  different languages** — a page and its translation are unrelated rows. The connector therefore
  never derives one language's URL from another; it matches each page by its exact URL against
  the chain assigned to that page's language. Language subdomains are only an allowed-hosts matter
  here. **A separate domain per language is out of scope:** one business has one `baseUrl`, so each
  domain needs its own business and its own WordPress site.

### Surfaces

Settings → *Languages & chains* (chain table with what Aivis-OS reports, a language select per
chain, a per-language summary); Status (languages table with counts, language column per page and
per chain, mismatch chips); Site Health `aivis_os_languages` (critical when a language has no
chain); `wp aivis languages [assign <chain> <lang>|auto]`; the status document (§11a) carries the
assignment.

---

## §08 · Zero-trust ingestion

Aivis-OS output is untrusted input. The WordPress mirror of the edge connector's S-01…S-06.

| Gate | Requirement |
|---|---|
| **ZT-01 Transport** | HTTPS only, TLS verified, zero redirects, fixed host, 1 MiB cap, JSON content type |
| **ZT-02 Envelope** | Require the eight v1 fields (§03) with correct types. Unknown *additional* fields are ignored (forward-compatible); violations of the pinned schema reject |
| **ZT-03 Scope** | URL, host, business and chain binding per §07 |
| **ZT-04 Structure** | Exception-based decode; object or array root only; **maximum nesting depth 32** (matching the edge connector's S-04); reject invalid UTF-8, non-finite numbers, scalar roots, excess nesting, oversize. Never validate Schema.org semantics — that is Aivis-OS's job |
| **ZT-05 Safe re-serialization** | Plugin-generated serialization, never the raw API substring. `JSON_HEX_TAG \| JSON_HEX_AMP \| JSON_HEX_APOS \| JSON_HEX_QUOT \| JSON_UNESCAPED_SLASHES \| JSON_UNESCAPED_UNICODE \| JSON_PRESERVE_ZERO_FRACTION` — `JSON_HEX_TAG` makes `</script>` breakout impossible |
| **ZT-06 Atomic commit** | Validate and serialize before the write transaction; atomic upsert; prior row preserved on failure; hash computed from the exact stored bytes; purge only after a successful commit and only when hash or activation state changed |

**Stable error codes:** `AIVIS_AUTH_401`, `AIVIS_HTTP_TIMEOUT`, `AIVIS_SCHEMA_INVALID`,
`AIVIS_SCOPE_MISMATCH`, `AIVIS_RETRACTED`, `AIVIS_DB_WRITE`, `AIVIS_PURGE_UNSUPPORTED`,
`AIVIS_LANGUAGE_UNASSIGNED`, `AIVIS_LANGUAGE_MISMATCH` (§07a).

---

## §09 · Delivery

**Hook:** `wp_head`, priority 100. No output buffering or document rewriting in v1. Themes must call
`wp_head()`; absence is a Site Health warning.

**Output**, exactly one element:

```html
<script type="application/ld+json" data-aivis="1" data-aivis-hash="<sha256 of the content>">…</script>
```

**Gates:** site-wide switch on; a normal public front-end HTML GET; not admin, REST, AJAX, feed,
robots, sitemap, trackback, preview or a WordPress 404 page; the URL resolves safely; an active
matching local artifact exists; the stored integrity hash passes. A per-request guard prevents
duplicate emission.

> Note the collision rev 1 never flagged: a **WordPress 404 page** is an injection gate, while an
> **HTTP 404 from Aivis-OS** is a retraction signal. Same number, unrelated meanings.

**Performance budget:** zero outbound network calls, at most one indexed query, p95 connector
overhead **< 5 ms** excluding JSON write-out, no front-end writes except the deduplicated
miss-scheduling guard.

---

## §09a · Aivis-OS is the primary source of structured data

Any JSON-LD on a page that the connector did not emit is a **conflict**: two
`Organization` or `WebSite` nodes on one page give search engines conflicting
answers. The connector identifies such blocks, attributes them where a marker
allows (Yoast, Rank Math, All in One SEO, SEOPress, Slim SEO, Schema Pro, WPSSO,
or *unknown* for theme/hand-written blocks), extracts their `@type`s, and flags
them **red**. Publishing is never blocked.

**Detection** runs on the background loopback scan — daily, on demand, and once
after the first authoritative sync — over up to 10 active pages. Never on the
render path. Active emitter plugins are also detected statically so the warning
can appear before the first scan.

**Override.** The admin can acknowledge the current conflict set ("Override — I
know, keep publishing"). The red warning stays silent until the *set* changes
(new page, new source, new types), then re-arms. Site Health reports an
acknowledged set as *recommended*, an unacknowledged one as *critical*.

**The connector never changes another plugin.** It does not register filters,
disable modules or alter anyone else's output — decision of 2026-09-06 (#38).
For each known source it shows the admin *where* to switch that output off
(Yoast, Rank Math, All in One SEO, SEOPress, Slim SEO, Schema Pro, WPSSO) and
generic guidance for unknown blocks. Making Aivis-OS the only source is the
admin's action, taken in the other plugin.

**Notifications — to the admin, never to visitors.** Inside WordPress: the red
notice on the plugin screens, a one-line pointer on the Dashboard and Plugins
screens, a Conflicts tile and per-URL badge on Status, a Site Health test, an
**admin-bar warning** visible to logged-in users with the manage capability on
the front end as well. No email: who is told is notification policy, and policy is Aivis-OS's
(WP-I12). Toward Aivis-OS: **nothing is sent.** Aivis-OS fetches the status document (§11a), which
includes the conflict set, and can verify any page itself from the public HTML and its
`data-aivis-hash`.

## §10 · Cache publication

```php
interface CacheAdapter {
    public function is_available(): bool;
    public function purge_urls( array $urls ): PurgeResult;
    public function purge_all(): PurgeResult;   // first activation / deactivation only
}
```

`PurgeResult` — rev 1 named the states but never defined the shape:

```php
final class PurgeResult {
    public string $state;        // confirmed | requested | unsupported | failed
    public int    $purged;
    public array  $failed_urls;
    public ?string $message;     // sanitized, never contains credentials
}
```

`confirmed` is the only state that permits a "Live on the site" claim (WP-I10). `requested` means
the provider accepted without confirming. Provider-safe batching; sanitized errors; no Aivis-OS
credentials ever reach an adapter. Unsupported infrastructure is reported as manual-purge-required —
never as live.

---

## §11 · Admin, status and verification

**Settings.** One form (§11, #69 — a nested form closes the outer one in every browser, which
silently broke Save and tested a token that was never stored). Environment switch (Test or
Production — §03, Q-01), token entry (with the source and what it can reach stated plainly — §13),
**Save & test connection**: saves the page, then verifies the token via `/me` and reads
`/changelog`. The result names the environment and the reason — "Could not reach the Production environment (…)",
"The token was rejected by the Test environment (invalid_token — …)", "Plugin update required
(minimum x.y.z)", "account deactivated", "rate-limited" — never a blanket "token invalid" for a
host that did not answer. **Addresses are never shown:** the interface, CLI output, recorded events
and the documentation name the two instances by their environment only
(`Options::instance_label()`, `Options::name_instances()`); a custom host fixed by
`AIVIS_API_BASE_URL` is the site's own and is shown. Domain-matched business
selector, **languages & chains** (§07a), injection switch, sync interval, cache adapter selection.
The environment is shown on Status, flagged in Site Health while on Test, and carried in the status
document (`api.environment`).

**Business selector behaviour**, given one business has exactly one domain:

| `/businesses` rows matching this site's host | Behaviour |
|---|---|
| Exactly one | Auto-selected and shown as confirmed. No decision asked of the admin |
| More than one (same domain onboarded twice) | The admin must disambiguate. The list shows `name`, `createdAt`, `chainCount` and `industry` so the live business is distinguishable from a rebuild |
| None | Hard error: "No Aivis-OS business matches this site's domain." Non-matching businesses are **not** offered — binding to one would ship another site's structured data |

**Status.** An overview a human can read in ten seconds: sync state and last authoritative
completion; clickable counts of active, stale, holding, suspended, retired and conflicting pages;
a **Needs attention** list (suspended, holding, moved, conflicts, languages without a chain,
unassigned chains — each a link to the filtered Pages view, or "Nothing needs you"; pages that no
longer exist on the site are left out of it and have a box of their own, §11b); languages with
their chains; chain state and assigned language per chain; real retraction latency (R-03); recent
errors by stable code. **No page list on this screen.**

**Pages.** WordPress's own list table (`WP_List_Table`): paginated (per-page in Screen Options,
default 50, max 200), sortable, searchable by URL, filterable by state, language and chain, with
views *All · Needs attention · Injected · Stale · Holding · Suspended · Retired · Moved · No longer
on this site · Other JSON-LD*. Opens on *Needs attention* when that view is non-empty. Row actions: refresh now, disable
here / restore, open page. Bulk actions on at most 200 selected rows: refresh (schedules lookups),
disable, restore — processed on the screen's load hook with a nonce. The smallest customer has
hundreds of pages; nobody reads the list, they search it or act on the attention view.
`wp aivis pages` offers the same views, filters and search.

**Live verification.** Fetch a sample page over loopback (TLS verified; filter
`aivis_connector_verify_sslverify` for hosts whose loopback certificate does not match), require
HTTP 200, strip HTML comments, and locate the actual `<script type="application/ld+json"
data-aivis="1">` element; "live" means its content equals the stored bytes exactly. A non-200 or a
blocked loopback is *could not verify*, never *not live*. The conflict scan applies the same rule.
*`verify at build`* — loopback is blocked on some hosts; fallbacks are an admin-browser check and
`wp aivis verify`.

**Moved pages.** The daily job compares each active row's object (post, term or post-type archive)
with the URL Aivis-OS crawled. A page whose address changed is **reported** — Status box, Site Health
(recommended), `delivery.moved` and per-page `currentUrl` in the status document — and nothing else
happens: the row stays keyed to the URL Aivis-OS has, and Aivis-OS decides whether to re-crawl, redirect
or retire (WP-I12). First-seen time is kept across checks. A page whose object was deleted or is no
longer public has not moved: it is gone (§11b, G-08). A trashed page's address ends in `__trashed`,
and before 1.2.0 that was reported as its new address.

**Edit screens.** A read-only Aivis-OS box on post and term edit screens shows state, hash prefix,
generated / published / last-seen times, a moved note, and a link to Status. Nothing to click.

**WP-CLI:** `wp aivis connection test`, `wp aivis sync --all`, `wp aivis status [--format=json]`,
`wp aivis verify [--url=…]`, `wp aivis languages [assign <chain> <lang>|auto]`,
`wp aivis status-key [show|regenerate|disable]`, `wp aivis pages [--state=…]`,
`wp aivis gone [--check]` (§11b), `wp aivis pipeline [v1|v2]` (§06a).

---

**The Pages form and its nonce.** The Pages screen is one GET form around a `WP_List_Table`. The
list table prints a `_wpnonce` of its own (action `bulk-pages`) into that form, after the form's
own. A browser sends both and PHP keeps the last. The form's nonce therefore travels under its own
name, `aivis_bulk_nonce` (`Menu::BULK_NONCE_FIELD`); under the shared name every bulk action died
with "The link you followed has expired" (before 1.2.0). After a bulk action the browser returns
to the view it came from. The row links (*Refresh now*, *Disable here*, *Restore*) are signed
links of their own and were not affected.

**Pipeline (§06a).** Settings → Delivery carries the *JSON-LD pipeline* select (Standard pipeline (V1),
Universal Pipeline (V2)), marked *Test pipeline* while V2 is chosen and *Not offered by this
instance* below the contract floor. The Connection box on Status names the pipeline and counts the
served blocks the other pipeline built (the *Pipelines* box further down is another matter: each
chain's build state). Site Health has *Aivis-OS: JSON-LD pipeline* (good for V1,
recommended for V2, critical when the instance does not offer the choice). `wp aivis pipeline`
shows and switches it; `wp aivis status` lists it. The status document carries it as
`delivery.pipeline`.

---

## §11a · Status for Aivis-OS — stored here, fetched by Aivis-OS

**Decision (2026-09-06).** The connector does not push anything to Aivis-OS. It keeps the status of
publishing in the plugin, and Aivis-OS fetches it when it wants to. This replaces the API-9 push.

**What is stored.** Per URL, on top of the sync state the table already holds: `published_at` —
when what the page serves last changed (a new content hash, or a row coming back into service) —
and `verified_at` / `verified_hash` — when a loopback fetch last found the stored bytes on the
page. The daily verification and the conflict scan both record it, so on an ordinary site up to
ten pages a day carry a fresh `verified_at`; `wp aivis verify --url=…` records one on demand.

**How it is served.** WordPress REST, read-only, GET only:

| Route | Returns |
|---|---|
| `GET /wp-json/aivis-os/v1/status` | Connector, version, document `schema`, site host, `businessId`, sync (last complete, authoritative, interval, next, counts), delivery (injection switch, pipeline, last verification, moved pages, gone pages — §11b), cache (adapter, last purge), languages (provider, site languages, chain assignment, mismatches), conflicts (fingerprint, acknowledged, scan, active plugins, items), and the URL of the per-page route |
| `GET /wp-json/aivis-os/v1/status/urls?cursor=&limit=` | Per page: `url`, `urlId`, `chainId`, `languageCode`, `state` (`published` \| `stale` \| `holding` \| `suspended` \| `retired` \| `inactive`), `contentHash`, `generatedAt`, `publishedAt`, `lastSyncedAt`, `verifiedAt`, `verifiedHash`, `errorCode`; the site's own facts about the page: `objectType`, `objectId`, `currentUrl` (when it moved, §11), `goneReason` and `goneSince` (when it is gone, §11b). Paged by row id (`nextCursor`, `hasMore`), `limit` ≤ 500 |

`wp aivis status --format=json` prints the same document, built by the same code.

**How it is gated.** A **status key** issued by this site (`aivis_status_…`, generated on
activation, shown under Settings → *Status for Aivis-OS*, regenerable and disableable there and via
`wp aivis status-key`). Aivis-OS presents it as `Authorization: Bearer …`; it is compared in constant
time, accepted from the header only — never a query parameter — and the responses are
`Cache-Control: no-store`. The admin enters the key in Aivis-OS for the business (API-9). The key is
**not** the API token and reaches nothing but this document; the document names the site's pages
and their publishing state and never contains the token (AC-27).

**Why pull.** Nothing about the site is emitted on a schedule the site does not control; a site
that is switched off simply stops answering; Aivis-OS decides when and how often to look; and WP-I9
becomes literal — the connector's outbound traffic is reads of the Aivis-OS API and nothing else.

---

## §11b · Pages that no longer exist on this site

**Decision (2026-12-09, #83).** Aivis-OS lists the addresses it crawled. When a page is deleted or
unpublished on the website, Aivis-OS goes on listing it and the connector keeps its row. Whether
an address still leads to a published page is a fact only the site has (WP-I12). The connector
establishes it, shows it and makes it readable for Aivis-OS. It does not act on it.

The rules use no WordPress terms, so that every connector can follow them. The WordPress binding
comes after the table.

**Terms.** A *listed page* is a row of the bound business that Aivis-OS still lists: every row
except one retired because Aivis-OS dropped the page (R-02), because its chain vanished or because
its chain lost its language (§07a). A row an administrator disabled (R-04) is a listed page. The
*recorded object* is the object the address last resolved to (§05). *Gone* means: the address no
longer leads to a published page on this site. There are three reasons, and each names its evidence:

| Reason | Meaning | Evidence |
|---|---|---|
| `deleted` | The recorded object no longer exists | The site's own data |
| `unpublished` | The recorded object exists and is not public | The site's own data |
| `not_found` | The site cannot attribute the address to an object, and it answers 404 or 410 for it | The site's own answer over loopback |

| ID | Rule |
|---|---|
| **G-01** | **Reported, never acted on.** No row is retired, deleted, deactivated or left out of the sync because its page is gone. §06 decides what is stored and served, as before. Nothing is lost by that: a "not found" page never carries a block (§09) |
| **G-02** | **Every listed page is checked**, whatever its state: served, holding, suspended, not injected, disabled here. A row retired because Aivis-OS no longer lists the page is not checked. Without a bound business nothing is checked and the list is empty. One check covers at most 2,000 rows, by row id |
| **G-03** | **The site's data first; it costs no request.** A row whose recorded object exists and is public is *present*. Otherwise the address is resolved again: when it leads to a public object now, the page is present (the address was given to another page). Otherwise the page is gone, `deleted` or `unpublished` after what happened to the recorded object. A row without a recorded object whose address resolves to nothing cannot be settled this way (G-04) |
| **G-04** | **The site's own answer for the rest.** At most 20 such addresses per check are asked over loopback, in rotation by row id so that each is reached in turn, and for at most 20 seconds in all. The request is a HEAD that follows at most two redirects. A 404 or 410 is asked again with GET, and only when both answers are 404 or 410 is the page gone, `not_found`. A 2xx answer means present. Anything else (no connection, a timeout, 3xx, 401, 403, 5xx) is not evidence. **The site asks only itself:** an address on another host than the site's own (a leading `www.` aside) is never requested, neither as a question nor as the control. A staging copy bound to the live business must not question the live site, and must not report its pages. An address that was not asked, or whose answer is not evidence, keeps the verdict it had |
| **G-05** | **Control request.** Answers count only in a check in which a page the site knows to be published answered 200 to the same kind of request: the first row G-03 found present, or the home page when there is none. A site with broken rewrite rules answers "not found" for every page, and that must not be reported as a site without pages. When the control fails nothing is asked and earlier `not_found` verdicts stay. What the control was and what it answered is kept, and the command line shows it |
| **G-06** | **When.** Once a day with the other daily checks, before the moved check; after *Sync now* in the admin, with five addresses instead of 20; and on demand from the command line. Never on a public request (WP-I2) |
| **G-07** | **First seen, and forgotten at once.** An entry keeps the time the check first found the page gone. A page that is found again leaves the list in the same check. New entries are recorded once per check as `AIVIS_URL_GONE`, with their number and the first address; a page that stays gone is not recorded again |
| **G-08** | **Gone is not moved.** A row whose recorded object is deleted or not public is never reported as moved (§11) |
| **G-09** | **Shown where pages are shown.** *Pages* has the view *No longer on this site*, and in every view the row says the reason and since when. *Needs attention* leaves gone pages out, on Pages and on Status: no state of a page that does not exist needs anyone on this site. *Status* shows a box with the count while the list is not empty. There is no Site Health test, for the same reason |
| **G-10** | **Readable for Aivis-OS** (§11a). In the status document: `delivery.gone`, at most 200 entries `{url, reason, since}`, longest gone first; `delivery.goneCount`, the number of all of them; `delivery.goneCheckedAt`. Per page: `goneReason` and `goneSince`, both null for a page that is there. These are additions; `schema` stays 1 |
| **G-11** | **The recorded object is kept.** When a document is stored and the address resolves to no object, the row keeps the object it had. Before 1.2.0 it was overwritten with nothing, which lost the evidence for `deleted` and ended a moved report by itself |

**What Aivis-OS does with the report** is its own decision: drop the address from the chain, crawl
it again, or leave it. When Aivis-OS drops it, the next full walk retires the row (R-02) and the
page leaves the list (G-02). Until Aivis-OS's reader of the status document knows the new fields
it ignores them, because it keeps only the fields it knows. On the site a person can hide such a
row with *Disable here* (R-04); the page stays in the report.

**Why the connector does not act.** The site knows that a page is gone, not why. A page is
unpublished for a day while it is rewritten, and a deleted page comes back from the trash. Retiring
the row would be a decision about the page's future, and the next sync would undo it, because
Aivis-OS still lists the page.

**Limits, stated honestly.** A page is noticed within a day, not at once. A site whose loopback is
blocked gets object evidence only: an address that never resolved to an object stays unsettled
there. So does an address on another host: a site that serves its languages on separate domains
asks only the domain of its home address. A page cache that still answers 200 for a deleted page
delays `not_found` until the cache lets go. An address the site redirects to another page answers
2xx in the end and is not gone. Beyond 2,000 listed pages the rows with the highest ids are not
checked.

**WordPress binding.**

| Rule term | WordPress |
|---|---|
| Recorded object | `object_type` and `object_id` on the row (§05) |
| Exists and is public | A post for which `is_post_publicly_viewable()` is true (trash, draft, pending, private and scheduled are not public); a term that exists; a post type that still has an archive |
| Resolving the address again | `ObjectResolver::for_url()`: `url_to_postid()`, then post-type archives, then terms |
| Loopback | `wp_safe_remote_head()` and `wp_safe_remote_get()` with the settings of the live verification (§11) and a timeout of 5 s |
| The site's own host | The host of `home_url()`, compared without a leading `www.`, as `url_to_postid()` compares (`Verifier::on_this_site()`) |
| Where the list lives | `aivis_os_sync_state`: `gone` (by `url_key`: `url`, `reason`, `since`, and `http` for `not_found`), `gone_checked_at`, `gone_checked`, `gone_http` (`ok`, `unavailable` or `not_needed`), `gone_control` (`url` and `answer` of the control request), `gone_probe_after` (the rotation) |
| Code | `Sync\Verifier::check_presence()`, `ObjectResolver::presence()`, `Repository::rows_for_presence()` |
| Command line | `wp aivis gone [--check] [--format=…]`, `wp aivis pages --state=gone`, a `gone_pages` line in `wp aivis status` |

**Test cases.** `tests/php/GonePagesTest.php`:

| ID | Case | Rule |
|---|---|---|
| TG-01 | The recorded page was deleted: gone, `deleted`; no row is written | G-01, G-03 |
| TG-02 | The recorded page is in the trash or a draft: gone, `unpublished` | G-03 |
| TG-03 | The recorded page was deleted and another published page has its address: present | G-03 |
| TG-04 | No recorded object, the address resolves to a published page now: present, no request | G-03 |
| TG-05 | No recorded object, the address resolves to nothing, HEAD and GET say 404, the control says 200: gone, `not_found` | G-04, G-05 |
| TG-06 | HEAD says 404 and GET says 200: not gone | G-04 |
| TG-07 | The control does not answer 200: nothing else is asked, and an earlier `not_found` verdict stays with its first-seen time | G-05 |
| TG-08 | A 500 or no connection for an address: the verdict it had stays, whether that was "gone" or nothing | G-04 |
| TG-09 | Three unsettled addresses and a budget of two: two are asked, and the next check starts with the third | G-04 |
| TG-10 | The first-seen time survives a second check; a page that is back leaves the list | G-07 |
| TG-11 | `AIVIS_URL_GONE` is recorded for a new entry and not again on the next check | G-07 |
| TG-12 | The rows checked: the bound business only, without rows Aivis-OS dropped, with rows disabled here | G-02 |
| TG-13 | No bound business: nothing is checked and the list is emptied | G-02 |
| TG-14 | A trashed page whose address now ends in `__trashed` is not reported as moved | G-08 |
| TG-15 | The Pages query: the gone view selects the listed keys; *Needs attention* excludes them; with an empty list neither clause appears | G-09 |
| TG-16 | The status document: `delivery.gone` longest gone first and cut at 200, `goneCount`, `goneCheckedAt`; per page `goneReason` and `goneSince` | G-10 |
| TG-17 | Storing a document for an address that resolves to nothing keeps the recorded object; one that resolves to another object records that one | G-11 |
| TG-18 | An address on another host is never requested, as a question or as the control; its recorded object still speaks for it, and a verdict it had stays | G-04, G-03 |

---

## §12 · Extension contract

```php
apply_filters( 'aivis_connector_current_url', $url, $query_context );
apply_filters( 'aivis_connector_allowed_hosts', $hosts );
apply_filters( 'aivis_connector_manage_capability', 'manage_options' );
apply_filters( 'aivis_connector_sync_interval', $seconds );
apply_filters( 'aivis_connector_site_languages', $languages, $provider ); // §07a
apply_filters( 'aivis_connector_url_language', $code, $url );             // §07a

do_action( 'aivis_connector_artifact_changed', $url, $old_hash, $new_hash );
do_action( 'aivis_connector_purge_urls', $urls, $context );
do_action( 'aivis_connector_sync_completed', $summary );
do_action( 'aivis_connector_sync_failed', $error_code );
```

Plus `clean_post_cache()` for object caches, and `uninstall.php` via `register_uninstall_hook()`.

---

## §13 · Security, privacy and analytics

**Token custody.** `AIVIS_API_TOKEN` in `wp-config.php` or the environment is the **documented
default**, not a fallback — it keeps the token out of the database, and therefore out of backups,
staging clones and migrations. The database option exists for installs that cannot edit
`wp-config.php`, and the settings screen says which is in use.

**What the token can reach.** Stated plainly in the admin UI from `/me`: a **business-bound**
token reads one business and nothing else — the right kind for a customer-managed site; an
**account-wide** token reads every business on the account and belongs only on sites the account
holder controls (§00). The Settings screen shows which kind is connected and, for an account-wide
one, asks for a bound token instead.

**AN-01 — crawler analytics are permanently excluded from WordPress.** Not deferred. PHP sees only
cache-*miss* traffic while AI crawlers hit cached popular pages, so the sample is systematically
biased; a JS beacon cannot fix it, since AI crawlers do not execute JavaScript. Selling a Monitoring
subscription on skewed counts would contradict the product's own evidence positioning. There are no
analytics settings, warnings or partial modules in the WordPress admin, and WP-I9 is permanent.

Crawler measurement belongs at the edge — see §14.

---

## §14 · Composition with the edge connector

For a WordPress site behind Cloudflare, the two connectors compose: **delivery at the origin,
measurement at the edge.**

The worker runs with `INJECT=off` (edge A-07) as a pure measurement tap — no HTMLRewriter pass, no
mutation of any response. The plugin's block rides inside cached HTML at zero added edge latency,
and the worker records `injected:"origin"`.

**The shared marker contract**, which no document previously stated:

- The plugin emits `data-aivis="1"` on its `<script type="application/ld+json">`.
- The worker detects `script[data-aivis]` — **attribute presence**, not a specific value — for
  idempotency. Presence is what matters; the plugin must never drop the attribute.
- This also means a mis-configured `INJECT=on` in front of an active plugin degrades to a single
  block rather than two.

WordPress-only sites get no traffic analytics, by design (§13). Monitoring-SKU evidence for them
comes from platform-side forensic and citation runs.

---

## §15 · Acceptance criteria

Demonstrated on staging against the designated Aivis-OS environment.

| ID | Criterion |
|---|---|
| AC-01 | A valid token connects via `/me`; an invalid token is rejected without exposure |
| AC-02 | The admin selects a matching business and completes a paginated full sync |
| AC-03 | Every distinct URL that is ready in Aivis-OS has a valid active local artifact or an explicit per-URL error |
| AC-04 | Enabling injection changes no WordPress content records and creates no revisions |
| AC-05 | A matched public page contains exactly one safe `data-aivis="1"` script in `<head>` |
| AC-06 | A page without a ready artifact is unchanged |
| AC-07 | Existing JSON-LD from other sources is neither inspected nor changed |
| AC-08 | Public requests make no Aivis-OS call and survive a complete Aivis-OS outage |
| AC-09 | Script-breakout payloads cannot create executable markup |
| AC-10 | Refresh failure preserves and serves last-known-good |
| AC-11 | Changed artifacts invalidate affected caches without republishing content |
| AC-12 | Unsupported cache infrastructure is reported as manual-purge-required, never as live |
| AC-13 | Identical markup for a browser, Googlebot, GPTBot and arbitrary user agents |
| AC-14 | Disabling injection or deactivating the plugin purges affected pages through the adapter and restores pre-connector output; an unsupported cache is reported as manual-purge-required |
| AC-15 | No token, telemetry, IP or raw UA appears in public output or diagnostics |
| AC-16 | The release ZIP is reproducibly built, checksummed, installable, matrix-green |
| **AC-17** | **Withdrawal deactivates on the next authoritative inventory pass with a cache purge, and does not resurrect from last-known-good during a subsequent outage** |
| **AC-18** | **A 404 meaning "JSON-LD not generated yet" never deactivates a live artifact** |
| **AC-19** | **An artifact whose `businessId` differs from the selected business is rejected and never stored** |
| **AC-20** | **A business whose `baseUrl` host differs from the site's host cannot be bound; two businesses sharing this site's domain force an explicit choice** |
| **AC-21** | **A page carrying foreign JSON-LD is flagged with its source and `@type`s after one scan; the connector's own block is never counted** |
| **AC-22** | **The connector registers no filter and alters no other plugin's output; every flagged source shows guidance on where to switch it off** |
| **AC-23** | **Overriding silences the warning for exactly the current conflict set and re-arms it when the set changes** |
| **AC-24** | **Only chains assigned to a language are walked; nothing syncs while no chain is assigned, and the reason is recorded** |
| **AC-25** | **An artifact whose `chainId` is not assigned to the page's WordPress language is rejected and never stored; inventory targets are fetched by `urlId`** |
| **AC-26** | **A site language with no chain is flagged critical in Site Health and red on Settings and Status; unassigning a chain deactivates its rows and purges their caches at once** |
| **AC-27** | **The connector issues no request to Aivis-OS other than GET; the status document is served only with the site-issued key from the Authorization header, and never contains the API token** |
| **AC-28** | **The script element carries `data-aivis-hash` equal to the SHA-256 of its exact content, next to the `data-aivis="1"` marker** |
| **AC-29** | **A page whose object's address changed since sync is listed as moved on Status, in Site Health and in the status document, with its first-seen time; no row is changed and nothing is served at the new address** |
| **AC-30** | **Contract 1.9.0 (2026-09-09).** A `410 withdrawn` deactivates the page at once and purges, and the page returns after a republish; `404 url_not_found` and `404 jsonld_not_generated` are told apart by code with the 1.0.0 messages as fallback; an unknown code is handled by its status alone |
| **AC-31** | **A `426 client_too_old` stops syncing, keeps every page serving last-known-good, and is shown on Status, in Site Health and as an admin notice with the minimum version; a raised minimum announced in `/changelog` is warned about with its date; the comparison survives a plugin update** |
| **AC-32** | **The connection test names the host it contacted and the reason it failed, saves the page before testing, and the settings screen is a single form; a business-bound token is shown as bound to its business, an account-wide one with the account warning** |
| **AC-33** | **Pipeline choice (§06a).** Switching pipelines takes no block down; with v2 selected every published page is asked on every run and an unpublish acts before any document is fetched |
| **AC-34** | **A page disabled here stays disabled until *Restore*: no sync in either pipeline, no refresh and no on-demand lookup delivers it again, and the clean-up keeps its row (R-04)** |
| **AC-35** | **A bulk action on the Pages screen, submitted as a browser submits the form, is carried out and returns to the view it came from** |
| **AC-36** | **A page deleted or unpublished on the site is listed as *No longer on this site* after one check, with its reason and first-seen time, on Pages, on Status and in the status document; no row is changed by it, it is not under *Needs attention*, and it is not reported as moved (§11b)** |
| **AC-37** | **An address the site cannot attribute to an object is reported as gone only when the site itself answers 404 or 410 for it twice, in a check in which a known page answered 200; a site that answers "not found" for everything reports nothing, and no request goes to another host (G-04, G-05)** |
| **AC-38** | **A single-page refresh stores a new document on a real database: every value the connector writes fits its column (#84)** |

AC-17 is rewritten from rev 1, where it required immediate deactivation on any fetch-404 — which the
API cannot support. AC-18 and AC-19 are new, and both guard failure modes that would otherwise be
silent.

---

## §16 · Testing

- **Unit:** URL normalization tables (outbound vs local), the zero-trust pipeline, the injection
  gates, retraction branch selection, language detection per provider and the chain-assignment
  rules (§07a).
- **Contract, against the mock server** (§17 M1): every status code in §04, malformed payloads,
  oversized bodies, script-breakout corpus, depth-33 nesting, wrong-business and wrong-host
  envelopes, pagination past 200 items, and the retraction scenario `ready:true` → `ready:false` →
  absent. Asserts responses against the vendored `openapi.json`.
- **Nightly, against the dev instance:** the same contract tests. Divergence fails loudly — this is
  the drift alarm whose absence let the previous specification go four weeks unverified against an
  API that had meanwhile shipped.
- **Named test cases per feature:** `tests/php/PipelineTest.php` (TC-01 to TC-17, §06a),
  `tests/php/DisableHereTest.php` (R-04 and the Pages form), `tests/php/GonePagesTest.php` (TG-01 to
  TG-18, §11b).
- **The test database refuses what a real one refuses.** The `$wpdb` stand-in reads the column
  lengths from `src/Storage/Schema.php` and fails a write whose string does not fit its `char` or
  `varchar` column, as `$wpdb` does. A stand-in that accepts everything hid #84 from three tests
  that exercised the failing path.
- **Every invariant in §02 and every criterion in §15 maps to a named test.** Mapping table in
  `tests/INVARIANTS.md`.

---

## §17 · Milestones

| M | Content |
|---|---|
| **M0** | Contract lock: this document, [API-REQUIREMENTS.md](API-REQUIREMENTS.md), the process board, production hostname, repo creation |
| **M1** | Skeleton, storage, hardened API client, and the **mock Aivis-OS server** generated from the vendored `openapi.json` with a refresh script |
| **M2** | Inventory and synchronisation: business binding, cursor traversal, authoritative-run logic, last-known-good writes, retirement and retraction (§06), the GC job |
| **M3** | Delivery: URL resolver (§07), `wp_head` injector, all gates, zero-trust pipeline, fail-open and parity tests, the enforced performance budget |
| **M4** | Cache publication: adapter interface, launch adapters, manual fallback, live verification, status dashboard, Site Health, runbooks |
| **M5** | Hardening and OSS readiness: matrix WP 6.5/6.9/7.1 × PHP 8.1/8.3/8.5, threat model, privacy and external-service disclosure, CI gates, reproducible release |
| **M6** | Pilot and 1.0.0: staging smoke, pilot on a site controlled by Aivis-OS with a real page cache, failure drills including retraction and rollback, tagged release |

---

## §18 · Repository layout

```
aivis-os.php                  bootstrap + plugin headers (incl. Update URI)
src/{Admin,Api,Cache,Delivery,Domain,Security,Storage,Sync}/
assets/  languages/
docs/{SPECIFICATION,API-REQUIREMENTS,ARCHITECTURE,CACHE-INTEGRATIONS,PRIVACY,RUNBOOK,THREAT-MODEL}.md
tests/{Unit,Integration,EndToEnd}/  tests/fixtures/openapi-v1.json  tests/INVARIANTS.md
.github/{ISSUE_TEMPLATE,workflows,dependabot.yml}
composer.json  phpcs.xml.dist  phpunit.xml.dist
readme.txt  uninstall.php  CONTRIBUTING.md  SECURITY.md  CHANGELOG.md  LICENSE
```

---

## §19 · Deployment, versioning and updates

**Distribution.** GitHub Releases only for v1 (Q-07). Each tagged release
carries `aivis-os.zip`, built reproducibly (fixed mtimes from the commit,
sorted entries, `.distignore`) and a `SHA-256SUMS` file. The release workflow
builds the ZIP twice and fails if the bytes differ (AC-16).

**Install.** Operator-run in v1: ZIP upload, or
`wp plugin install <release asset url> --activate`. Full steps in
[INSTALL.md](INSTALL.md); operational drills in [RUNBOOK.md](RUNBOOK.md).

**Versioning.** The `Version:` header in `aivis-os.php` is the single source of
truth — it is the only version WordPress reads. `AIVIS_OS_VERSION`,
`readme.txt` *Stable tag*, the top `CHANGELOG.md` heading and the git tag must
all equal it; `scripts/version-check.mjs` enforces this in CI and in the
release job. Semver. The API contract version (v1.0.0) is tracked separately —
the plugin at 1.2.0 may still speak API v1.

**Four things are versioned, by two owners.** The Public API (`/api/public/v1`,
Aivis-OS); the plugin (semver, us); the local schema (`aivis_os_schema_version`,
forward-only within a major) and the status document Aivis-OS fetches
(`schema: 1`, §11a) — both us; and artifacts, which have no revision concept on
the Aivis-OS side and are reconciled by content hash. **What the connector assumes
about the API:** v1 is pinned in the path; fields it does not know are ignored;
the eight envelope fields are strict (ZT-02); a response that stops validating
holds last-known-good (`AIVIS_SCHEMA_INVALID`); the nightly drift job against
the live `openapi.json` catches additive changes early. **Runtime version
handling (API-11, since 2026-09-09):** every response's `X-Aivis-Api-Version`
and `X-Aivis-Min-Client` are remembered (`aivis_os_api_info`); a `426
client_too_old` stops syncing and is shown on Status, in Site Health
("Aivis-OS: API contract") and as an admin notice; the connection test reads
`/changelog` and warns ahead of a raised minimum (`nextMinClient`, with its
date). The Status screen and the status document (§11a) name the contract
version the instance speaks.

**Updates.** WordPress only auto-updates plugins from wordpress.org, so the
plugin declares `Update URI: https://github.com/epoint-digital/aivis-wordpress-connector`.
That header does two things:

1. **Security.** WordPress matches installed plugins to the directory by folder
   slug. Without the header, anyone who registered `aivis-os` on wordpress.org
   could push their code to every site running this plugin. With it, WordPress
   never consults the directory for this plugin.
2. **Mechanism.** WordPress fires `update_plugins_github.com`, which
   `src/Update/GitHubReleases.php` answers from the releases API: if the latest
   tag is newer than the installed version, it offers the `aivis-os.zip` asset.
   A release without that asset is not an update. Results are cached 12 h.

**Rollback.** Install the previous release ZIP over the current one; the schema
is forward-only within a major version and data is kept.

**Switching off.** Turning injection off (or on) purges the affected pages through the cache
adapter, and plugin deactivation purges everything and clears the lock — with the adapter's honest
result recorded, so a manual cache is reported as needing a manual purge rather than assumed
clean (AC-14).

---

## Appendix · Release decisions

| ID | Decision | Resolution |
|---|---|---|
| Q-01 | API base URL | **Resolved (2026-09-08)**: two instances — **Production** (the shipped default; not in service as of 2026-09-08) and **Test** — selectable under Settings → Connection as a closed two-value switch (`Options::ENVIRONMENTS`), never a free URL. Switching unbinds the business, stops serving everything synced from the other instance and purges. `AIVIS_API_BASE_URL` still overrides for custom hosts |
| Q-02 | API token scope | **Resolved (2026-09-09)**: business-bound tokens exist (API-1). Customer-managed installs use a bound token; an account-wide token stays limited to installs controlled by Aivis-OS (§00, §13) |
| Q-03 | Bundled cache adapters | **Open** — chosen from actual pilot infrastructure; core stays provider-neutral, manual purge always supported |
| Q-04 | Default freshness | **Resolved**: 15-minute polling default; 5 minutes for retraction-sensitive managed sites with reliable system cron |
| Q-05 | Minimum platforms | **Resolved**: WordPress 6.5–7.1, PHP 8.1–8.5 |
| Q-06 | Multisite | **Open** — per-site only if fully test-covered; otherwise block network activation in 1.0 |
| Q-07 | Distribution beyond GitHub | **Resolved for v1** (§19): GitHub Releases only. WordPress.org is no longer blocked by API-1 (bound tokens exist); it stays a later decision |
| Q-08 | Public repo coordinates | **Open** — `aivis-wordpress-connector` under the org chosen in the shared edge decision |
| Q-09 | Multilingual sites | **Resolved (2026-09-06)**: one chain per language, assigned by the admin (§07a). Separate domains per language are separate businesses and separate sites. Chain-level language shipped as API-10 (2026-09-08); a chain Aivis-OS reports as mixed waits for the admin |
| Q-10 | Direction of connector status | **Resolved (2026-09-06)**: pull. Stored in the plugin, fetched by Aivis-OS with a site-issued key (§11a). Nothing is pushed |
| Q-11 | Plugin scope | **Resolved (2026-09-07)**: delivery only (WP-I12). Facts and mechanics in the plugin; judgments, histories and policies in Aivis-OS. Interim logic listed in §00 with its removal trigger |
