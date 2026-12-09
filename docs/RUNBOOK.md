# Runbook

Operational drills for Aivis-OS. Each one names the symptom, what the plugin
does on its own, what you check, and what you do. Run every drill on the pilot
site before 1.0.0 (M6).

Quick tools: `wp aivis status`, `wp aivis verify`, `wp aivis sync --all`,
`wp aivis refresh <url>`, and the diagnostics buffer on the Status screen
(stable codes, last 100 entries).

---

## Aivis-OS API outage

**Symptom.** Diagnostics fill with `AIVIS_HTTP_TIMEOUT` / `AIVIS_HTTP_ERROR`;
the Status screen shows the outage notice.

**Plugin behaviour.** Every page keeps serving its last known good artifact.
Nothing is deactivated, suspended or retired while the API is unreachable — a
404 without confirmed reachability is a hold, not a suspend. Syncs retry on the
next tick.

**Check.** `curl -sI https://<aivis-host>/api/public/v1/openapi.json`.

**Do.** Nothing on the WordPress side. When the API returns, the next sync
reconciles. If the outage exceeds a day, expect the first full run to take
several ticks.

## Invalid or revoked token

**Symptom.** `AIVIS_AUTH_401` in diagnostics; Settings shows *Token rejected by
the … environment* with the code Aivis-OS sent (`invalid_token`); Site Health flags it. If the
chip says *Could not reach the … environment* instead, the problem is the environment or
the network, not the token.

**Plugin behaviour.** Syncing stops. Pages keep serving last known good.

**Do.** Create a new token in Aivis-OS, update `AIVIS_API_TOKEN` in `wp-config.php`
(or Settings), *Save & test connection*, then `wp aivis sync --all`. Revoke the old
token in Aivis-OS afterwards, not before.

## Plugin update required (426)

**Symptom.** `AIVIS_CLIENT_TOO_OLD` in diagnostics; a red *Update Aivis-OS*
notice; Status shows *update required* next to the API row; Site Health
"Aivis-OS: API contract" is critical. `wp aivis connection test` says so too.

**Plugin behaviour.** Aivis-OS answers `426 client_too_old` to every request
from a connector below its minimum client version. Syncing stops; pages keep
serving last known good. Aivis-OS announces a raised minimum in `/changelog`
ahead of time (`nextMinClient`), which the connector shows as an amber notice
with the date after each connection test.

**Do.** Update the plugin (GitHub Releases), then `wp aivis connection test`
and `wp aivis sync --all`. The comparison uses the version the instance
announced, so the flag clears on its own after the update.

## Page unpublished in Aivis-OS (410 withdrawn)

**Symptom.** `AIVIS_RETRACTED` with "unpublished in Aivis-OS" in diagnostics;
the page is *inactive* on the Pages screen; its cache was purged.

**Plugin behaviour.** An unpublish is explicit: the artifact endpoints answer
`410 withdrawn` and the inventory row carries `suppressedAt` with
`ready:false`. The connector deactivates the page at once — no confirmation
round — and keeps the row. The change feed carries the unpublish, so it takes
effect within one sync interval plus the cache purge; a "Refresh this URL now"
sees the 410 immediately.

**Do.** Nothing. When the page is republished in Aivis-OS its row is `ready`
again, the next sync fetches the artifact and the page serves again.

## Malformed artifact from Aivis-OS

**Symptom.** `AIVIS_SCHEMA_INVALID` against a URL; the page shows *Holding last
good* with "Last response failed validation".

**Plugin behaviour.** The response is rejected before storage; the previous
artifact keeps serving (ZT-06). Nothing reaches the page.

**Do.** `wp aivis refresh <url>` to see the current error. Report the URL to
Aivis-OS with the code. No local action makes an invalid artifact valid.

## Artifact bound to the wrong business

**Symptom.** `AIVIS_SCOPE_MISMATCH` against a URL.

**Plugin behaviour.** Rejected, never stored. This is the check that stops a
second business sharing the same domain from cross-serving.

**Do.** Confirm the bound business on Settings is the live one. If the account
has a rebuild business for this domain, that is the usual cause.

## Delayed or dead cron

**Symptom.** Site Health: *syncs are overdue*; Status: last complete sync
well beyond the interval.

**Plugin behaviour.** Nothing changes until a tick runs. Pages keep serving.

**Do.** Set up the system cron in INSTALL.md. Meanwhile `wp aivis sync --all`.

## Failed or unconfirmed purge

**Symptom.** Purge chip shows *Purge failed* or *Manual purge required*;
`wp aivis verify` reports *stale-on-page* or *marker-missing*.

**Plugin behaviour.** Local data is current; the served page may not be. The
plugin will not call the page live.

**Do.** Purge the affected pages in your cache plugin (or all pages, once).
Re-run `wp aivis verify`. If this recurs, switch the cache adapter under
Settings or file a bug with the adapter name.

## Retraction (a page unpublished in Aivis-OS)

**Symptom.** Status shows one or more **Suspended** rows and the withdrawal
notice; `AIVIS_RETRACTED` in diagnostics.

**Plugin behaviour.** On the first lookup returning `404 url_not_found` with
confirmed reachability, injection is suspended and the page purged
immediately. The row is kept until the next complete, authoritative
sync confirms the URL is absent from inventory — then it is retired and kept
30 more days for rollback. If the URL reappears in inventory, the suspicion is
cleared and the page serves again.

