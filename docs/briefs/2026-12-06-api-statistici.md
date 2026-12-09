# Brief: GET /api/v1/statistici (package C of the gov2.ro dashboard)

Copy of section C of `/Users/pax/devbox/gov2/gov2.ro/docs/briefs/2026-12-06-dashboard.md` (gov2.ro project). The full brief and the rules for every package live there.

### Rules for every package

- Work only in your own project folder. Read its `CLAUDE.md` / `AGENTS.md` first and follow its notes rules (backlog, activity log).
- **No commit, no push, no deploy, no tag, no release.** Leave the changes in the working tree. Say in your report what waits for the owner.
- Other sessions may have uncommitted work in the tree. Run `git status` first. Do not touch, stage, revert or regenerate files that you did not need to change. If a file you must edit is already modified, stop and report.
- Keys in the contracts below are fixed: the front end is built against them at the same time. If the data forces a change, stop and report.
- Every JSON carries a date of the data (`generated_at`, `data_built_at` or `fetched_at`) in ISO 8601 UTC.
- Text values stay as the source gives them. Compute only counts.
- Tests leave no changed data files behind. Put scratch output in `/private/tmp/claude-501/s/483421640996/scratchpad/dash/<package>/`.
- Report: what you built, three numbers checked by hand against the source, the file size, what you assumed, what differs from this brief, what you could not check.

## C. Posturi: `GET /api/v1/statistici`

- Files: the route in `api_dispatch`, `webapp-php/inc/api.php`; reuse the SQL of `webapp-php/pages/stats.php`. Same CORS and cache headers and the same envelope style as the other `/api/v1/` routes. Document it where the API is documented (API docs page, `llms.txt`, OpenAPI file if one exists).
- Contract:
```json
{
  "api_version": "…",
  "data_built_at": "2026-12-06T17:08:58+00:00",
  "scope": "active",
  "active": 1158,
  "new_7d": 294,
  "closing_7d": 120,
  "employers_active": 800,
  "counties": [{"judet": "București", "n": 200, "url": "https://posturi.gov2.ro/?…"}],
  "fields": [{"key": "…", "label": "Sănătate", "n": 300, "url": "…"}],
  "deadlines": [{"title": "…", "employer": "…", "judet": "…", "apply_deadline": "2026-12-08", "page_url": "https://posturi.gov2.ro/…"}],
  "hungarian": {"n": 12, "url": "https://posturi.gov2.ro/?lang%5B%5D=hu"}
}
```
  - Every count is for **active** postings (the definition the site uses for "active"; state it in the API docs). `new_7d`: published in the last 7 days. `closing_7d`: application deadline today or in the next 7 days. `counties`, `fields`: top 5. `deadlines`: the 5 nearest deadlines from today on, confirmed deadlines only.
  - `url` values are the site's own filter URLs; verify that each opens the same set.
- Test on the local app (find how the project runs it locally; do not touch the VPS). Compare `active` and `new_7d` with the statistics page and with a direct SQL count.



## Addendum (owner, 2026-12-06): version 2 replaces the contract above

Copy of the section "C, version 2" of `/Users/pax/devbox/gov2/gov2.ro/docs/briefs/2026-12-06-dashboard.md` (Amendment 2). The owner said: "We're not interested in last job postings, not relevant for the general public, neither ones that close soon, but trend, per domains, salaries etc."

### C, version 2: `GET /api/v1/statistici` describes the state as an employer

Version 1 is not deployed, so the contract changes without a compatibility step. Facts measured on the local database of 2026-11-23 (`data/_dev/full-2026-11-23.sqlite`), which the builder must check again:
- 16,875 postings, published 2024-07-23 to 2026-11-20, but the months are not continuous: 2024-10 to 2025-04 and 2025-06 to 2026-04 hold almost nothing. Continuous months start in 2026-05 (924, 1,368, 1,111, 1,868, 2,668, 2,890, then 2,368 for a partial November).
- `nr_posturi` holds impossible values (monthly sums above one million). Do not sum it. Report it in the Posturi backlog.
- Salary estimates (`sal_min`, `sal_max`, `sal_confidence` = `exact`, `interval`, `necunoscut`) exist for about 94% of the postings of the last 12 months. `salary_ins_context` holds INS reference values.

Contract:
```json
{
  "api_version": "…",
  "data_built_at": "2026-12-06T17:08:58+00:00",
  "window": {"days": 90, "from": "2026-09-08", "to": "2026-12-06"},
  "postings": {"n": 7900, "prev_n": 5200, "change_pct": 51.9},
  "active": 1158,
  "monthly": {
    "complete_since": "2026-06",
    "points": [{"month": "2026-06", "n": 1368, "partial": false}]
  },
  "domains": [
    {"key": "sanatate", "label": "Sănătate", "n": 2200, "share_pct": 27.8, "prev_n": 1500,
     "salary": {"median": 7100, "n": 2100}, "url": "https://posturi.gov2.ro/…"}
  ],
  "employers": [{"key": "spital", "label": "Spitale", "n": 2300, "share_pct": 29.1}],
  "salary": {
    "basis": "net",
    "definition": "…one Romanian sentence: what the estimate is and how it is made…",
    "median": 6100, "p25": 4900, "p75": 7600,
    "n": 7400, "coverage_pct": 93.7,
    "reference": {"label": "Câștigul salarial mediu net, INS", "value": 4959, "period": "2024", "code": "FOM106F"}
  },
  "notes": ["…Romanian sentences that a reader needs to read the numbers correctly…"]
}
```
Rules:
- All counts are postings **published** in the window (not "active"), counted once each. `prev_n` is the 90 days before the window. `change_pct` is `null` when the previous window is not inside the continuous period.
- `monthly.points`: the months from `complete_since` on, the current month with `partial: true`. **Establish `complete_since` from evidence**, do not copy my guess: find when the collector began to run without gaps (pipeline run log, `created_at` against `published_at`, `publication_monthly`), and take the first full month after that. A month in which the collector saw only the postings that were still listed is not complete. Explain the evidence in the report and put one sentence in `notes`.
- `domains`: the site's professional domains (`HOME_DOMAINS`), all of them, "Altele" last. `salary.median` is the median of the midpoint of `sal_min` and `sal_max`, only where `sal_confidence` is `exact` or `interval`; `null` when fewer than 30 postings have an estimate. `url` opens that domain on the site.
- `employers`: by the site's employer kind (`employer_kind`), with the labels the site uses, top 8 and the rest as "Altele".
- `salary.basis`: find out whether the estimates are net or gross (read the salary pipeline docs and the site's salary box). State it. If the project cannot say, set `salary` to `null` and report; do not guess. `reference` comes from the project's own INS context table when it has a national value on the same basis; otherwise `null` (the dashboard has the INS figure from another source).
- No lists of postings, no deadlines, no counties in this version.
- Update the API docs, `llms.txt`, the tests and the notes. Save a real local response to `/private/tmp/claude-501/s/483421640996/scratchpad/dash/posturi/statistici.json` (replace the old sample).
