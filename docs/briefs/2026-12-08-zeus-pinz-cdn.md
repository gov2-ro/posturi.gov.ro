# Brief from Zeus: Pinz on the posturi.gov.ro explorer, from the CDN

Date: 2026-12-08. From: zeus-0812 (Opus). For: a session of this project (Opus reviews, Sonnet builds).
This brief is not an approval for a push or a deploy. Those need the owner's yes in your session.

## Context

- Pinz is a notes and highlights widget (`github.com/pax/pinz`, Apache-2.0). Visitors add page notes, element notes and text highlights. The notes stay in the visitor's browser. Feedback goes out through the visitor's email app.
- The owner wants Pinz on all gov2.ro sites, loaded from jsDelivr with the major alias `@1` (owner decision, 2026-12-09). Each 1.x release then reaches the site with no change. 1.x never breaks stored notes, `data-*` attributes or `window.Pinz`.
- Pinz 1.x is live: `https://cdn.jsdelivr.net/gh/pax/pinz@1/dist/pinz.js` answers 200, `x-jsd-version: 1.0.0`, `access-control-allow-origin: *` (Zeus check, 2026-12-09).
- Model install: civtech.gov2.ro, commit `3fda41c` in `~/devbox/gov2/awesome-civetch` (`scripts/common.py`: `PINZ_VERSION`, `PINZ_SRC`, `with_pinz()`). Read it before you start.
- Pinz docs: `~/xdev/t/pinz/README.md` (attributes, warning box) and `~/xdev/t/pinz/docs/recipes/civtech.gov2.ro.md` (SPA navigation, test steps).
- First find the public address of the explorer. If the project has no public site, stop and tell zeus-0812.

## Task

1. Find every template or generator that writes the HTML pages of the site. Do not edit generated pages by hand.
2. Add this script tag before `</body>` on every page. Keep the version (`1`) in one constant, so that a move to `@2` is a one-line change.

   ```html
   <script src="https://cdn.jsdelivr.net/gh/pax/pinz@1/dist/pinz.js" defer
     data-site="posturi"
     data-root="SELECTOR"
     data-email="cancelarie@gov2.ro"></script>
   ```

   - Use `@1`. Never `@latest`. Do not add an `integrity=` attribute: SRI does not work with `@1`.
   - `data-site="posturi"` is fixed (Zeus key list). Do not choose another value.
   - Choose `data-root`: a CSS selector of the main content, the same on all pages. The default is `main`, else `body`. If the site hides and shows several roots, select the visible one (civtech: `main:not([hidden])`).
   - **`data-site` and `data-root` are fixed after launch.** A change orphans the notes of all visitors. Record both values and the reason for `data-root` in your activity log.
   - Add `data-lang` only if the pages have no `<html lang>`.
3. If the site changes pages with `history.pushState`, call `window.Pinz && window.Pinz.refresh()` after each view change.
4. If the site sends a Content-Security-Policy (header or `<meta>`), allow `https://cdn.jsdelivr.net` in `script-src` and `style-src`. If a test forbids external scripts, allow only the exact Pinz URL.
5. Test in a browser on a local server:
   - `Pinz.version` in the console is 1.0.0 or higher. The launcher shows. A page note and an element note save. The badge counts them.
   - After the first launcher click, a text selection opens the highlight toolbar.
   - In the network tab, `pinz.js`, `pinz-annotate.js`, `pinz-list.js`, `pinz-markers.js`, the `chunk-*.js` files and `penciled.css` load from `cdn.jsdelivr.net`.
   - The console shows no errors.
6. Add this privacy text (owner decision, 2026-12-08). Use the same words on all gov2.ro sites. Put it on the page that explains the method, the sources or the privacy of the site. If the site has no such page, put it in the footer of the home page. On pages in another language, translate the same meaning.

   > Pentru notițe și evidențieri, acest site folosește Pinz, încărcat de la jsDelivr (cdn.jsdelivr.net). Ca orice server care trimite fișiere, jsDelivr vede adresa IP a vizitatorului. Notițele rămân în browserul vizitatorului. Ele pleacă doar când vizitatorul le trimite prin e-mail.

7. Run the project's full test suite. Commit locally. Update your backlog and activity log.

## Report

Tell zeus-0812 in at most 5 lines: the commit, the `data-root` value, the page with the privacy text, the test result, and what waits for the owner (the push or deploy).