**Check.** `curl -s "https://<aivis-host>/api/public/v1/jsonld?url=<url>" -H "Authorization: Bearer …"`
should return `error.code: url_not_found`. If it returns `jsonld_not_generated`,
the plugin is correctly *holding* instead — the page is being regenerated, not
deleted; if it returns `410 withdrawn`, the page was unpublished (see above).
Deleted rows leave no trace in the change feed, so a deletion is only noticed
by a full inventory walk (every 6 hours, or `wp aivis sync --full`).

**Do.** Usually nothing. To force immediate confirmation: `wp aivis sync --all`.
Worst-case latency is the sync interval plus the cache purge; the Status
screen shows the figure.

## A language has no chain (or a chain has no language)

**Symptom.** Site Health: "Aivis-OS: *Language* has no chain" (critical); Status shows the
language in red; pages in that language carry no Aivis-OS block. Or: a sync reports *no chain
assigned to a language*, or Status marks a chain "not assigned — not synced".

**Cause.** Aivis-OS has one chain per language. The connector only syncs chains an administrator
has assigned to a WordPress language; assignment is automatic only when there is nothing to
decide (one site language, or a chain whose reported language matches exactly one site
language).

**Fix.** Settings → Languages & chains: pick the language for each chain, save. Or
`wp aivis languages assign <chain> <lang>`. If the language genuinely has no chain, create one
in Aivis-OS and sync. If Aivis-OS reports a chain's pages in a *different* language than assigned
(`AIVIS_LANGUAGE_MISMATCH`), check which side is wrong before changing anything — the
assignment is kept either way.

**Unassigning** a chain deactivates its rows and purges their caches immediately; the rows
retire after two authoritative syncs and are deleted 30 days later, unless re-assigned first.

## Rollback of a plugin release

**Symptom.** A new release misbehaves.

**Do.** Upload the previous `aivis-os.zip` over it (Plugins → Add New → Upload →
Replace). The table schema is forward-only within a major version; data is
kept. Then `wp aivis verify`.

## Rollback of a wrongly retired page

**Symptom.** A page was retired that should be live.

**Do.** Within 30 days: Status → the row → *Restore*, then
`wp aivis refresh <url>`. After 30 days the row is gone; the next sync will
re-create it if Aivis-OS still serves the URL.

## Suspected token leak

**Do, in order.** Revoke the token in Aivis-OS. Create a new one. Update
`wp-config.php`. Search the site's database, logs and any backups made since
the suspected leak for the old token prefix. The plugin never writes the token
to any of those, but other software may have.

## Pages moved since Aivis-OS crawled them

**Symptom.** Status → *Moved pages* lists rows; Site Health says N pages moved; the status
document's `delivery.moved` is non-empty.

**Cause.** A slug, parent or permalink structure changed after Aivis-OS crawled the page. The
structured data is keyed to the URL Aivis-OS has. A page that was trashed or deleted has not moved:
see the next section.

**Fix.** Nothing on the WordPress side. Re-crawl the page (or the chain) in Aivis-OS so it learns the
new URL; the old row retires on the following authoritative syncs. If the move was a mistake,
restoring the old address makes the entry disappear on the next daily check.

## Pages that no longer exist on the site

**Symptom.** Status → *No longer on this site* shows a count; Pages has a view of that name; the
status document's `delivery.gone` is non-empty; `wp aivis gone` lists addresses with a reason
(`deleted`, `unpublished`, `not_found`).

**Cause.** Aivis-OS lists an address whose page was deleted or unpublished on the website, or for
which the site answers 404. The plugin reports it and changes nothing (specification §11b).

**Fix.** Nothing on the WordPress side when the page is meant to be gone: remove the address from
its chain in Aivis-OS, and the row retires on the following syncs. When the page is not meant to be
gone, publish it again (or restore it from the trash); the entry disappears at the next check.
`wp aivis gone --check` runs the check now.

**"The site did not answer its own control request."** The check asks the site about an address
only when a page known to be published answers 200 in the same run. When the warning appears the
host blocks loopback requests, or the site answered slowly or with an error; the warning says which
address was asked and what came back. Pages known to be deleted or unpublished are still listed;
only `not_found` needs the loopback.

## Staging database pushed to live

**Symptom.** Live shows the staging business as bound, or "domain mismatch" diagnostics.

**Fix.** Settings → *Disconnect and remove local data*, then connect live to its own business and
sync. Rows are keyed to exact URLs and a business is one domain; nothing from staging is meant to
survive the push.

## Suspected status-key leak

The status key reaches nothing but the read-only status document (page URLs
and their publishing state — never the API token). Still: Settings → Status
for Aivis-OS → *Regenerate* (or `wp aivis status-key regenerate`), then enter the
new key in Aivis-OS. The old key stops working immediately. *Disable* makes the
endpoint answer 404 until a key is issued again.

## Aivis-OS cannot fetch the status

**401** — the key Aivis-OS holds is not this site's current key (regenerated, or a
staging clone with its own key). Copy the key from Settings → Status for Aivis-OS.
**404** — the endpoint is disabled, or the site's REST API is blocked by a
security plugin or the host (`/wp-json/` must be reachable). **Empty
`items`** — nothing synced yet.

## Disconnect a site

Settings → *Disconnect and remove local data*: empties the table, purges every
page, clears the business and token status. The `wp-config.php` constant, if
used, must be removed by hand.
