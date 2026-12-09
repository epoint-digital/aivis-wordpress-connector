# What plugin 1.2.0 changes — brief for the other connectors

For whoever maintains another Aivis-OS connector, today the Drupal module `aivis_os`. It says what
changed in the WordPress plugin between 1.1.0 and 1.2.0, which of it is WordPress only, and what
the other connector should take over so that both behave the same.

The source of truth is [SPECIFICATION.md](SPECIFICATION.md) (1.3.0). This brief repeats the rules
in portable words and adds what a port needs: the mapping, the exact field names and the test
cases. Issues: [#82](https://github.com/epoint-digital/aivis-wordpress-connector/issues/82)
(the bug), [#83](https://github.com/epoint-digital/aivis-wordpress-connector/issues/83) (the
new check) and [#84](https://github.com/epoint-digital/aivis-wordpress-connector/issues/84) (a
second bug, found while testing the check on a real database).

## 1 · The changes at a glance

| # | Change | Take over? | Specification |
|---|---|---|---|
| 1 | The bulk-action form on the Pages screen carried two security tokens under one field name; every bulk action failed | No. WordPress only (`WP_List_Table`). Check once that bulk actions on your Pages screen work when a browser submits the form | §11, "The Pages form and its nonce" |
| 2 | *Disable here* is a lasting decision | **Yes** | §06, R-04 |
| 3 | Disabling or restoring one page purges that page from the cache, as the bulk action does | Check | §06, R-04 |
| 4 | Pages that no longer exist on the site are found and reported | **Yes** | §11b, G-01 to G-11 |
| 5 | A page that is gone is not reported as moved | Check | §11b, G-08 |
| 6 | A row keeps the last object its address resolved to | **Yes** | §11b, G-11 |
| 7 | New fields in the status document | **Yes, with the same names** | §11a, G-10 |
| 8 | A single-page refresh could not store a document: its run id was longer than the column it is written to | Check. WordPress only as a bug, general as a lesson: run the refresh path once against a real database, and make the test database refuse what the real one refuses | §06 step 6, §16 |

Nothing changes in the Public API. The connector sends no new request to Aivis-OS. The status
document's `schema` stays 1.

## 2 · *Disable here* is a lasting decision (R-04)

**The bug.** A page an administrator disabled was stored like a page Aivis-OS had dropped: a
retired row. The sync fetches every retired row whose page Aivis-OS lists with a document again,
so the next full walk delivered the disabled page again. The daily clean-up would have deleted
the row after 30 days, and with it the decision. The Drupal module has the same behaviour as of
its commit `aff34a7`: its specification says of *Stop serving* that "a later sync that serves the
URL brings it back".

**The rule.** A row disabled by an administrator carries `AIVIS_ADMIN_DISABLED` and is retired.
Until *Restore*:

| ID | Behaviour |
|---|---|
| D-1 | The sync does not fetch it. With the standard pipeline it is not a target although the inventory says `ready`; with the Universal Pipeline it is not asked although every published page is asked |
| D-2 | An answer that arrives for it anyway changes nothing: nothing is stored and its reason is not overwritten |
| D-3 | *Refresh now*, a bulk refresh and an on-demand lookup do not ask Aivis-OS about it, and the interface says so ("This page is disabled on this site, so nothing was asked or changed. Restore it first.") |
| D-4 | The clean-up that deletes retired rows after 30 days keeps it |
| D-5 | *Restore* brings it back: active, no retirement, no reason; the next sync treats it like any row |
| D-6 | Disabling and restoring purge the page from the cache, for one page and in bulk |

A row retired because Aivis-OS no longer lists the page (R-02) still comes back by itself when
Aivis-OS lists the page again. Only the administrator's decision is lasting.

**Test cases** (`tests/php/DisableHereTest.php`; the first four are about the WordPress form):

- the sync does not fetch a page an administrator disabled;
- the Universal Pipeline does not ask for a disabled page either;
- *Refresh now* on a disabled page changes nothing;
- the clean-up never forgets a disable;
- *Restore* is what brings a disabled page back;
- disabling one page purges it.

## 3 · Pages that no longer exist on the site (§11b)

**The problem.** Aivis-OS lists the addresses it crawled. A page deleted or unpublished on the
website stays listed, and its row stays in the connector, often under *Needs attention*, where
nobody can do anything about it. Only the site knows that the page is gone.

**The principle.** The connector establishes the fact, shows it and makes it readable for
Aivis-OS. It does not retire, delete or deactivate anything because of it (G-01). What to do with
the address is Aivis-OS's decision.

**Three reasons**, each naming its evidence:

| Reason | Meaning | Evidence |
|---|---|---|
| `deleted` | The object recorded for the address no longer exists | The site's own data |
| `unpublished` | The recorded object exists and is not public | The site's own data |
| `not_found` | The site cannot attribute the address to an object, and it answers 404 or 410 for it | The site's own answer over loopback |

**The rules in short** (full text in §11b):

| ID | Rule |
|---|---|
| G-01 | Reported, never acted on |
| G-02 | Every row of the bound business that Aivis-OS still lists is checked, including rows disabled here; at most 2,000 per check |
| G-03 | Object evidence first. Recorded object exists and is public: present. Otherwise resolve the address again: a public object now means present. Otherwise gone, `deleted` or `unpublished` |
| G-04 | For addresses with no recorded object that resolve to nothing: ask the site over loopback, at most 20 per check in rotation, 20 seconds in all. HEAD with at most two redirects; a 404 or 410 is confirmed with GET; both must agree. 2xx means present. Anything else is not evidence and the earlier verdict stays. The site asks only itself: an address on another host is never requested |
| G-05 | Answers count only when a page known to be published answered 200 in the same check (else the home page). When that control fails, nothing is asked and earlier verdicts stay; what the control answered is kept for whoever has to find out why |
| G-06 | Daily, before the moved check; after a manual sync with five addresses; on demand from the command line. Never on a public request |
| G-07 | The first-seen time is kept; a page that is back leaves the list in the same check; `AIVIS_URL_GONE` is recorded once for new entries |
| G-08 | Gone is not moved |
| G-09 | Own view on Pages (*No longer on this site*), reason and time on the row in every view, a box on Status. *Needs attention* leaves gone pages out. No warning in the site's health report: nothing on the site needs doing |
| G-10 | In the status document, see section 4 |
| G-11 | When a document is stored and the address resolves to no object, the row keeps the object it had |

**Mapping.** The left column is the rule's term. The Drupal column is a suggestion from reading
the module's specification at `aff34a7`; the module's maintainer decides.

| Term | WordPress | Drupal (suggested) |
|---|---|---|
| Recorded object | `object_type`, `object_id` on the row | The entity reference `ObjectResolver` stores: entity type, id, translation; or `front`, `view`, `route` |
| Exists and is public | Post with `is_post_publicly_viewable()`; term exists; post type still has an archive | Entity loads, has that translation, and an anonymous visitor may view it. `front` is always present; a view display that exists and is enabled; a route that exists |
| Resolve the address again | `url_to_postid()`, post-type archives, terms | The router on a synthetic request, as `ObjectResolver` does on every serve |
| Ask the site | `wp_safe_remote_head()`, `wp_safe_remote_get()`, 5 s | The loopback client `Sync\MovedPages` already uses for redirects |
| Where the list lives | `aivis_os_sync_state['gone']`, by `url_key`: `url`, `reason`, `since`, `http` | State, next to the moved list; cleared on unbind |
| Trigger besides the daily run | *Sync now* | *Sync now* batch; entity delete and unpublish hooks would make it immediate, as `path_alias` hooks do for moved pages |
| Command | `wp aivis gone [--check]` | A Drush command of the same meaning |

**What a port must not do:** stop fetching, retire or delete a row because its page is gone;
report a whole site as gone when the control request fails; count a 3xx, a 5xx or a timeout as
"gone"; send a request to a host that is not the site's own because Aivis-OS lists an address
there.

**Seen on a real site while testing.** An address with a language prefix the site does not have
(`/en/` on a one-language site) is `not_found`, correctly. An address WordPress redirects to a
similarly named page ends in 200 and is not gone. The home page usually has no recorded object and
is asked on every check; it answers 200. Two processes running the check at the same moment (the
scheduled job and a command) can overwrite each other's list; the next check repairs it.

## 4 · Status document: the new fields

Both connectors must use the same names, because one reader on the Aivis-OS side serves both.

Main document, inside `delivery`:

```json
{
  "delivery": {
    "moved": [],
    "movedCheckedAt": "2026-12-09T03:10:00+00:00",
    "gone": [
      { "url": "https://example.com/press-release", "reason": "deleted", "since": "2026-12-01T03:10:00+00:00" },
      { "url": "https://example.com/old-campaign/", "reason": "not_found", "since": "2026-12-08T03:10:00+00:00" }
    ],
    "goneCount": 2,
    "goneCheckedAt": "2026-12-09T03:10:00+00:00"
  }
}
```

| Field | Type | Meaning |
|---|---|---|
| `delivery.gone` | array, at most 200 | `url` as Aivis-OS has it, `reason` (`deleted`, `unpublished`, `not_found`; a reader must accept values it does not know), `since` (ISO 8601, when the check first found it gone). Longest gone first |
| `delivery.goneCount` | integer | All gone pages, also beyond the 200 |
| `delivery.goneCheckedAt` | ISO 8601 or null | When the check last ran. Null: it never ran, and an empty list says nothing |

Per-page route (`/status/urls`), on every item:

| Field | Type | Meaning |
|---|---|---|
| `goneReason` | string or null | As above; null for a page that is there |
| `goneSince` | ISO 8601 or null | As above |

A row disabled here that is also gone has `state: "retired"`, `errorCode: "AIVIS_ADMIN_DISABLED"`
and the two gone fields.

## 5 · Codes

| Code | Change |
|---|---|
| `AIVIS_URL_GONE` | New. A diagnostic entry, written once when a check finds new gone pages. Never a row's reason |
| `AIVIS_ADMIN_DISABLED` | Unchanged name, sharper meaning: the only reason that makes a retired row lasting (section 2) |

## 6 · Test cases to mirror

The specification lists them with their rules: TG-01 to TG-18 in §11b. The ones a port is most
likely to get wrong:

- TG-03: the recorded page was deleted and another published page has its address. Present.
- TG-06: HEAD says 404 and GET says 200. Not gone.
- TG-07: the control does not answer 200. Nothing is asked, earlier verdicts stay.
- TG-08: a 500 or no connection. The verdict the address had stays.
- TG-13: no bound business. Nothing is checked and the list is emptied.
- TG-14: a page that is gone is not reported as moved.
- TG-18: an address on another host is never requested, and keeps the verdict it had.

## 7 · On the Aivis-OS side

Aivis-OS reads the main status document and keeps only the fields its reader knows
(`lib/connector-status/schema.ts` in the platform repository). Until that reader learns
`delivery.gone`, the new fields are dropped on arrival and Aivis-OS shows nothing about gone
pages. Teaching it is a change to the platform's reader, not to the Public API, so it is not
filed as an API requirement. Whether Aivis-OS then drops such an address, crawls it again or only
shows it is its decision.
