# Brief: the search builder, version 3 — real examples, charts, and the masthead item "Urmărește" (ALERT-BUILDER-V3)

Owner request, 2026-12-09. Written by Opus. Built by Sonnet, on top of version 2 (`docs/briefs/2026-12-09-alert-builder-ui.md`, branch `worktree-agent-a2e2fa5d671e77890`, not merged yet).

## A. Examples that show what the search can do

- The examples are the **ready-made searches of the home page** (`$combos` in `pages/home.php`, with the „Posturi interesante” cards that it splices in). Examples: „Peste 5.000 lei net, în afara sectorului medical”, „Primul job: fără experiență cerută”, „Salariu mare, cerințe mici”, „Proiecte cu fonduri europene, pe perioadă determinată”, „Magyar nyelvtudást igénylő állások”. Move the list into one helper (for example `home_combos()` in `helpers.php`) so that the home page and the builder use the same list. The home page must not change (the `home_test.php` assertions prove it). The professional domains (`HOME_DOMAINS`) are no longer examples on the builder: the filter „Domeniu profesional” covers them.
- **Compact, text only:** one paragraph: the label „Exemple:” inline, then the links separated by „·”, each with its active count in brackets (small, muted), as the home page shows it. No chips, no icons, no boxes.
- **Parameters outside the form.** Some examples use parameters that the form does not offer (`family_not`, `isced_not`, `salary_bucket` as on the home page, and others). The builder must keep them: as hidden inputs in the form, and as chips in the summary (with ×). So a search is exactly the search of the example, and its key is the same key as on the home page and the list (`search_key()`). Do not add form controls for the exclusions.
- **When the panel shows:** with no filter, the examples paragraph shows under the intro. With any filter, it is hidden, and the intro sentence ends with an inline control „Exemple” that opens it. Without JavaScript it must still work (a `<details>` is acceptable). After a click on an example, the panel closes again.

## B. Charts instead of the table

Replace the statistics table with charts. Opus's decision, after the owner's question „one chart with four series?”:

- **Two small charts, one above the other, on the same month axis.** Not one chart with two y-axes: the count is in postings and the pay is in lei; a second axis makes the crossings of the lines arbitrary and the chart easy to misread.
  1. **Anunțuri pe lună:** one line, bold (the strongest stroke on the page), with a point on each month.
  2. **Salariu net, mediana:** two lines, „de început” and „maxim”, with a light band between them. Label each line at its right end (direct labels, no legend). A month with no pay figure is a gap, not 0.
- No absolute minimum or maximum: the ranges reach 4.5 times the starting pay, so the extremes are outliers and they would flatten the medians.
- The current month is partial: draw its point hollow, or its segment dashed, and say „(în curs)” in its label.
- Each point has a `<title>` with the month and the exact value. The y-axis of each chart has 2–3 gridlines with values; the x-axis has the short month names.
- **The exact values stay available:** the table goes into a closed `<details>` „Vezi valorile pe luni” under the charts (screen readers and exact numbers).
- Inline SVG, no library. Use the DS colour tokens and the role tokens of the project (CLAUDE.md, the palette rule). Read the chart styles that the project already has (`fill-chart`, `partials/weekly_chart.php`, the themed-page chart) and match them.
- Below 10 postings in the whole history, keep the "rar" text and draw no chart, as now.

## C. The masthead item "Urmărește", and a count of new postings

- Rename the masthead item „Salvate” to **„Urmărește”** (the bell icon stays; the address stays `/salvate/`). The owner proposed „Primește notificări / abonare căutări”; it is too long for the masthead at 320 px, and „Urmărește” is already the site's word for RSS, email and calendar. Change the page title of `/salvate/` to match only if the page has no other name problem; report what you chose.
- **The count in brackets is the new postings since the last visit**, not the number of saved items:
  - It counts the open postings that the reader's saved searches and followed employers find, published after the reader's last visit of the Flux tab.
  - The script stores the time of the last Flux visit in `localStorage` (a new key, for example `posturi.flux.seen`). The first time, it stores the current time, so the count starts at 0.
  - The count comes from the existing `/flux.json` (one GET with the keys, as `flux.js` sends it). Ask at most once an hour: keep the last answer and its time in `localStorage`, keyed by the set of keys. A reader with no saved search and no followed employer sends no request and sees no count.
  - A visit of the Flux tab resets the count.
  - The saved postings (bookmarked jobs) are not in this count.
- Measure and report: the size and time of one `/flux.json` answer for 4 saved searches on the local data.

## D. Promote the builder

- **`/salvate/`:** when the reader has no saved search and no followed employer, show a clear call to action at the top: „Construiește o căutare și primește anunțurile noi” → `/alerte/nou/`. With saved searches, keep one plain link.
- **Home page:** one line under the ready-made searches: „Construiește-ți propria căutare și urmărește-o →” → `/alerte/nou/`.
- **The list's follow block** (now the shared partial): one link „Vezi istoricul acestei căutări” → `/alerte/nou/?<the same key>`. Not on the builder itself.

## E. Not in scope

- No redirect of a returning visitor to the last search. The home page stays the home page.
- No history panel on the list page (a separate brief).

## Tests

- PHP: the examples are the home list (same params, same keys); an example with `family_not` keeps it as a hidden input and a chip; the panel is open with no filter and closed with a filter; the charts render for a non-rare search and not for a rare one; the table is inside `<details>`.
- Playwright at 320, 375 and 1280 px: a click on an example fills the search and closes the panel; „Exemple” opens it again; the charts have no horizontal overflow at 320 px; the masthead shows „Urmărește”; with a stored search and a stored `seen` time, the count appears (mock or fixture `/flux.json`), and a Flux visit resets it.
- Run the full Playwright suite at the end. TEST-ALERTS-PRIVACY-LINK (`alerts.spec.js:54`) already fails; name it apart. Some existing specs look for the text „Salvate” in the masthead: update them, and list each one in the report.

## Rules

- Same rules as version 2: your worktree only; commits on your branch; no push, no deploy, no commit to main; do not touch `webapp-php/inc/api.php`, `pages/api_docs.php`, `pages/llms.php`, `tests/api_test.php`; stop and ask when a step changes an ADR, the alert key format, a DS token or `.g2-` class, or a database schema.
- Notes: an entry in your worktree's `docs/activity-log.md` and the item ALERT-BUILDER-V3 in `docs/backlog.md`.
- Report: what you built, the measurements, screenshots at 375 and 1280 px (no filter, an example with an exclusion, the charts, the masthead with a count), what you assumed, what differs from this brief, and what you could not check.
