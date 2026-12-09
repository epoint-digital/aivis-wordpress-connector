# Changelog

All notable changes to this project are recorded here. The format follows
[Keep a Changelog](https://keepachangelog.com/en/1.1.0/); versions follow
[Semantic Versioning](https://semver.org/). The plugin header in `aivis-os.php`
is the single source of truth for the version — CI fails a release if this
file, `readme.txt` and the git tag do not agree with it.

## [Unreleased]

## [1.2.0] - 2026-12-09

### Added
- **Pages that no longer exist on the site are found and reported**
  (specification §11b). Aivis-OS goes on listing a page that was deleted or
  unpublished on the website; only the site knows. A daily check, also run after
  *Sync now*, establishes it from the site's own data (the page was deleted, or is
  no longer published) and, for an address the site cannot attribute to a page,
  from the site's own answer (404 or 410, asked twice, and only when a page known
  to be published answers in the same check).
  - Shown under **Pages → No longer on this site**, with the reason and since
    when on the row, and in a box on the Status screen.
  - Readable for Aivis-OS in the status document: `delivery.gone`,
    `delivery.goneCount`, `delivery.goneCheckedAt`, and per page `goneReason` and
    `goneSince`. Additions only; the document's `schema` stays 1.
  - Nothing is changed because of it. No page is retired, removed or left out of
    the sync; what to do with the address is decided in Aivis-OS.
  - `wp aivis gone [--check]`, `wp aivis pages --state=gone`, and a `gone_pages`
    line in `wp aivis status`.
- `docs/CONNECTOR-BRIEF-1.2.0.md`: what this release changes, in portable words,
  for the maintainers of the other connectors.

