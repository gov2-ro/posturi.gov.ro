# Brief: alert builder with query history, and empty filter options (ALERT-BUILDER)

Owner request, 2026-12-09. Written by Opus. Built by Sonnet.

## Problem

The filter list hides an option or a group when no active posting matches it. For example, "Telemuncă sau hibrid" hides when its count is 0. That rule is correct for browsing. But a reader cannot subscribe to an alert for a filter they cannot see. Today the alert key accepts any valid filter (`al_parse_key()` → `validated_query()`), so `/?remote=1` can be subscribed. Nobody can discover it.

Measured on 2026-12-09, live export of 14:06:
- 2,705 active postings, and 0 have `work_mode` set. 0 posting texts contain "telemunc".
- `archived_postings` holds 7,437 postings published 2026-07-28 → 2026-12-04, with no filter columns (title, employer, județ, occupation, salary and summary only). It is bounded to `ARCHIVE_DAYS = 90`.
- The local full export `data/_dev/full-2026-11-23.sqlite` has 16,875 postings, published 2024-07-23 → 2026-11-20. Months are continuous from 2026-05 (924, 1,368, 1,111, 1,868, 2,668, 2,890, 2,368 for a partial November). 5 of the 16,875 postings have `work_mode = 'telemunca'`.
- That file is 376 MB. Without `posting_text`, `job_postings_fts*` and `archived_postings`, and after `VACUUM`, it is 91 MB (16.7 MB gzip -1). The biggest tables: `job_postings` 38 MB, `requirement_evidence` 26 MB, `posting_roles` 3 MB.
- A monthly `GROUP BY` with one filter on those 16,875 rows takes about 0.02 s in the `sqlite3` CLI.

## Decisions (Opus, 2026-12-09)

1. **A separate history file, `webapp-php/history.sqlite`.** It has the same `job_postings` schema as `posturi.sqlite`, and it holds every posting, not only the active ones. `build_filters()` then runs on it with no change, so any alert query gets its history from the one filter engine.
   - Rejected: all postings in `posturi.sqlite`. The list page runs about 40 facet counts per uncached request on `job_postings` (PERF-SPLIT). Six times the rows makes each of those slower.
   - Rejected: filter columns added to `archived_postings`. That needs a second copy of every filter SQL, and the archive keeps only 90 days.
2. **The history file has no long texts and no FTS.** It keeps only the tables that `build_filters()` and the role facets read. The text search `q` is accepted in the builder and in the alert, but the history ignores `q`, and the page says so.
3. **Alert builder at `/alerte/nou/`.** It is a GET form with every filter group, including the options that have no active posting today. It is rendered on the server and works without JavaScript. After a submit, it shows:
   - the count of active postings that match today, with a link to the list;
   - the history: postings per month from 2026-05 on, and the median salary per month (with the count of postings that have a salary);
   - the button "Primește alerte pe email", which opens `/alerte/abonare/?cheie=<search_key>`.
4. **Option values come from two sources:** the fixed vocabularies in the code (label maps such as `'telemunca' => 'Telemuncă'`), and the values that the history file holds. So a value that was seen once is offered, even when it has no active posting.
5. **The toggle "Arată și opțiunile fără anunțuri" in the filter list works in the browser only.** The server renders the zero-count options of the fixed-vocabulary groups, hidden by a class. A small script shows them and keeps the choice in `localStorage`. It adds no URL parameter, so the search key, the page cache and ADR 0001 stay as they are. Without JavaScript, the options stay hidden; the builder covers that case.
6. **Not in this brief:** a public `/api/v1/istoric` endpoint, and a live count in the builder through `fetch`. Add both to the backlog as follow-ups.

## Work

Work in your own git worktree. Read `CLAUDE.md`, `docs/backlog.md`, `docs/activity-log.md`, ADR 0001 (`docs/decisions/0001-saved-search-identity.md`) and ADR 0003 (`docs/decisions/0003-email-alerts-architecture.md`) first. Read `COMPONENTS.md` in the DS (`~/devbox/gov2/gov2ro-design-system`) before you build UI.

### Phase 0 — Measure (report before phase 1 when a limit fails)

On the Mac, against the local Postgres copy (stale, September) and `data/_dev/full-2026-11-23.sqlite`:
1. List the tables and columns that `build_filters()`, the role facets (`posting_roles`, `exp_bucket_condition()`) and the facet helpers read. Do they read `requirement_evidence`? Keep only what they read.
2. Time `export-to-sqlite.py --active-only` and the full export (no `--active-only`) on the local Postgres copy. Record both times and the row counts.
3. Size of the history file after the strip and `VACUUM`: raw and gzip.
4. Time 10 representative filter combinations from `webapp-php/tests/discovery_test.php` on the history file through PHP: count plus monthly history.

**Limits.** Stop and report when one of these fails:
- the history file is over 80 MB raw;
- the full export takes more than 3 times the active export;
- one history query takes over 150 ms.

