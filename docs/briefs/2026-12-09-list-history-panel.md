# Brief: the history of any search, on the list page (LIST-HISTORY)

Owner request, 2026-12-09. Written by Opus. Built by Sonnet, after ALERT-BUILDER-V3 (`docs/briefs/2026-12-09-alert-builder-v3.md`): this brief reuses its charts.

## Goal

Every filtered list shows the history of its search: postings per month and the net median pay („de început – maxim”), from `history.sqlite`. The builder (`/alerte/nou/`) already computes it (`ab_history()`) and draws it (version 3: two charts and a closed table). The list reuses both. Nothing new is computed.

## Decisions (Opus, 2026-12-09)

- **Filters only.** `history.sqlite` has no text index, so a search with `q` shows the history of its filters and says so, as the builder does. The text index would add 50 MB to the file (measured: `job_postings_fts`, 2026-11-23 export). The owner decides that later, after the panel is live.
- **Loaded on demand.** The list's first paint must not wait for the history. The panel is a closed `<details>` „Istoricul căutării” (or the equivalent DS disclosure). Opening it loads the fragment `/istoric/?<the filters>` with one GET (HTMX, `hx-trigger` on the toggle, once). Without JavaScript, the summary is a link to `/alerte/nou/?<the same key>`, which shows the same history.
- **Cacheable.** `/istoric/` is a plain GET with the canonical key as its query string, so the Cloudflare rule of BETA-CACHE (one URL, one response, 1 h at the edge) applies. It answers with the default cache headers of a successful GET. Strip the HTMX cache-buster as `index.php` already does.
- **Where:** in the list page, between the active-filter chips and the results, only when the search has at least one filter. Not on the home page, not on the unfiltered `/posturi/`.
- **One renderer.** The fragment includes the partial that version 3 makes for the builder's statistics. If version 3 left the markup inline, move it into one partial (for example `partials/history_stats.php`, input `$hist`) and use it on both pages. The two pages must show the same numbers for the same key: a test compares them.
- Below the charts: one link „Construiește o alertă din această căutare →” to `/alerte/nou/?<key>`.

## Work

- Route `/istoric/` in `webapp-php/index.php`, page `webapp-php/pages/history_fragment.php` (or a better name that fits the project). Validate the query with `validated_query()`, keep the builder's parameters (`ab_filters()`), answer 400 for an invalid query, and answer an empty-state fragment for a search with no filter.
- With no `history.sqlite`, the fragment says „Istoricul nu este disponibil acum.” and the list works as before.
- The panel in `pages/list.php` (or the partial that holds the chips) must survive the list's HTMX swaps: after a filter change, the panel shows closed again, and its link and fragment URL use the new key.

## Measure

On the local data (`full-2026-11-23.sqlite` as POSTURI_DB, POSTURI_TODAY=2026-11-23, the history file `hist-1123.sqlite`):
- the list's HTML size and server time before and after, for `judet[]=cluj` and `remote=1` (the closed panel must add under 2 KB);
- the fragment's size and time for the same searches.

## Tests

- PHP: `/istoric/` returns the fragment for a filtered key, 400 for an invalid query, the empty state with no filter, and the "not available" text with no history file; the numbers equal `ab_history()` of the same key on the builder.
- Playwright at 320, 375 and 1280 px: the panel is closed at first and sends no request; opening it loads the charts once; a filter change resets it; no horizontal overflow.
- Run the full Playwright suite at the end. TEST-ALERTS-PRIVACY-LINK (`alerts.spec.js:54`) already fails; name it apart.

## Rules

- Your own worktree. Before you start, merge the ALERT-BUILDER-V3 branch that Opus names in the start message. No push, no deploy, no commit to main.
- Do not touch `webapp-php/inc/api.php`, `pages/api_docs.php`, `pages/llms.php`, `tests/api_test.php`.
- Stop and ask when a step changes an ADR, the alert key format, a DS token or `.g2-` class, a database schema, or the cache rule.
- Notes: an entry in your worktree's `docs/activity-log.md` and the item LIST-HISTORY in `docs/backlog.md`.
- Report: what you built, the measurements, screenshots at 375 and 1280 px (the panel closed and open), what you assumed, what differs from this brief, and what you could not check.