### Fixed
- Refreshing a single page (*Refresh now*, a bulk *Refresh*,
  `wp aivis refresh <url>`, the lookup after saving a post) could not store a new
  document and ended with `AIVIS_DB_WRITE`: the id of such a run was longer than
  the database column it is written to, and WordPress refuses such a write. The
  scheduled sync was not affected. (#84)
- Bulk actions on the Pages screen (*Refresh*, *Disable here*, *Restore*) ended in
  WordPress's "The link you followed has expired". The list table prints a
  `_wpnonce` of its own into the form and it replaced the plugin's; the form's
  nonce now has its own field name. The links under a single page always worked.
- A page disabled with *Disable here* was delivered again after the next full
  sync whenever Aivis-OS had a document for it, and the 30-day clean-up would have
  forgotten the disable. A disabled page now stays disabled until *Restore*: it is
  not fetched, not refreshed and not cleaned up (specification R-04).

- A page in the trash was reported as *moved* to its `__trashed` address. A page
  that was deleted or is no longer published has not moved; it is listed as no
  longer on this site.
- *Disable here* and *Restore* under a single page did not purge the page's
  cache; the bulk actions did.

### Changed
- After a bulk action the Pages screen returns to the view it came from.
- *Refresh now* on a disabled page says that nothing was asked, instead of
  "Page re-checked".
- *Needs attention*, on Pages and on Status, leaves out pages that no longer
  exist on the site: nothing on the site needs doing for them.
- A page's row keeps the post, term or archive its address last led to, also
  when a later sync finds nothing at that address.

## [1.1.0] - 2026-11-21

### Added
- **Pipeline choice** (specification §06a). Aivis-OS API contract 1.11.0 serves the
  document of the Universal Pipeline (V2) beside the standard one. *Settings →
  Delivery → JSON-LD pipeline* and `wp aivis pipeline [v1|v2]` choose which one the site
  delivers; the default stays V1.
  - With V2 every sync is a full walk and every published page is asked for its
    own document, because the page list and the change feed report V1 only.
    Unchanged documents cost a 304 (`If-None-Match`).
  - Switching takes nothing down. A page keeps the block it has until the chosen
    pipeline has a document for it; Status counts those pages and they appear
    under *Holding last good*.
  - Unpublishing a page in Aivis-OS removes its block with either pipeline, and
    now before any document is fetched in that run.
  - An instance below contract 1.11.0 is not asked for V2; Site Health says so.
  - The table gains `pipeline` and `source_etag` (schema 4, upgraded in place);
    the status document gains `delivery.pipeline`.
- `docs/API-REQUIREMENTS.md` records API-12: V2 state on the page list and in the
  change feed would remove the need to ask every page.

### Changed
- `wp aivis status` no longer prints the address of the instance (`api_base` shows
  a custom host only).
- The plugin is now called **JSON-LD Delivery for Aivis-OS** (the mark at the end,
  as the wordpress.org directory asks of a plugin its trademark owner does not
  submit), and the word mark is
  written "Aivis-OS" everywhere a person reads it: plugin header, menu, screens,
  notices, Site Health, WP-CLI output, readme and documentation. Technical names
  are unchanged (`aivis-os`, `aivis_os_*`, `wp aivis …`, `data-aivis`, `AIVIS_*`).
- `readme.txt` and `README.md` say what Aivis-OS is, link to aivis-os.com and name
  epoint as Development & Technology Partner in the Aivis-OS Network. `readme.txt`
  gains an *External services* section.
- The two Aivis-OS instances are named by their environment (Production, Test)
  and no longer by address: Settings, Status, notices, Site Health, WP-CLI,
  recorded events and the documentation. The addresses stay in
  `Options::ENVIRONMENTS`; a custom host set with `AIVIS_API_BASE_URL` is still shown.

## [1.0.2] - 2026-10-21

### Fixed
- The Status screen rendered twice (#74): the top-level menu and its "Status"
  submenu share one slug and both carried a render callback, so WordPress
  fired two callables on the same page hook. The submenu now carries none.

## [1.0.1] - 2026-10-19

### Fixed
- The recurring sync was never scheduled on activation (#72): the plugin's
  own cron recurrences were not registered yet in the activation request, so
  WordPress refused the event and only the manual *Sync now* ever synced.
  The scheduler now registers them itself, re-creates a missing event on
  every page load while an interval is set (installs already out there heal
  on their next request), and Site Health reports a missing event as critical.
- *Save & test connection* left the site unbound when exactly one business
  matched its domain (#73): the first Save posts no business because the box
  is empty until the token is verified. A successful test now binds that one
  business at once and requests a sync; two candidates still wait for a choice.
- Release ZIP no longer picks up a local `.phpunit.cache` directory.
- Vendored OpenAPI document and mock at contract 1.10.0 (additive: markdown endpoints, `markdown:read` permission); the nightly drift job is green again. No connector change needed.

## [1.0.0] - 2026-10-16

First release. Piloted on marketos.ro since 2026-09-09 against Aivis-OS API
contract 1.9.0 (#18).

### Added
- Background sync of JSON-LD generated by Aivis-OS into a local table; injection at
  `wp_head` priority 100 with exactly one `data-aivis="1"` script element.
- Zero-trust ingestion: envelope validation, depth and size limits, safe
  re-serialization, and binding to the selected business and this site's host.
- Domain-matched business binding — a business has exactly one domain; the
  plugin auto-binds when one matches, forces a choice when two do, refuses when
  none does.
- Retraction rules that distinguish "URL not found" from "not generated yet":
  suspend on the first, hold last-known-good on the second, retire only after
  two authoritative absences.
- Honest cache status: purges are reported as confirmed, requested or manual;
  a page is never called live without confirmation.
- Settings and Status screens, admin notices, Site Health tests, WP-CLI
  (`connection test`, `sync`, `status`, `verify`, `refresh`).
- Updates served from GitHub Releases via the `Update URI` header; wordpress.org
  is never consulted for this plugin.
- Reproducible release ZIP with `SHA-256SUMS`.
- Aivis-OS as the primary source of structured data: other JSON-LD emitters are
  detected by a loopback scan and flagged red with guidance; the connector never
  alters another plugin. Email to the site admin on change.
- Multilingual sites — one Aivis-OS chain per language (§07a): language detection
  for WPML, Polylang, TranslatePress, Weglot and core; chain → language
  assignment under Settings (automatic when unambiguous); only assigned chains
  sync; inventory targets fetched by `urlId` so the chain is pinned; artifacts
  from a chain not assigned to the page's language are rejected; language
  subdomains allowed; Status, Site Health and `wp aivis languages`.
- `wp aivis bind [--business=<id>]`: headless business binding on the same
  domain rule as Settings, followed by automatic chain → language assignment.
- Agent skill `install-aivis-os` for Claude Code and Codex (identical copies,
  checked in CI): headless WP-CLI install, a wp-admin browser guide with every
  field name, and a report checklist. `AGENTS.md` for repository rules.
- Environment switch under Settings → Connection: Production
  or Test, a closed two-value choice, never a free URL. Switching unbinds the business, stops
  serving everything from the other instance and purges. Shown on Status and
  in the status document; Site Health flags Test; `wp aivis environment`.
- Pages screen: WordPress list table with pagination (Screen Options), sorting,
  URL search, state/language/chain filters, views (Needs attention first when
  non-empty), row actions and bulk refresh/disable/restore. Status is an
  overview only — counts, a Needs-attention list, no page list. `wp aivis pages`.
- Delivery-only principle (WP-I12, Q-11): the plugin holds facts and performs
  delivery; judgments, histories and policies are Aivis-OS's. Taken from Norbert's
  `aivis-os-jsonld` (#65/#66): WP Rocket purge adapter and Cloudflare detection;
  `data-aivis-hash` on the script element so anyone can verify delivery from the
  public page; object references (post / term / archive) stored per row as data
  (schema v3); a daily **moved pages** report on Status, Site Health and in the
  status document; a read-only Aivis-OS box on post and term edit screens.
- Status for Aivis-OS, fetched never pushed (§11a): `published_at`, `verified_at`
  and `verified_hash` per page; read-only REST endpoint
  `/wp-json/aivis-os/v1/status` (+ `/status/urls`, paged) gated by a
  site-issued status key (Settings → Status for Aivis-OS, `wp aivis status-key`);
  `wp aivis status --format=json` prints the same document. The connector
  issues no request to Aivis-OS other than GET.

- Aivis-OS Public API contract 1.9.0 (#20, #54): classification by `error.code`
  with the 1.0.0 messages as fallback; `410 withdrawn` deactivates a page at
  once and `suppressedAt` on inventory rows does the same (R-01b, R-02a);
  `X-Aivis-Api-Version` / `X-Aivis-Min-Client` remembered from every response,
  `426 client_too_old` stops syncing and is shown on Status, in Site Health
  ("Aivis-OS: API contract") and as a notice, `/changelog` read on every
  connection test for the announced minimum and rate limits; business-bound
  tokens shown as such and the customer-managed install restriction lifted
  for them; chain `languageCode` drives automatic assignment (row sampling
  removed; mixed chains wait for the admin); refresh and on-demand lookups go
  through the page's language chains (`?url=`) instead of `/jsonld?url=`;
  inventory rows pinned to the bound business; change-feed walks
  (`?updatedSince=`) between full walks every 6 hours (`wp aivis sync
  --full`); `429` and a low `X-RateLimit-Remaining` make the tick yield. The
  mock API, the contract suite and the vendored OpenAPI document follow 1.9.0.
- `scripts/wp-dev/docker-compose.yml`: a throwaway WordPress for verifying the
  admin screens against the live instances.

### Removed
- Email to the site admin when the set of structured-data conflicts changes.
  Notification policy belongs to Aivis-OS, which fetches the conflicts in the
  status document (WP-I12).

### Fixed
- Settings (#69): the screen rendered six forms nested inside the main form,
  which browsers close at the first one — *Save changes* did nothing and *Test
  connection* checked a token that was never stored, so every attempt read
  "Token invalid or revoked". One form now; every button names its action;
  *Save & test connection* saves, then tests. The connection test names the
  host it contacted and the reason it failed (unreachable host, rejected
  token, update required, account deactivated, rate-limited) and no longer
  calls an unreachable production host a bad token.
- Independent review, 2026-09-07 (#55–#62): atomic sync lock in its own option
  row (INSERT IGNORE claim, compare-and-swap takeover, owner-checked release);
  an empty chain reconciles to zero and a chain that vanishes from Aivis-OS retires
  its rows at once; a page whose language has no chain never accepts another
  language's artifact; a row without an artifact can no longer displace a
  servable duplicate; live verification parses the real script element after
  stripping comments, requires HTTP 200 and verifies TLS; status pagination at
  the 500 cap detects the next page; switching injection off/on and deactivating
  purge through the cache adapter; a first authoritative absence suspends a
  withdrawn page on an idle chain and a sync backlog drains with one-minute
  continuation ticks, with the latency copy corrected accordingly.

### Security
- `Update URI` present from the first commit to prevent a wordpress.org slug
  collision from pushing third-party code to installed sites.
- The API token is never written to HTML, logs, diagnostics or Site Health;
  bearer-shaped strings are redacted from recorded messages.