### Phase 1 — Build the history file

- Add a way to make `webapp-php/history.sqlite`. Prefer the smallest change: the full export to a temporary file, then drop the tables that the history does not need, then `VACUUM`, then an atomic rename. Choose a flag of `export-to-sqlite.py` or a small script, whichever needs less code, and say why.
- Add one row to `build_meta` (or the equivalent) with the build time, so the page can show the date of the data.
- `ops/run-pipeline.sh`: build the history file once a day, on the evening run only. A failure warns and does not block the main deploy (use the existing warned-step pattern).
- `deploy-php.sh`: upload `history.sqlite` with the data. Keep the upload atomic, the same as `posturi.sqlite`. Exclude it from `--code-only`. Do not run the deploy.
- PHP: a `history_db()` connection, read-only. When the file is missing, the builder shows the count of active postings and says that the history is not available. The page must not fail.

### Phase 2 — The builder `/alerte/nou/`

- Route in `webapp-php/index.php`, page `webapp-php/pages/alerts_builder.php`.
- Generate the form from the parameter list (`MULTI_PARAMS`, `QUERY_FACETS`, `QUERY_SCALARS`). Reuse the Romanian labels of the filter list. Leave out the parameters that make no sense in an alert: `page`, `sort`, `title`, `status`, `expires_after`, `expires_before`. If you leave out others, list them in the report.
- For a long list (occupations, employers, COR), use a search field with a `datalist`. Do not render thousands of checkboxes.
- History: postings per calendar month from 2026-05 to the current month. Count postings, not `nr_posturi` (DATA-NR-POSTURI). The salary is the figure that the list rows show (stated or estimated). Name the column you use in the report. Show the history as a table, plus a simple bar chart if a DS component or an existing chart helper fits (look at the themed-page charts and `home_weekly_postings()`).
- When the history has fewer than 10 postings, say "rar: N anunțuri din mai 2026" and show no chart.
- Links to the builder: from `/alerte/`, from the alerts block on `/salvate/`, and one line at the end of the filter list: "Nu găsești o opțiune? Construiește o alertă."
- Romanian copy: short sentences, active voice, one term for each concept. Use "alertă" for the email alert, the same as the existing pages.

### Phase 3 — The toggle in the filter list

- Render the zero-count options of the fixed-vocabulary groups, and the groups that are now skipped because they are empty, with a class that hides them.
- One checkbox at the top of the filter list: "Arată și opțiunile fără anunțuri". A small script toggles the class and keeps the choice in `localStorage`.
- Count the extra HTML bytes of the home page and of `/?remote=1`. Report both.

### Tests

- PHP: a fixture test for `history_db()` with a missing file, the builder with 0 active matches and a non-empty history, and the search key that the button sends (it must equal `search_key()` of the same filters).
- Playwright: the builder at 320, 375 and 1280 px; the toggle shows and hides the zero options.
- Run the full PHP test suite and the Playwright suite. Report the counts. `TEST-ALERTS-PRIVACY-LINK` already fails; do not count it as yours.

## Rules

- Do not commit, push or deploy. Leave the work in your worktree branch. Say what waits for the owner.
- Stop and ask when a step changes an ADR, the alert key format, a DS token or `.g2-` class, or the `job_postings` schema of `posturi.sqlite`.
- Do not touch `webapp-php/inc/api.php`, `webapp-php/pages/api_docs.php` or `webapp-php/pages/llms.php`. Another session has uncommitted work in them.
- Write the backlog and activity-log entries for your work (item `ALERT-BUILDER`).
- Report: what you built; the phase-0 numbers; what you assumed; what differs from this brief; what you could not check (for example, the export time on the VPS).

## Addendum (Opus, 2026-12-09, after phase 0)

Phase 0 measured: history file 50.5 MB raw (9.3 MB gzip -1) with `job_postings`, `posting_roles`, `employers`, `judete`, `build_meta` and `sqlite_stat1`; 11 filter combinations at 9–26 ms; full export 63.8 s for 9,756 postings on the Mac (about 6.2 ms per posting, about 70% in `classify.py`), estimated at about 110 s for 16,875. The limit "full export over 3 times the active export" fails: the cost scales with the rows, so any file with every posting fails it.

Decided:
- **The 3× limit is dropped.** It stood for "the run does not get noticeably longer". About 110 s once a day, on the evening run only, is acceptable. Do not cache `classify` results, and do not move to a weekly build: both add code for a small gain.
- **New limit:** the history step logs its duration in the run log. If it takes more than 10 minutes on the VPS, the step warns. It never blocks the main deploy.
- **Keep `anomaly_signals`** in the history file, if it is under 5 MB, so the `interes` values work. If it is bigger, leave it out and leave those values out of the builder; say so in the report.
- Build the history file as the brief says: full export to a temporary file, strip (drop `job_postings_fts` first, with Python's `sqlite3`), `VACUUM`, atomic rename.
