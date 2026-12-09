# Releases of posturi.gov2.ro

One entry for each code deploy to the live site, newest first. The title is the date of the deploy. The daily data deploys of the pipeline are not releases.

When a release changes something that a visitor sees or can use, the entry has one sub-line: `  - Vizitatori: <one Romanian sentence, at most 25 words, no internal names>`. gov2.ro collects these lines for its changelog (brief `docs/briefs/2026-12-09-zeus-release-lines.md`).

The live code is in `https://posturi.gov2.ro/versiuni.json` (`code`).

- **2026-12-10** (code `52b1155`): a search that opens with no result goes to the search builder; „Telemuncă” among the ready-made searches; the filter „Funcție” without repeated options; the button to the builder on „Urmărește”; the consent text of the email form in „Cum să mă abonez?” and on the confirmation page.
  - Vizitatori: Când o căutare nu are rezultate, îi vezi istoricul și te poți abona la ea; căutarea „Telemuncă” este acum pe prima pagină.
- **2026-12-09** (code `f509248`): the search builder `/alerte/nou/` (examples, county tile map, two charts with the incomplete months marked, active and closed postings, a compact follow block, wide-screen columns); the history panel on the list (`/istoric/`); the masthead item „Urmărește” with the count of new postings; the toggle for filter options with no posting; `GET /api/v1/statistici`; `history.sqlite`, built each evening.
  - Vizitatori: Poți construi o căutare și vezi lunar anunțurile și salariile ei; o urmărești prin email, RSS sau calendar și afli ce e nou.
- **2026-11-24** (code `b12909d`): the public JSON API `/api/v1/` and its docs page `/api/`; „Posturi interesante” (filter, home cards); the public page „Anomalii și abateri”; the salary box on the employer page. Baseline entry: no code deploy happened from 2026-12-01 to 2026-12-09.
  - Vizitatori: Poți descărca anunțurile printr-un API public și poți filtra „Posturi interesante”, cu salariu bun și cerințe mici.
