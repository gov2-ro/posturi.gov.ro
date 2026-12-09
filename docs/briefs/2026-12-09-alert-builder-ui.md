# Brief: the alert builder, version 2 — two columns, results, subscriptions, past postings (ALERT-BUILDER-UI)

Owner request, 2026-12-09. Written by Opus. Built by Sonnet. It builds on ALERT-BUILDER (`docs/briefs/2026-12-09-alert-builder-history.md`, merged in main at `553f53d`).

## Goal

The reader builds a search, sees what it finds, and then subscribes. The page today is one column: a form, then the history, then one email button. The owner wants this flow:

1. Build the search (filters, or a sample query).
2. See the result: the subscription options, the statistics, the active postings and the past postings.
3. Subscribe in one step: bookmark, email, calendar or RSS.

## Layout

**Top, full width:** the title, one sentence, and the **sample queries**: the professional domains of the home page (`HOME_DOMAINS`, with their icons). Each one is a plain link to `/alerte/nou/?…` with the parameters of that domain, so a click fills the filters and applies them. Build the parameters the way `pages/home.php` does (`family[]`, plus `cor[]` for the split of "tehnic"). The active sample query is marked (`aria-current="true"`).

**Desktop (`lg` and up), two columns:**
- **Left column, about 20rem:** the filter form, as today (the groups collapsed, the counted group open).
- **Right column, the rest of the width**, in this order:
  1. **Summary:** the active filters as chips (reuse the chip renderer of the list), and "Azi: N anunțuri active".
  2. **Urmărește:** the four ways to follow the search, all visible, no dialog:
     - **Salvează căutarea** (bookmark, in the browser): the same button and script as the list (`[data-search-toggle]`, `static/searches.js`).
     - **Email:** the same form as the list (POST to `/alerte/abonare/` with `cheie`, `sort` and `nume`, and the consent text).
     - **Calendar:** Google Calendar and webcal, as the list.
     - **RSS / Atom**, with the copy buttons, as the list.
     Take the block `#urmareste` out of `pages/list.php` into one partial (for example `partials/follow_block.php`), and use it on both pages. The markup and the behaviour on the list must not change: the list's Playwright specs prove it. The builder shows the block open, never in the dialog.
  3. **Statistici:** the chart and the table of the history (from version 1), the pay as „de început – maxim”, and the notes.
  4. **Active acum:** at most 30 active postings that match, newest first, as compact rows: the title (a link to the posting), the employer, the county, the application deadline and the pay. Below them: "Vezi toate cele N în listă →", a link to the list with the same filters (`home_list_url()` or the equivalent). Use a DS component if one fits (read `COMPONENTS.md`); else a plain list in the project's style. Do not reuse the full result row of the list: it is too heavy for this column.
  5. **Anunțuri închise:** at most 30 past postings from `history.sqlite` that match and are not active, newest first: the title, the employer, the county, the month of publication and the pay. The link of each row:
     - our page of the posting, when its id is in `job_postings` or `archived_postings` of the live database (the archived page covers the last 90 days, `pages/archived.php`);
     - else the source URL on posturi.gov.ro, marked „la sursă (poate să nu mai existe)”, with `rel="noopener"`.
     Below the rows: "N anunțuri închise din mai 2026". No page of its own in this brief.

**Mobile and tablet (below `lg`):** one column: the top, then the summary with a link "Vezi rezultatul (N) ↓" to the right column's content, then the filters, then the four parts of the right column. On a narrow screen the filters must not push the result below several screens: keep the groups collapsed.

**No filter:** the right column says „Alege un filtru sau un exemplu de mai sus.” It shows no subscription block, because a subscription needs a search key (`al_parse_key()` refuses an empty key).

## Interaction

- The form works without JavaScript: the GET submit with the button, as today.
- With JavaScript, a change of a filter updates the right column and the address bar, without a full reload. Use the HTMX pattern of the list (`hx-get`, `hx-select`/target the right column, `hx-push-url`). The sample-query links use `hx-boost` or the same request, so the filters on the left update too. If the left column must be swapped too, swap both; do not keep two states.
- After a swap, the follow block must hold the new key and feed URLs (the list's `syncFeedLinks()` already does this; reuse it).

## Copy (Romanian; short sentences, active voice, one term for each concept)

- Title: „Construiește o căutare”. Sentence: „Alege filtrele sau un exemplu. Vezi ce este activ acum și ce s-a publicat înainte. Apoi urmărește căutarea.”
- The block title: „Urmărește căutarea”.
- The links from other pages (now „Construiește o alertă”) become „Construiește o căutare”.
- Keep „alertă” for the email only, the same as the existing alert pages.

## Data and limits

- Active rows: the live database, `build_filters()` with the default status, ordered by `published_at` descending, `LIMIT 30`.
- Past rows: `history_db()`, `build_filters()` with status `all`, `published_at >= AB_HISTORY_FROM`, ids not active, `LIMIT 30`. The check "is the id on our site" is one query on the live database with the 30 ids.
- The text search `q` applies to the active rows (FTS), and not to the history or the past rows. The page says so, as version 1 does.
- Measure the builder's server time and HTML size for: no filter, `judet[]=cluj`, `remote=1`, and a sample query. Report them against version 1 (about 0.16 s and 160 KB locally). If the HTML is over 250 KB, find what is heavy (the datalists of 600 values are a candidate) and report before you cut it.

## Tests

- PHP (`tests/alert_builder_test.php`): the sample-query links carry the domain's parameters; at most 30 active rows and 30 past rows; a past row links to our page when the id is archived, else to the source; with no filter, no subscription block.
- Playwright (`alert_builder.spec.js`), at 320, 375 and 1280 px: two columns at 1280; a click on a sample query fills the filters and updates the right column and the URL; a filter change updates the email form's `cheie` and the RSS link; no horizontal overflow.
- The list's specs must pass unchanged after the follow block moves into a partial. Run the full Playwright suite once at the end and report the counts. TEST-ALERTS-PRIVACY-LINK (`alerts.spec.js:54`) already fails; name it apart.

## Rules

- Work in your own git worktree. Read `CLAUDE.md`, ADR 0001, ADR 0003, ADR 0005 and the DS `COMPONENTS.md` first.
- Do not commit to main, push or deploy. Commit on your worktree branch.
- The main checkout has uncommitted work of another session in `webapp-php/inc/api.php`, `pages/api_docs.php`, `pages/llms.php`, `tests/api_test.php`, `README.md`, `docs/backlog.md` and `docs/activity-log.md`. Do not touch the first four. Write your notes in your worktree's `docs/activity-log.md` and `docs/backlog.md` (item ALERT-BUILDER-UI); Opus merges them.
- Stop and ask when a step changes an ADR, the alert key format, a DS token or `.g2-` class, or the database schema.
- Report: what you built, the measurements, screenshots at 375 and 1280 px (paths in the scratchpad), what you assumed, what differs from this brief, and what you could not check.
