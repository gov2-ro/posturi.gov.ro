# Brief: the search builder, version 4 — wide screens, a county map selector, a compact follow block (ALERT-BUILDER-V4)

Owner request, 2026-12-09. Written by Opus. Built by Sonnet, on branch `worktree-agent-aee7038b49229190a` (head `52041c2`: builder v2 + v3 + LIST-HISTORY).

## A. Wide screens: see everything at once

Today the right column stops at about 880 px, so a 2560 px window is two-thirds empty. Use the full width.

- **Below `xl`** (under 1280 px): no change.
- **`xl`** (1280 px and up): filters (20rem) | a result area in **two columns**:
  - top, across both columns: the summary (chips, today's count) and the follow block (part C);
  - column 1: Statistici;
  - column 2: Active acum, then Anunțuri închise.
- **Very wide** (about 1800 px and up; add one screen width to the Tailwind config if none fits): **three columns** under the top row: Statistici | Active acum | Anunțuri închise.
- The page has no maximum width at `xl` and up. Keep a sensible padding.
- **The filter column is sticky** at `xl` and up: `position: sticky; top: 0; max-height: 100vh; overflow-y: auto`. So the filters and the result are on screen together.
- **The charts follow the column width** (the SVG uses its `viewBox` at `width: 100%`), with a maximum of about 720 px. The text in the chart must not grow with the width: keep the font size fixed (draw the chart for the measured width, or keep the text in HTML outside the SVG, or cap the scale). Check at 1280, 1920 and 2560 px.
- Use CSS grid. Do not use a JavaScript masonry library. The order in the HTML stays: summary, follow, statistics, active, closed (the reading order and the mobile order).

## B. The county selector as a tile map

- Replace the 42 checkboxes of „Județ” in the builder with the **tile map of the home page**: `HOME_COUNTY_TILES` (the two-letter codes and their 9 × 7 grid positions; read `partials/county_map.php` and how the home page draws it).
- Each tile is one checkbox (`name="judet[]"`, the county slug as the value), drawn as a square tile with the code. A ticked tile is filled (the `gov` role token). The full name is the label for screen readers (`aria-label` or a visually hidden span) and the `title`.
- Multi-select: several tiles at once, the same parameter as today, so the search key does not change.
- Optional, only if cheap: the active count of each county as a faint shade or a small number. No count is fine.
- Keyboard: every tile is a real checkbox, so Tab and Space work. The focus ring shows.
- Under the map: one line „Toate județele” that clears the selection (a link or button; it works without JavaScript as a link to the same search without `judet[]`).
- The list page's county facet does not change in this brief.

## C. A compact follow block, with „Cum să mă abonez?”

The block is the shared partial (`partials/follow_block.php`), used by the builder and by the list's dialog. Make it compact on both pages:

- **One row** (it may wrap on a narrow screen): **Salvează** · **RSS** · **Atom** · **Calendar** (one control that opens Google Calendar / Apple-Outlook / the `.ics` link, for example a small `<details>` menu) · **Email** (the address field and the button „Abonează-mă” inline). Each item is an icon and a short word. The copy buttons stay, as small icons next to RSS, Atom and iCal.
- **When email alerts are off** (`al_enabled()` is false): no yellow box. Show „Email: în curând” muted, in the same row.
- **„Cum să mă abonez?”**: a closed `<details>` at the end of the row. It holds what each option does (one short sentence each: what Salvează keeps and where; what RSS/Atom gives and which readers; what the calendar shows; what the email sends and how often) and the three notes that are now always visible (the 50/200 limits, the refresh, "not a full archive"). Keep the consent text of the email form next to the form, not inside the toggle.
- The list's specs for this block (`feeds`, `searches`, `chips`, `follow` and the others that touch it) must pass. Update an assertion only when it checks the old layout, not the behaviour; list each change in the report.

## D. Not in scope

- The list page layout, the list's county facet, the masthead.

## Tests

- PHP: the county tiles render 42 checkboxes with `judet[]` and the correct slugs; a ticked county is checked; the key is the same as with the old checkboxes. The follow block has the „Cum să mă abonez?” toggle, closed, and „Email: în curând” when alerts are off.
- Playwright: at 1280 px, two result columns; at 1920 px, three; at 2560 px no horizontal overflow and the filter column is sticky (scroll the page, the filters stay); at 320 and 375 px the old one-column order. A click on two tiles gives `judet[]` twice in the URL and updates the result. The follow block fits in one row at 1280 px on the builder.
- Run the full Playwright suite. TEST-ALERTS-PRIVACY-LINK (`alerts.spec.js:54`) already fails; name it apart. Also run the PHP suite.

## Rules

- The same branch and worktree. The owner's preview runs from it on port 8000: do not stop it; it shows your changes live.
- No push, no deploy, no commit to main. Do not touch `webapp-php/inc/api.php`, `pages/api_docs.php`, `pages/llms.php`, `tests/api_test.php`.
- Stop and ask when a step changes an ADR, the alert key format, a DS token or `.g2-` class, or a database schema.
- Notes: an entry in `docs/activity-log.md` and the item ALERT-BUILDER-V4 in `docs/backlog.md`.
- Report: what you built, screenshots at 375, 1280, 1920 and 2560 px (scratchpad paths), the test counts, what you assumed, what differs from this brief, and what you could not check.
