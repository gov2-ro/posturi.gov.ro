#!/usr/bin/env python3
"""Export PostgreSQL data to posturi.sqlite for the PHP shared-hosting webapp.

Usage:
    python export-to-sqlite.py                    # all postings → webapp-php/posturi.sqlite
    python export-to-sqlite.py --active-only      # active postings only (for deployment)
    DATABASE_URL=postgres://... python export-to-sqlite.py --active-only
    python export-to-sqlite.py --out /path/to/posturi.sqlite
    python export-to-sqlite.py --history          # every posting, filter tables only → webapp-php/history.sqlite
    python export-to-sqlite.py --active-only --min-rows 500   # tighter floor for cron

The file is built as <out>.tmp and only replaces <out> once it opens, passes
integrity_check, clears --min-rows, and has not lost half its rows against the file it
would replace. --force skips the row floors. Nothing half-written or newly empty ever
reaches the deploy step — see docs/deploy-vps.md.

Output: posturi.sqlite with tables:
  job_postings   — main posting rows + extracted inferred fields
  employers      — canonical employer names
  judete         — county names
  calendar_events — competition timeline
  posting_roles  — one row per advertised role (DATA-04): role-scoped requirements, so a
                   search can require that one role satisfies every requirement filter
  requirement_evidence — one row per extracted requirement fact per role (UX-13): the quote the
                   extraction kept, and whether it could be located in the posting text
  job_postings_fts — FTS5 virtual table (rowid = job_posting id)
  llm_costs       — daily LLM spend by step, for /statistici: the call ledger since it began,
                    the variant-table estimate before (not sliced by --active-only)
  publication_monthly — historical publication counts by month and county, from ALL of
                    Postgres whatever --active-only does to job_postings (FIX-09)
  salary_grid_rows, salary_grid_pay, salary_grid_link, salary_cap, salary_param — the
                    salary estimator page (/estimator-salariu/): both grids, the pay of each
                    row at gradation 0-5, the law-draft link, the local caps, the parameters
  declared_institutions, declared_groups — the pay of the asset declarations per institution
                    (/salarii-declarate/, the section of /angajator/{slug}/; ADR 0008 rule 9)
  salary_title, salary_ins_context — the same page: the job titles of postings that have a law
                    estimate (a shortcut into the grid) and the INS earnings line (SALARY-INS-LINE)
  build_meta      — one row: when this file was built, from which commit and host

--history writes a second file, history.sqlite (ALERT-BUILDER): the same job_postings schema,
every posting (expired ones too), and only the tables that build_filters() reads (judete,
employers, job_postings, posting_roles, build_meta). The alert builder (/alerte/nou/) counts
postings per month on it. It is the full export, stripped.
"""

import argparse
import csv
import json
import os
import socket
import sqlite3
from pathlib import Path
from zoneinfo import ZoneInfo
import subprocess
import sys
from datetime import datetime, timezone
from urllib.parse import urlparse

import psycopg
from psycopg.rows import dict_row

# Repo-root helper modules (estimate-salaries.py does the same): the export is run
# as a script, and the tests load it by path, so put the root on sys.path ourselves.
ROOT = Path(__file__).resolve().parent
if str(ROOT) not in sys.path:
    sys.path.insert(0, str(ROOT))

import declaratii  # noqa: E402  (declared pay: Groups.employer(), estimate_dict())
import salary_grid  # noqa: E402  (the one pay formula: Grid.row_pay(), ADR 0008)
import salary_pay  # noqa: E402  (gradation range and food allowance, ADR 0008 rule 11)
import classify  # noqa: E402  (deterministic labels from the posting's words, 261016)
import evidence  # noqa: E402  (pure quote locator: where an extracted requirement comes from)
import posting_roles  # noqa: E402  (pure role read model, shared with later history work)


def _load_env() -> None:
    """Load .env into the environment if present, without overriding an
    explicitly-set DATABASE_URL (e.g. `DATABASE_URL=... python export-to-sqlite.py`).

    Lets this script be run standalone (deploy-php.sh, a bare shell) and still
    find Postgres, the way pipeline.py's own steps already do.
    """
    env_path = Path(__file__).resolve().parent / ".env"
    if not env_path.exists():
        return
    try:
        from dotenv import load_dotenv
        load_dotenv(env_path, override=False)
    except ImportError:
        pass  # dotenv not installed — env vars must be set externally


_load_env()


def pg_connect():
    db_url = os.environ.get("DATABASE_URL", "postgres://localhost/posturi_dev")
    r = urlparse(db_url)
    return psycopg.connect(
        dbname=r.path.lstrip("/"),
        user=r.username,
        password=r.password,
        # No host in the URL (postgres://user@/db) means "local socket, peer auth" --
        # same as Django. Forcing "localhost" here turns that into a TCP connection
        # that demands a password. Pass None so libpq falls back to PGHOST / socket.
        host=r.hostname or None,
        port=r.port or None,
        # Pin the session timezone. `data_limita_depunere` is a timestamptz at
        # local midnight, which is 21:00 UTC the day before in summer. Any date
        # derived from it therefore depends on the server's TimeZone setting —
        # Europe/Bucharest on the dev box, UTC on the VPS — and the same export
        # silently produced deadlines a day apart on the two machines.
        options="-c TimeZone=Europe/Bucharest",
        row_factory=dict_row,
    )


def create_schema(con: sqlite3.Connection):
    con.executescript("""
-- DELETE, not WAL. The deployed copy is read-only and lives on shared hosting,
-- where two things bite: PHP opening a WAL database has to create -shm/-wal beside
-- it and the document root may not be writable; and after rsync swaps the file in,
-- a -wal left over from the previous copy describes a database that is no longer
-- there, which SQLite reports as "database disk image is malformed".
PRAGMA journal_mode=DELETE;
PRAGMA foreign_keys=ON;

DROP TABLE IF EXISTS build_meta;
DROP TABLE IF EXISTS llm_costs;
DROP TABLE IF EXISTS requirement_evidence;
DROP TABLE IF EXISTS posting_roles;
DROP TABLE IF EXISTS calendar_events;
DROP TABLE IF EXISTS job_postings_fts;
DROP TABLE IF EXISTS job_postings;
DROP TABLE IF EXISTS employers;
DROP TABLE IF EXISTS judete;

CREATE TABLE judete (
    id      INTEGER PRIMARY KEY,
    name    TEXT NOT NULL,
    slug    TEXT NOT NULL UNIQUE
);

CREATE TABLE employers (
    id      INTEGER PRIMARY KEY,
    name    TEXT NOT NULL,
    slug    TEXT NOT NULL UNIQUE
);

CREATE TABLE job_postings (
    id                      INTEGER PRIMARY KEY,
    url                     TEXT NOT NULL UNIQUE,
    title                   TEXT NOT NULL DEFAULT '',
    employer_id             INTEGER REFERENCES employers(id),
    employer_name           TEXT NOT NULL DEFAULT '',
    judet_id                INTEGER REFERENCES judete(id),
    judet_name              TEXT NOT NULL DEFAULT '',
    judet_slug              TEXT NOT NULL DEFAULT '',
    locality                TEXT NOT NULL DEFAULT '',
    detalii_raw             TEXT NOT NULL DEFAULT '',
    published_at            TEXT,
    expires_at              TEXT,
    tip                     TEXT NOT NULL DEFAULT '',
    job_level               TEXT NOT NULL DEFAULT '',
    job_type                TEXT NOT NULL DEFAULT '',
    employer_category       TEXT NOT NULL DEFAULT '',
    categorie               TEXT NOT NULL DEFAULT '',
    announcement_url        TEXT NOT NULL DEFAULT '',
    body_markdown           TEXT NOT NULL DEFAULT '',
    nr_posturi              INTEGER,
    contact_phone           TEXT NOT NULL DEFAULT '',
    contact_email           TEXT NOT NULL DEFAULT '',
    contact_person          TEXT NOT NULL DEFAULT '',
    data_limita_depunere    TEXT,
    data_proba_scrisa       TEXT,
    data_interviu           TEXT,
    data_rezultate_finale   TEXT,
    created_at              TEXT,
    updated_at              TEXT,
    last_seen_at            TEXT,
    -- Source retrieval provenance (FIX-03): real successful detail-fetch time
    -- and the content hash that identifies the source revision. Empty on
    -- legacy rows = unknown, never synthesized from import/build time.
    detail_fetched_at       TEXT,
    detail_content_hash     TEXT NOT NULL DEFAULT '',
    other_links             TEXT NOT NULL DEFAULT '[]',
    attachment_meta         TEXT NOT NULL DEFAULT '[]',
    inferred                TEXT NOT NULL DEFAULT '{}',
    schema_json             TEXT,
    -- Extraction provenance (DATA-04, for later per-role history): the model
    -- prompt version and the source revision (detail_content_hash) the stored
    -- schema_json was extracted from. Empty on legacy rows = unknown.
    schema_source_revision  TEXT NOT NULL DEFAULT '',
    schema_prompt_version   TEXT NOT NULL DEFAULT '',
    -- extracted inferred fields for fast filtering
    inf_profession_family   TEXT,
    inf_seniority           TEXT,
    inf_anomaly_flags       TEXT NOT NULL DEFAULT '[]',
    inf_work_type           TEXT,
    inf_remote_eligible     INTEGER NOT NULL DEFAULT 0,
    inf_requires_computer   INTEGER,
    inf_experience_years    REAL,
    inf_studies_required    TEXT,
    -- Prompt v3 structured extraction (empty until llm-schema.py --prompt-version v3 runs).
    -- Scalars get columns; lists are JSON arrays queried with LIKE '%"value"%',
    -- the same shape inf_anomaly_flags already uses.
    v3_eqf_level            INTEGER,
    v3_study_level          TEXT NOT NULL DEFAULT '',
    v3_isced_fields         TEXT NOT NULL DEFAULT '[]',
    v3_study_labels         TEXT NOT NULL DEFAULT '[]',
    v3_skills               TEXT NOT NULL DEFAULT '[]',
    v3_languages            TEXT NOT NULL DEFAULT '[]',
    v3_credentials          TEXT NOT NULL DEFAULT '[]',
    v3_policy_domains       TEXT NOT NULL DEFAULT '[]',
    v3_exam_stages          TEXT NOT NULL DEFAULT '[]',
    v3_positions            INTEGER,
    -- Extracted by v3 since day one and, until now, exported nowhere: the
    -- contract terms, the career stage and the bibliography themes. No new LLM
    -- work — this is data the project already paid for and could not browse.
    v3_contract_duration    TEXT NOT NULL DEFAULT '',
    v3_schedule             TEXT NOT NULL DEFAULT '',
    v3_hours_per_week       REAL,
    v3_shift_work           INTEGER,
    v3_remote_mode          TEXT NOT NULL DEFAULT '',
    v3_seniority_hint       TEXT NOT NULL DEFAULT '',
    v3_bibliography         TEXT NOT NULL DEFAULT '[]',
    inf_salary_min          REAL,
    inf_salary_max          REAL,
    -- Occupation, from the title dictionary (normalize-titles.py). Collapses
    -- `Îngrijitor`/`ÎNGRIJITOR`/`îngrijitor` into one facet value instead of three.
    occ_canonical           TEXT NOT NULL DEFAULT '',
    occ_cor_code            TEXT NOT NULL DEFAULT '',
    occ_isco_group          TEXT NOT NULL DEFAULT '',
    occ_confidence          TEXT NOT NULL DEFAULT '',
    -- Estimated gross pay from the 2026 draft salary grid (estimate-salaries.py).
    -- Derived, never scraped: 44 of 9,757 postings state a salary in the text.
    -- `sal_json` carries the coefficient, the grid rows used, the warnings and
    -- the disclaimer, so the detail page can show how the number was reached.
    sal_min                 REAL,
    sal_max                 REAL,
    sal_confidence          TEXT NOT NULL DEFAULT '',
    sal_variant             TEXT NOT NULL DEFAULT '',
    -- SALARY-LABELS-LIMITS: the baseline of the top-level figure (lege_in_vigoare, proiect or
    -- declaratii; '' for an old row, which counts as proiect) and the draft figure, kept
    -- apart so that the pages can label a last-resort figure and show the draft as a note.
    sal_baza                TEXT NOT NULL DEFAULT '',
    sal_draft_min           REAL,
    sal_draft_max           REAL,
    sal_json                TEXT,
    -- Prompt v4 scalars (empty until llm-schema.py --prompt-version v4 runs).
    v4_funding_source       TEXT NOT NULL DEFAULT '',
    v4_funding_programme    TEXT NOT NULL DEFAULT '',
    v4_employer_sector      TEXT NOT NULL DEFAULT '',
    v4_parent_institution   TEXT NOT NULL DEFAULT '',
    v4_application_deadline TEXT,
    -- Prompt v5 facts (BETA-V5; empty on v4 rows, which stay until their source
    -- changes — docs/specs/2026-10-16-v5-extraction/README.md §6). JSON arrays
    -- are queried with LIKE '%"value"%', like the v3 lists.
    v5_recruitment_kind     TEXT NOT NULL DEFAULT '',
    v5_internal_only        INTEGER,
    v5_vacancies_total      INTEGER,
    v5_fte                  REAL,
    v5_post_status          TEXT NOT NULL DEFAULT '',
    v5_end_date             TEXT,
    v5_channels             TEXT NOT NULL DEFAULT '[]',
    v5_work_localities      TEXT NOT NULL DEFAULT '[]',
    -- 261016 filter notes: read off the posting's own words by classify.py
    -- (deterministic, no LLM). work_mode replaces the old "remote" regex, which
    -- matched "Remote Sensing" and the telework law in reading lists;
    -- funding_kind is the text's project-funding wording (SMIS, PNRR, "finanțat
    -- din fonduri europene"), else the v4 answer minus "nespecificat";
    -- job_regime is publică / contractuală / militară from the grade in the
    -- title and the hiring phrases in the body (the source label is the
    -- institution's free pick); employer_kind is the institution type by name.
    work_mode               TEXT NOT NULL DEFAULT '',
    funding_kind            TEXT NOT NULL DEFAULT '',
    job_regime              TEXT NOT NULL DEFAULT '',
    employer_kind           TEXT NOT NULL DEFAULT '',
    -- Occupation group (COR = ISCO-08 codes): the dictionary's code, else the code
    -- most postings with the same canonical title carry, else a prefix from
    -- classify.OCCUPATION_FALLBACK ("Muncitor calificat" is group 7, nothing
    -- finer). Filtered by prefix: ?cor[]=22 is every health professional.
    occ_group               TEXT NOT NULL DEFAULT '',
    -- Doctors' specialties named in the title (classify.MEDICAL_SPECIALTIES).
    med_specialty           TEXT NOT NULL DEFAULT '[]',
    -- 2026-10-18: up to four distinctive facts, rarest first (classify.rank_tags),
    -- and the internal announcement-quality score (classify.quality; NULL without
    -- an extraction). quality_json holds the per-check results.
    tags                    TEXT NOT NULL DEFAULT '[]',
    quality                 INTEGER,
    quality_json            TEXT,
    -- The date after which nobody can apply any more, and therefore the one the
    -- site treats as "active". NOT `expires_at`: that is when the competition
    -- ends, which on a 20-posting sample ran a median of 15 days — up to 52 —
    -- past the day applications closed, so the site was advertising closed
    -- competitions as open. Falls back through the scraped `data_limita_depunere`
    -- to `expires_at`, so it is correct wherever a deadline is known and no
    -- worse than before where none is.
    apply_deadline          TEXT,
    deadline_source         TEXT NOT NULL DEFAULT '',
    -- FIX-05: the one status vocabulary every surface filters on.
    --   confirmed_open  a known submission date (concurs/anunt) still ahead
    --   unconfirmed     only the announcement expiry is known; visibly separate
    --   closed          the application date has passed
    --   unknown         no date anywhere
    -- Cancelled postings never reach this table (the export excludes them).
    application_status      TEXT NOT NULL DEFAULT '',
    -- 2026-11-19 (SALARY-EU-DETAIL, PIPELINE-PROJECT-PAY): a post hired for an EU or PNRR project
    -- is paid at the hourly rate of the project, not by the salary grid. project_hire is set by
    -- classify.project_hire() (funding_kind set AND the text says the post belongs to the project);
    -- the proj_* columns hold the pay the text states (classify.project_pay()): amount, unit
    -- ('ora' | 'luna'), basis ('brut' | 'net' | ''), hours per month and the quoted source.
    project_hire            INTEGER NOT NULL DEFAULT 0,
    proj_pay_amount         REAL,
    proj_pay_unit           TEXT NOT NULL DEFAULT '',
    proj_pay_basis          TEXT NOT NULL DEFAULT '',
    proj_hours_month        REAL,
    proj_pay_quote          TEXT NOT NULL DEFAULT '',
    -- 2026-11-23 (SALARY-EU-CAP): the programme the post names, 'pids' | 'peo' | NULL; set only when project_hire = 1.
    proj_programme          TEXT,
    -- 2026-11-23 (SALARY-GRAD-FOOD, ADR 0008 rule 11): the pay range of the law in force: from the floor
    -- gradation to gradation 5, plus the food allowance. pay_min/pay_max are the TOTAL gross (base + food) of
    -- the low and the high end; the others say how: gradation (NULL for the cap of a local range), food (0 or
    -- 347). All NULL when rule 11 does not apply (salary_pay.pay_range()); the old figure then stays.
    pay_min                 REAL,
    pay_max                 REAL,
    pay_grad_min            INTEGER,
    pay_grad_max            INTEGER,
    pay_food_min            INTEGER,
    pay_food_max            INTEGER,
    -- 2026-11-24: the rule-11 range of the law estimate (total gross), set only when a stated pay gives
    -- pay_min/pay_max; the stated box shows it as the comparison note, on the same basis.
    pay_est_min             REAL,
    pay_est_max             REAL
);

CREATE INDEX idx_jp_employer   ON job_postings(employer_id);
CREATE INDEX idx_jp_judet      ON job_postings(judet_id);
CREATE INDEX idx_jp_locality   ON job_postings(locality);
CREATE INDEX idx_jp_eqf        ON job_postings(v3_eqf_level);
CREATE INDEX idx_jp_expires    ON job_postings(expires_at);
CREATE INDEX idx_jp_deadline   ON job_postings(apply_deadline);
CREATE INDEX idx_jp_duration   ON job_postings(v3_contract_duration);
CREATE INDEX idx_jp_schedule   ON job_postings(v3_schedule);
CREATE INDEX idx_jp_published  ON job_postings(published_at DESC);
CREATE INDEX idx_jp_level      ON job_postings(job_level);
CREATE INDEX idx_jp_family     ON job_postings(inf_profession_family);
CREATE INDEX idx_jp_seniority  ON job_postings(inf_seniority);
CREATE INDEX idx_jp_salary     ON job_postings(sal_min);
CREATE INDEX idx_jp_occupation ON job_postings(occ_canonical);
CREATE INDEX idx_jp_cor        ON job_postings(occ_cor_code);

CREATE TABLE calendar_events (
    id          INTEGER PRIMARY KEY,
    posting_id  INTEGER NOT NULL REFERENCES job_postings(id) ON DELETE CASCADE,
    eveniment   TEXT NOT NULL,
    data        TEXT NOT NULL,
    ora         TEXT
);
CREATE INDEX idx_ce_posting ON calendar_events(posting_id);
CREATE INDEX idx_ce_data    ON calendar_events(data);

-- DATA-04 role read model (posting_roles.py defines every column's meaning).
-- One row per advertised role: a posting whose extraction lists positions[] gets
-- one `decomposed = 1` row per entry (ordinal 1..N, values from that entry only,
-- NULL = unknown, never inherited from the posting); every other posting gets
-- exactly one implicit `decomposed = 0` row (ordinal 0) that copies the posting's
-- flat search columns. The PHP requirement filters (EQF, study level, experience,
-- field, skill, credential) are satisfied by ONE row of this table, which is what
-- stops "university + no experience" matching a posting whose university role
-- needs five years. `role_key` is revision-scoped and NOT stable across source
-- revisions; (posting_id, role_key) identifies a role within one build only.
CREATE TABLE posting_roles (
    posting_id        INTEGER NOT NULL REFERENCES job_postings(id) ON DELETE CASCADE,
    ordinal           INTEGER NOT NULL,
    role_key          TEXT NOT NULL,
    decomposed        INTEGER NOT NULL,
    title             TEXT,
    vacancy_count     INTEGER,
    study_level       TEXT,
    eqf_level         INTEGER,
    isced_fields      TEXT,
    exp_years         REAL,
    exp_in_specialty  INTEGER,
    exp_none_required INTEGER,
    skills            TEXT,
    credentials       TEXT,
    seniority_hint    TEXT,
    source_revision   TEXT,
    role_format       INTEGER NOT NULL,
    -- DATA-STUDIES-NOT: 'text' = the level is stated; 'inferat-ocupatie' = no level
    -- stated, the occupation (COR major group 2) implies it. NULL = unknown or an old export.
    study_level_source TEXT,
    PRIMARY KEY (posting_id, ordinal)
);
CREATE INDEX idx_pr_eqf     ON posting_roles(eqf_level);
CREATE INDEX idx_pr_study   ON posting_roles(study_level);

-- UX-13 source evidence (evidence.py defines every column's meaning). One row per
-- extracted requirement fact of one role: the education block, the experience block,
-- each skill, each credential (role ordinals as in posting_roles; a decomposed
-- posting has rows for its roles only, never for the posting-level blocks).
-- `quote` is the model's own text, NOT the source; `status` says whether it could be
-- located in the posting text now held: verified | unverified | absent (absent says
-- nothing about whether the requirement exists). `part` is `anunt` (the page) or `anexe`
-- (attachments, concatenated: no document and no page number can be derived). `section`
-- is the nearest markdown heading above the match, page text only. `text_hash` is the
-- sha256 of the exact texts the check ran against; `source_revision` is the page hash
-- now held, `extraction_revision` the one the extraction ran against. Additive: PHP
-- reads an export without this table as "no evidence".
CREATE TABLE requirement_evidence (
    posting_id          INTEGER NOT NULL REFERENCES job_postings(id) ON DELETE CASCADE,
    role_key            TEXT NOT NULL,
    ordinal             INTEGER NOT NULL,
    fact_kind           TEXT NOT NULL,
    fact_index          INTEGER NOT NULL,
    fact_label          TEXT NOT NULL,
    basis               TEXT NOT NULL,
    quote               TEXT,
    status              TEXT NOT NULL,
    reason              TEXT,
    part                TEXT,
    section             TEXT,
    occurrences         INTEGER,
    source_revision     TEXT,
    extraction_revision TEXT,
    text_hash           TEXT NOT NULL,
    normalization       TEXT NOT NULL,
    -- The detail page's lookup is `WHERE posting_id = ? ORDER BY ordinal, fact_kind,
    -- fact_index`: this key's prefix serves it, so no separate posting_id index.
    PRIMARY KEY (posting_id, ordinal, fact_kind, fact_index)
);

-- Daily LLM spend, one row per (day, provider, model, prompt version, step, source).
-- Aggregated at export time because the shared host has no Postgres. `day` is the
-- Bucharest calendar day the call ended.
--
-- `source` says how good the number is:
--   ledger  one row per provider API attempt (jobs_llmcall, FIX-10): measured. `calls`
--           counts attempts, retries and repairs included; `cost_usd` sums the calls
--           whose cost is known and `unpriced_calls` counts the rest, which are NOT in
--           it; `postings` is the distinct postings with a valid schema extraction.
--   legacy  an estimate from the variant table, which a re-extraction overwrites, so it
--           forgets every earlier payment for the same posting and has never seen the
--           occupations and infer steps. Only variants created BEFORE the first ledgered
--           call are legacy; later ones are the ledger's, and are not counted twice.
-- The first eight columns are what the page deployed before FIX-10 reads by name.
CREATE TABLE llm_costs (
    day             TEXT NOT NULL,
    provider        TEXT NOT NULL,
    model           TEXT NOT NULL,
    prompt_version  TEXT NOT NULL,
    calls           INTEGER NOT NULL,
    input_tokens    INTEGER NOT NULL,
    output_tokens   INTEGER NOT NULL,
    cost_usd        REAL NOT NULL,
    step            TEXT NOT NULL DEFAULT 'schema',
    source          TEXT NOT NULL DEFAULT 'ledger' CHECK (source IN ('ledger', 'legacy')),
    unpriced_calls  INTEGER NOT NULL DEFAULT 0,
    postings        INTEGER NOT NULL DEFAULT 0,
    PRIMARY KEY (day, provider, model, prompt_version, step, source)
);

-- One row, written last. Lets the deploy verify on the remote that the file that
-- landed is the file this run built, and gives the site a real "generated at"
-- distinct from MAX(last_seen_at), which is when the source was last scraped.
CREATE TABLE build_meta (
    id              INTEGER PRIMARY KEY CHECK (id = 1),
    built_at        TEXT NOT NULL,
    git_sha         TEXT NOT NULL DEFAULT '',
    source_host     TEXT NOT NULL DEFAULT '',
    active_only     INTEGER NOT NULL DEFAULT 0,
    job_postings    INTEGER NOT NULL DEFAULT 0,
    employers       INTEGER NOT NULL DEFAULT 0,
    calendar_events INTEGER NOT NULL DEFAULT 0,
    -- FIX-06 provenance: the pipeline run that built this file, the last real
    -- source observations, and the index-scan completeness. All empty on
    -- legacy builds = unknown, never synthesized from build time.
    run_id                  TEXT NOT NULL DEFAULT '',
    index_checked_at        TEXT,
    index_scan_pages        INTEGER,
    index_scan_complete     INTEGER NOT NULL DEFAULT 0,
    detail_fetched_at_max   TEXT,
    detail_fetched_rows     INTEGER
);

-- PERF-SPLIT: the long texts of a posting, one row per job_postings row. They
-- were columns of job_postings (body ~5 KB, schema_json, sal_json …), so every
-- facet count, a full scan of job_postings, read ~75% dead weight; the list page
-- runs ~40 of those per uncached request. Only the detail page and the feeds read
-- these, by posting_id. `job_postings.has_schema` stands in for the old
-- `schema_json IS NOT NULL` test. PHP shims this table on older exports (db.php).
CREATE TABLE posting_text (
    posting_id        INTEGER PRIMARY KEY REFERENCES job_postings(id) ON DELETE CASCADE,
    body_markdown     TEXT NOT NULL DEFAULT '',
    schema_json       TEXT,
    sal_json          TEXT,
    attachment_meta   TEXT NOT NULL DEFAULT '[]',
    other_links       TEXT NOT NULL DEFAULT '[]',
    detalii_raw       TEXT NOT NULL DEFAULT '',
    v3_bibliography   TEXT NOT NULL DEFAULT '[]'
);

-- UX-03 (D14): postings that left the live slice — expired, or cancelled — in the
-- last 90 days, so a saved or shared link still answers with what the posting was,
-- that it closed, and similar open jobs. A slim record, not the posting: title,
-- employer, place, dates, pay, the first paragraph of the body as `summary`.
-- Never listed, counted or put in a feed or sitemap; the detail page reads it only
-- when the id is not in job_postings. Empty on a full (not --active-only) export,
-- where every posting is in job_postings already.
CREATE TABLE archived_postings (
    id                    INTEGER PRIMARY KEY,
    url                   TEXT NOT NULL,
    title                 TEXT NOT NULL DEFAULT '',
    employer_id           INTEGER,
    employer_name         TEXT NOT NULL DEFAULT '',
    judet_name            TEXT NOT NULL DEFAULT '',
    judet_slug            TEXT NOT NULL DEFAULT '',
    locality              TEXT NOT NULL DEFAULT '',
    published_at          TEXT,
    expires_at            TEXT,
    apply_deadline        TEXT,
    cancelled             INTEGER NOT NULL DEFAULT 0,
    nr_posturi            INTEGER,
    occ_canonical         TEXT NOT NULL DEFAULT '',
    inf_profession_family TEXT NOT NULL DEFAULT '',
    -- Same values, same derivation as job_postings.occ_group / med_specialty:
    -- the weekly chart of a themed page filters the archive by them.
    occ_group             TEXT NOT NULL DEFAULT '',
    med_specialty         TEXT NOT NULL DEFAULT '[]',
    sal_min               REAL,
    sal_max               REAL,
    summary               TEXT NOT NULL DEFAULT ''
);

-- Contentless (content=''): PHP only matches and ranks (bm25), it never reads a
-- column back, so storing a second copy of every body (~60 MB of a 190 MB file)
-- bought nothing.
CREATE VIRTUAL TABLE job_postings_fts USING fts5(
    title,
    employer_name,
    judet_name,
    body_text,
    content='',
    tokenize='unicode61 remove_diacritics 2'
);
""")


def fmt_date(v) -> str | None:
    if v is None:
        return None
    if hasattr(v, "isoformat"):
        return v.isoformat()
    return str(v)


def export(pg, con: sqlite3.Connection, active_only: bool = False):
    cur = pg.cursor()
    # Status comparisons use the Bucharest calendar day, like every other
    # day-boundary in the pipeline.
    today = datetime.now(BUCHAREST).date().isoformat()

    print("Exporting judete...", end=" ", flush=True)
    cur.execute("SELECT id, name, slug FROM jobs_judet ORDER BY id")
    rows = cur.fetchall()
    con.executemany("INSERT INTO judete(id, name, slug) VALUES (?,?,?)",
                    [(r["id"], r["name"], r["slug"]) for r in rows])
    print(f"{len(rows)} rows")

    print("Exporting employers...", end=" ", flush=True)
    cur.execute("SELECT id, name, slug FROM jobs_employer ORDER BY id")
    rows = cur.fetchall()
    con.executemany("INSERT INTO employers(id, name, slug) VALUES (?,?,?)",
                    [(r["id"], r["name"], r["slug"]) for r in rows])
    print(f"{len(rows)} rows")

    # "Active" means open *and* not withdrawn. A cancelled competition keeps the
    # real dates on its detail page, so filtering on expires_at alone republishes
    # it as an open job — see docs/activity-log.md, 2026-09-08.
    active_filter = (
        f"WHERE {LIVE_SQL}" if active_only else ""
    )
    occ_majority = _occupation_majority(cur)
    cur.execute("SELECT posting_id, COUNT(*) AS n FROM jobs_calendarevent GROUP BY posting_id")
    cal_counts = {r["posting_id"]: r["n"] for r in cur.fetchall()}
    tag_cands: dict = {}
    label = "active " if active_only else ""
    print(f"Exporting {label}job_postings...", end=" ", flush=True)
    cur.execute(f"""
        SELECT
            jp.id, jp.url, jp.title,
            jp.employer_id,
            e.name AS employer_name,
            jp.judet_id,
            COALESCE(j.name, '') AS judet_name,
            COALESCE(j.slug, '') AS judet_slug,
            jp.locality,
            jp.detalii_raw, jp.published_at, jp.expires_at, jp.tip,
            jp.job_level, jp.job_type, jp.employer_category, jp.categorie,
            jp.announcement_url, jp.body_markdown, jp.nr_posturi,
            -- Read only to locate evidence quotes (UX-13); never written to job_postings.
            -- A posting with no extraction has no quotes, so its attachments (most of the
            -- bytes) are not even fetched.
            CASE WHEN jp.schema_json IS NOT NULL THEN jp.attachment_text END AS attachment_text,
            jp.contact_phone, jp.contact_email, jp.contact_person,
            jp.data_limita_depunere, jp.data_proba_scrisa,
            jp.data_interviu, jp.data_rezultate_finale,
            jp.created_at, jp.updated_at, jp.last_seen_at,
            jp.detail_fetched_at, jp.detail_content_hash,
            jp.other_links::text AS other_links,
            jp.attachment_meta::text AS attachment_meta,
            jp.inferred::text AS inferred,
            jp.schema_json::text AS schema_json,
            jp.schema_source_revision, jp.schema_prompt_version,
            jp.salary_estimate::text AS salary_estimate,
            COALESCE(o.canonical, '')        AS occ_canonical,
            COALESCE(o.cor_code, '')         AS occ_cor_code,
            COALESCE(o.isco_group, '')       AS occ_isco_group,
            COALESCE(o.match_confidence, '') AS occ_confidence
        FROM jobs_jobposting jp
        JOIN jobs_employer e ON e.id = jp.employer_id
        LEFT JOIN jobs_judet j ON j.id = jp.judet_id
        LEFT JOIN jobs_occupation o ON o.id = jp.occupation_id
        {active_filter}
        ORDER BY jp.id
    """)

    rows_cur = cur
    batch = []
    role_batch = []
    evidence_batch = []
    total = 0
    decomposed_postings = 0
    for r in rows_cur:
        inferred = {}
        try:
            inferred = json.loads(r["inferred"] or "{}")
        except (json.JSONDecodeError, TypeError):
            pass

        v3 = _v3_columns(r["schema_json"])
        v4 = _v4_columns(r["schema_json"])
        v5 = _v5_columns(r["schema_json"])
        est = _salary_columns(r["salary_estimate"])
        deadline = _apply_deadline(v4["application_deadline"],
                                   r["data_limita_depunere"], r["expires_at"], r["published_at"])
        text = (r["body_markdown"] or "") + "\n" + (r.get("attachment_text") or "")
        work_mode = classify.work_mode(text)
        funding_kind = classify.eu_funding(text) or (
            v4["funding_source"] if v4["funding_source"] != "nespecificat" else "")

        # SALARY-EU-DETAIL: the pay of a project-hired post is read from the same text.
        hire = classify.project_hire(text, funding_kind)
        pay = classify.project_pay(text) if hire else None
        proj = (1 if hire else 0,
                pay["amount"] if pay else None, pay["unit"] if pay else "",
                pay["basis"] if pay else "", pay["hours_per_month"] if pay else None,
                pay["quote"] if pay else "",
                classify.project_programme(text) if hire else None)

        anomaly_flags = inferred.get("anomaly_flags") or []
        requires_computer = inferred.get("requires_computer")
        if requires_computer is True:
            req_comp = 1
        elif requires_computer is False:
            req_comp = 0
        else:
            req_comp = None

        # DATA-04: the role rows. The posting-level search values are the ones this
        # very loop writes to job_postings, so an undecomposed posting's implicit
        # role cannot drift from its flat columns.
        try:
            schema = json.loads(r["schema_json"]) if r["schema_json"] else None
        except (json.JSONDecodeError, TypeError):
            schema = None
        roles = posting_roles.role_rows({
            "schema_source_revision": r["schema_source_revision"],
            "inf_studies_required": inferred.get("studies_required"),
            "title": r["title"],
            "doctorate_in_text": posting_roles.mentions_doctorate(r["body_markdown"], r.get("attachment_text")),
            "occ_cor_code": r["occ_cor_code"] or r["occ_isco_group"],
            "inf_experience_years": inferred.get("experience_years"),
            "v3_eqf_level": v3["eqf_level"],
            "v3_isced_fields": v3["isced_fields"],
            "v3_skills": v3["skills"],
            "v3_credentials": v3["credentials"],
            "v3_seniority_hint": v3["seniority_hint"],
        }, schema)
        decomposed_postings += 1 if roles[0]["decomposed"] else 0
        for role in roles:
            role_batch.append((r["id"],) + tuple(role[c] for c in posting_roles.ROLE_COLUMNS))

        # UX-13: where each extracted requirement's quote sits in the text we hold. The
        # attachments are only an input to the check (the key is absent on a fake cursor).
        for ev in evidence.evidence_rows({
            "id": r["id"],
            "detail_content_hash": r["detail_content_hash"],
            "schema_source_revision": r["schema_source_revision"],
        }, schema, roles, r["body_markdown"], r.get("attachment_text")):
            evidence_batch.append(tuple(ev[c] for c in evidence.ROW_COLUMNS))

        q = classify.quality({
            "schema": schema, "body": r["body_markdown"], "contact_phone": r["contact_phone"],
            "contact_email": r["contact_email"], "published_at": fmt_date(r["published_at"]),
            "apply_deadline": deadline["date"], "deadline_source": deadline["source"],
            "inf_salary_min": _stated_salary(inferred)[0], "v3_contract_duration": v3["contract_duration"],
            "v3_schedule": v3["schedule"], "calendar_events": cal_counts.get(r["id"], 0),
            "attachment_meta": json.loads(r["attachment_meta"] or "[]"),
        })
        role_skills = []
        for role in roles:
            for sk in json.loads(role.get("skills") or "[]"):
                if sk not in role_skills:
                    role_skills.append(sk)
        tag_cands[r["id"]] = classify.tag_candidates({
            "job_type": r["job_type"], "job_level": r["job_level"],
            "job_regime": classify.regime(r["title"], r["body_markdown"]),
            "work_mode": work_mode, "funding_kind": funding_kind,
            "v3_schedule": v3["schedule"], "v3_shift_work": v3["shift_work"],
            "v3_contract_duration": v3["contract_duration"],
            "v5_end_date": v5["end_date"], "v5_fte": v5["fte"], "v5_recruitment_kind": v5["recruitment_kind"],
            "v5_post_status": v5["post_status"], "v5_channels": v5["channels"],
            "inf_experience_years": inferred.get("experience_years"),
            "inf_studies_required": inferred.get("studies_required"),
            "v3_credentials": v3["credentials"], "v3_languages": v3["languages"],
            "med_specialty": json.dumps(classify.medical_specialties(r["title"])),
            "skills": role_skills or json.loads(v3["skills"] or "[]"), "nr_posturi": r["nr_posturi"],
        })
        batch.append((
            r["id"], r["url"], r["title"] or "",
            r["employer_id"], r["employer_name"],
            r["judet_id"], r["judet_name"], r["judet_slug"],
            r["locality"] or "",
            r["detalii_raw"] or "",
            fmt_date(r["published_at"]), fmt_date(r["expires_at"]),
            r["tip"] or "",
            r["job_level"] or "", r["job_type"] or "",
            r["employer_category"] or "", r["categorie"] or "",
            r["announcement_url"] or "", r["body_markdown"] or "",
            r["nr_posturi"],
            r["contact_phone"] or "", r["contact_email"] or "", r["contact_person"] or "",
            fmt_date(r["data_limita_depunere"]), fmt_date(r["data_proba_scrisa"]),
            fmt_date(r["data_interviu"]), fmt_date(r["data_rezultate_finale"]),
            fmt_date(r["created_at"]), fmt_date(r["updated_at"]), fmt_date(r["last_seen_at"]),
            fmt_date(r["detail_fetched_at"]), r["detail_content_hash"] or "",
            r["other_links"] or "[]",
            r["attachment_meta"] or "[]",
            r["inferred"] or "{}",
            r["schema_json"],
            r["schema_source_revision"] or "", r["schema_prompt_version"] or "",
            v3["eqf_level"], v3["study_level"], v3["isced_fields"], v3["study_labels"],
            v3["skills"], v3["languages"], v3["credentials"],
            v3["policy_domains"], v3["exam_stages"], v3["positions"],
            v3["contract_duration"], v3["schedule"], v3["hours_per_week"],
            v3["shift_work"], v3["remote_mode"], v3["seniority_hint"], v3["bibliography"],
            inferred.get("profession_family"),
            inferred.get("seniority"),
            json.dumps(anomaly_flags, ensure_ascii=False),
            inferred.get("work_type"),
            1 if work_mode else 0,   # was inferred.remote_eligible: see work_mode
            req_comp,
            inferred.get("experience_years"),
            inferred.get("studies_required"),
            *_stated_salary(inferred),
            r["occ_canonical"], r["occ_cor_code"], r["occ_isco_group"], r["occ_confidence"],
            est["min"], est["max"], est["confidence"], est["variant"], est["baza"],
            est["draft_min"], est["draft_max"], r["salary_estimate"],
            v4["funding_source"], v4["funding_programme"],
            v4["employer_sector"], v4["parent_institution"], v4["application_deadline"],
            v5["recruitment_kind"], v5["internal_only"], v5["vacancies_total"], v5["fte"],
            v5["post_status"], v5["end_date"], v5["channels"], v5["work_localities"],
            work_mode, funding_kind,
            classify.regime(r["title"], r["body_markdown"]),
            classify.employer_kind(r["employer_name"]),
            r["occ_isco_group"] or occ_majority.get(r["occ_canonical"])
                or classify.occupation_fallback(r["occ_canonical"], r["title"]),
            json.dumps(classify.medical_specialties(r["title"]), ensure_ascii=False),
            None if q is None else q["score"],
            None if q is None else json.dumps(q["checks"]),
            deadline["date"], deadline["source"],
            _application_status(deadline, today),
            *proj,
            *((None,) * 8 if hire else _pay_range_columns(
                inferred, r["salary_estimate"])),
        ))
        total += 1
        if len(batch) >= 500:
            _insert_postings(con, batch)
            _insert_roles(con, role_batch)
            _insert_evidence(con, evidence_batch)
            batch, role_batch, evidence_batch = [], [], []
            print(".", end="", flush=True)

    if batch:
        _insert_postings(con, batch)
        _insert_roles(con, role_batch)
        _insert_evidence(con, evidence_batch)
    print(f" {total} rows")
    # 2026-10-18: distinctive tags need the whole slice (rarity), so they are set last.
    ranked = classify.rank_tags(tag_cands)
    con.executemany("UPDATE job_postings SET tags = ? WHERE id = ?",
                    [(json.dumps(t, ensure_ascii=False), pid) for pid, t in ranked.items() if t])
    # Coverage, not a target: how many postings carry a real per-role decomposition.
    roles_total = con.execute("SELECT COUNT(*) FROM posting_roles").fetchone()[0]
    print(f"  posting_roles: {roles_total} rows; {decomposed_postings} of {total} postings "
          f"decomposed into roles, {total - decomposed_postings} carry one implicit row")
    # Coverage of the source-evidence check, with denominators (UX-13). "absent" is a missing
    # quote, not a missing requirement; "unverified" is a quote that could not be located.
    counts = [tuple(c) for c in con.execute(
        "SELECT fact_kind, status, reason, COUNT(*) FROM requirement_evidence "
        "GROUP BY fact_kind, status, reason")]
    print(f"  requirement_evidence: {sum(c[3] for c in counts)} rows")
    for line in evidence.coverage_lines(counts):
        print(line)

    print("Exporting calendar_events...", end=" ", flush=True)
    ce_filter = (
        "WHERE posting_id IN (SELECT id FROM jobs_jobposting "
        f"jp WHERE {LIVE_SQL})"
        if active_only else ""
    )
    cur.execute(f"""
        SELECT id, posting_id, eveniment, data, ora
        FROM jobs_calendarevent
        {ce_filter}
        ORDER BY id
    """)
    rows = cur.fetchall()
    con.executemany(
        "INSERT INTO calendar_events(id, posting_id, eveniment, data, ora) VALUES (?,?,?,?,?)",
        [(r["id"], r["posting_id"], r["eveniment"], fmt_date(r["data"]),
          str(r["ora"])[:5] if r["ora"] else None) for r in rows]
    )
    print(f"{len(rows)} rows")

    print("Building FTS5 index...", end=" ", flush=True)
    con.execute("""
        INSERT INTO job_postings_fts(rowid, title, employer_name, judet_name, body_text)
        SELECT id, title, employer_name, TRIM(locality || ' ' || judet_name),
               -- The body, plus two things worth finding that are not in it.
               -- `occ_canonical` makes a search for "îngrijitor" match a posting
               -- titled "ÎNGRIJITOARE"; the bibliography themes make "achiziții
               -- publice" find the competitions that actually examine on it,
               -- which is usually the reason someone searches for a subject.
               -- FTS5's unicode61 tokeniser treats the JSON punctuation as
               -- separators, so the array needs no unpacking.
               COALESCE(body_markdown, '') || ' ' ||
               COALESCE(occ_canonical, '') || ' ' ||
               COALESCE(v3_bibliography, '')
        FROM job_postings
    """)
    print("done")

    split_posting_text(con)

    export_llm_costs(cur, con)
    export_publication_monthly(cur, con)
    if export_salary_estimator(con):
        export_salary_titles(con)
        export_salary_ins_context(con)
    export_declared_institutions(cur, con)
    export_employer_org(con)
    export_salary_limits(con)
    if active_only:
        export_archive(cur, con)

    # Source-freshness aggregates for build_meta, over the SAME slice the
    # export just wrote — MAX(detail_fetched_at) is the last real successful
    # detail retrieval, never an import/build date (FIX-03/FIX-06).
    cur.execute(f"""
        SELECT MAX(jp.detail_fetched_at) AS max_fetched,
               COUNT(jp.detail_fetched_at) AS fetched_rows
        FROM jobs_jobposting jp {active_filter}
    """)
    agg = cur.fetchone()
    write_build_meta(
        con,
        active_only=active_only,
        run_id=os.environ.get("POSTURI_RUN_ID", ""),
        detail_fetched_at_max=(agg["max_fetched"].isoformat(timespec="seconds")
                               if agg["max_fetched"] else None),
        detail_fetched_rows=agg["fetched_rows"] or 0,
    )


#: Columns moved from job_postings to posting_text (PERF-SPLIT), in table order.
TEXT_COLUMNS = ("body_markdown", "schema_json", "sal_json", "attachment_meta",
                "other_links", "detalii_raw", "v3_bibliography")


def split_posting_text(con: sqlite3.Connection) -> None:
    """Move the long texts out of job_postings once everything that reads them ran.

    The rows are written whole (the insert, the FTS body) and then split here, so the
    export code above stays one row = one posting. DROP COLUMN rewrites the table;
    the VACUUM at the end of main() compacts what that leaves behind.
    """
    print("Splitting posting texts...", end=" ", flush=True)
    cols = ", ".join(TEXT_COLUMNS)
    con.execute(f"INSERT INTO posting_text(posting_id, {cols}) SELECT id, {cols} FROM job_postings")
    con.execute("ALTER TABLE job_postings ADD COLUMN has_schema INTEGER NOT NULL DEFAULT 0")
    con.execute("UPDATE job_postings SET has_schema = (schema_json IS NOT NULL)")
    for c in TEXT_COLUMNS:
        con.execute(f"ALTER TABLE job_postings DROP COLUMN {c}")
    print("done")


#: UX-03: how long a posting that left the live slice keeps its archived page.
#: The live slice: open by its expiry, or — 2026-10-17 — with no expiry at all
#: but still listed by the source in the last few days. A posting whose detail
#: page was never parsed has no expires_at; `>= CURRENT_DATE` is NULL for it, so
#: it fell out of both the live slice and the archive without a trace (123 open
#: postings on the VPS). It now shows as "Termen neprecizat" until its dates arrive.
LIVE_SQL = ("(jp.expires_at >= CURRENT_DATE OR (jp.expires_at IS NULL AND "
            "jp.last_seen_at >= CURRENT_DATE - INTERVAL '3 days')) AND NOT jp.cancelled")
ARCHIVE_DAYS = 90


def _summary(body: str | None, limit: int = 600) -> str:
    """The posting's opening, whole paragraphs up to about `limit` characters."""
    out = ""
    for para in (body or "").split("\n\n"):
        para = para.strip()
        if not para:
            continue
        if out and len(out) + len(para) > limit:
            break
        out = (out + "\n\n" + para) if out else para
        if len(out) >= limit:
            break
    return out[:limit + 200]


def export_archive(cur, con: sqlite3.Connection) -> None:
    """UX-03 (D14): the slim records of postings that left the live slice.

    The complement of the active filter in export(), bounded to ARCHIVE_DAYS: an
    expiry in the last 90 days, or a cancellation whose expiry is not older than
    that (a cancelled posting has no cancellation date of its own).
    """
    print("Exporting archived_postings...", end=" ", flush=True)
    occ_majority = _occupation_majority(cur)
    cur.execute(f"""
        SELECT jp.id, jp.url, jp.title, jp.employer_id, e.name AS employer_name,
               COALESCE(j.name, '') AS judet_name, COALESCE(j.slug, '') AS judet_slug,
               jp.locality, jp.published_at, jp.expires_at, jp.data_limita_depunere,
               jp.cancelled, jp.nr_posturi, jp.body_markdown,
               jp.schema_json::text AS schema_json, jp.inferred::text AS inferred,
               jp.salary_estimate::text AS salary_estimate,
               COALESCE(o.canonical, '') AS occ_canonical,
               COALESCE(o.isco_group, '') AS occ_isco_group
        FROM jobs_jobposting jp
        JOIN jobs_employer e ON e.id = jp.employer_id
        LEFT JOIN jobs_judet j ON j.id = jp.judet_id
        LEFT JOIN jobs_occupation o ON o.id = jp.occupation_id
        WHERE NOT ({LIVE_SQL})
          AND jp.expires_at >= CURRENT_DATE - INTERVAL '{ARCHIVE_DAYS} days'
        ORDER BY jp.id
    """)
    rows = []
    for r in cur:
        try:
            inferred = json.loads(r["inferred"] or "{}")
        except (json.JSONDecodeError, TypeError):
            inferred = {}
        v4 = _v4_columns(r["schema_json"])
        est = _salary_columns(r["salary_estimate"])
        deadline = _apply_deadline(v4["application_deadline"], r["data_limita_depunere"], r["expires_at"],
                                   r["published_at"])
        rows.append((
            r["id"], r["url"], r["title"] or "", r["employer_id"], r["employer_name"] or "",
            r["judet_name"], r["judet_slug"], r["locality"] or "",
            fmt_date(r["published_at"]), fmt_date(r["expires_at"]), deadline["date"],
            1 if r["cancelled"] else 0, r["nr_posturi"], r["occ_canonical"],
            inferred.get("profession_family") or "",
            r["occ_isco_group"] or occ_majority.get(r["occ_canonical"])
                or classify.occupation_fallback(r["occ_canonical"], r["title"]),
            json.dumps(classify.medical_specialties(r["title"]), ensure_ascii=False),
            est["min"], est["max"], _summary(r["body_markdown"]),
        ))
    con.executemany(
        "INSERT INTO archived_postings(id, url, title, employer_id, employer_name, judet_name, "
        "judet_slug, locality, published_at, expires_at, apply_deadline, cancelled, nr_posturi, "
        "occ_canonical, inf_profession_family, occ_group, med_specialty, sal_min, sal_max, summary) "
        "VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)", rows)
    print(f"{len(rows)} rows")


def export_llm_costs(cur, con: sqlite3.Connection) -> None:
    """Build `llm_costs`: the call ledger, plus the variant estimate from before it.

    Reads Postgres directly, so it covers all history whatever `--active-only` does to
    `job_postings`. Choices that matter:

    * The day is converted to Bucharest explicitly. The export pins its own session
      zone, but anything else handing us a cursor (Django's is UTC) would otherwise
      push the 18:33 cron run's late-evening rows onto the wrong date.
    * Ledger amounts are the ones stored at call time; nothing is re-priced. A call
      with no cost is counted (`unpriced_calls`) but is not in `cost_usd`: NULL means
      the provider returned no usage, not that the call was free.
    * The two sources never overlap. The ledger starts at its first call; a variant
      created at or after that moment records spend the ledger already has, so only
      earlier variants are exported, labelled `legacy`.
    """
    print("Exporting llm_costs...", end=" ", flush=True)
    cur.execute("SELECT MIN(started_at) AS since FROM jobs_llmcall")
    first = cur.fetchone()
    ledger_since = first["since"] if first else None      # None while the ledger is empty

    cur.execute("""
        SELECT (ended_at AT TIME ZONE 'Europe/Bucharest')::date AS day,
               provider, model, prompt_version, step,
               COUNT(*)                          AS calls,
               COALESCE(SUM(input_tokens), 0)    AS input_tokens,
               COALESCE(SUM(output_tokens), 0)   AS output_tokens,
               COALESCE(SUM(cost_usd), 0)        AS cost_usd,
               COUNT(*) FILTER (WHERE cost_usd IS NULL) AS unpriced_calls,
               COUNT(DISTINCT posting_id) FILTER (WHERE step = 'schema' AND outcome = 'ok') AS postings
        FROM jobs_llmcall
        GROUP BY 1, 2, 3, 4, 5
        ORDER BY 1, 2, 3, 4, 5
    """)
    ledger = [(fmt_date(r["day"]), r["provider"], r["model"], r["prompt_version"],
               r["calls"], int(r["input_tokens"]), int(r["output_tokens"]),
               float(r["cost_usd"]), r["step"], "ledger", r["unpriced_calls"], r["postings"])
              for r in cur.fetchall()]

    cur.execute("""
        SELECT (created_at AT TIME ZONE 'Europe/Bucharest')::date AS day,
               provider, model, prompt_version,
               COUNT(*)                          AS calls,
               COALESCE(SUM(input_tokens), 0)    AS input_tokens,
               COALESCE(SUM(output_tokens), 0)   AS output_tokens,
               SUM(cost_usd)                     AS cost_usd
        FROM jobs_jobpostingschemavariant
        WHERE cost_usd IS NOT NULL
          AND (%(since)s::timestamptz IS NULL OR created_at < %(since)s::timestamptz)
        GROUP BY 1, 2, 3, 4
        ORDER BY 1, 2, 3, 4
    """, {"since": ledger_since})
    legacy = [(fmt_date(r["day"]), r["provider"], r["model"], r["prompt_version"],
               r["calls"], int(r["input_tokens"]), int(r["output_tokens"]),
               float(r["cost_usd"]), "schema", "legacy", 0, r["calls"])
              for r in cur.fetchall()]

    con.executemany(
        "INSERT INTO llm_costs(day, provider, model, prompt_version, calls, input_tokens, "
        "output_tokens, cost_usd, step, source, unpriced_calls, postings) "
        "VALUES (?,?,?,?,?,?,?,?,?,?,?,?)", legacy + ledger)
    print(f"{len(legacy)} legacy + {len(ledger)} ledger rows")


PUBLICATION_AGG_VERSION = 1

PUBLICATION_MONTHLY_DDL = """
DROP TABLE IF EXISTS publication_monthly;
-- FIX-09: how many announcements the SOURCE PUBLISHED in each month, counted over every
-- row of jobs_jobposting, whatever --active-only left in job_postings. Deleting expired
-- rows from this file therefore never changes these numbers. Contract (agg_version 1):
--   month        'YYYY-MM' of JobPosting.published_at ("publicat_in"). That is a calendar
--                DATE the source prints in local time, so no time-zone conversion applies
--                and a posting dated 30 Sep is September in any session zone. 'unknown' =
--                published_at IS NULL (a missing date is a row of its own, never dropped,
--                never guessed from first_seen/created_at).
--   judet_id     jobs_judet.id, the same stable id as judete.id in this file; 0 = the
--                posting has no county.
--   postings     announcements (rows), cancelled ones INCLUDED, unknown dates included.
--                Not distinct jobs: a repost is a second row. SUM(postings) = every
--                announcement ever scraped into the database, the denominator of every
--                historical figure.
--   cancelled    the subset of `postings` the source marks cancelled (net intake of
--                announcements that went ahead = postings - cancelled).
-- Window: first scrape to the build (build_meta.built_at); earlier months are only as
-- complete as the scraper's history, so the earliest months are partial. This is intake
-- per month, NOT how many jobs were open on a past date (that needs observations).
CREATE TABLE publication_monthly (
    agg_version INTEGER NOT NULL,
    month       TEXT    NOT NULL,
    judet_id    INTEGER NOT NULL DEFAULT 0,
    postings    INTEGER NOT NULL,
    cancelled   INTEGER NOT NULL DEFAULT 0,
    PRIMARY KEY (month, judet_id)
) WITHOUT ROWID;
"""


def export_publication_monthly(cur, con: sqlite3.Connection) -> None:
    """Build `publication_monthly` straight from Postgres (see PUBLICATION_MONTHLY_DDL)."""
    print("Exporting publication_monthly...", end=" ", flush=True)
    con.executescript(PUBLICATION_MONTHLY_DDL)
    cur.execute("""
        SELECT COALESCE(to_char(published_at, 'YYYY-MM'), 'unknown') AS month,
               COALESCE(judet_id, 0)                                 AS judet_id,
               COUNT(*)                                              AS postings,
               COUNT(*) FILTER (WHERE cancelled)                     AS cancelled
        FROM jobs_jobposting
        GROUP BY 1, 2
        ORDER BY 1, 2
    """)
    rows = [(PUBLICATION_AGG_VERSION, r["month"], r["judet_id"], r["postings"], r["cancelled"])
            for r in cur.fetchall()]
    con.executemany(
        "INSERT INTO publication_monthly(agg_version, month, judet_id, postings, cancelled) "
        "VALUES (?,?,?,?,?)", rows)
    print(f"{len(rows)} rows, {sum(r[3] for r in rows)} announcements")


SALARY_ESTIMATOR_DDL = """
DROP TABLE IF EXISTS salary_grid_rows;
DROP TABLE IF EXISTS salary_grid_pay;
DROP TABLE IF EXISTS salary_grid_link;
DROP TABLE IF EXISTS salary_cap;
DROP TABLE IF EXISTS salary_param;
-- The salary estimator page (/estimator-salariu/). Python computes, PHP looks up: the pay
-- formula lives in salary_grid.Grid.row_pay() and nowhere else (ADR 0008).
--   salary_grid_rows  one row per grid row of both versions. `ref` is GridRow.ref; a ref that
--                     repeats in one version (one source row, two study levels) gets `#2`, `#3`. `version` is the law grid
--                     (salary_grid.LAW_VERSION) or the draft variant; `sectiune` is the last
--                     segment of the source heading; `cautare` is the accent-free search text
--                     (salary_grid.norm() of the name and its synonyms).
--   salary_grid_pay   the gross pay of a row at gradation 0-5. The law's minimum-wage floor
--                     applies on the export date.
--   salary_grid_link  a draft row and the law rows of the same annex that
--                     selector_for_law() + Grid.select() give.
--   salary_cap        the Art. 11 alin. (4) cap per type and population of a local unit.
--   salary_param      key -> JSON: versions, gradations, minimum wage, link coverage.
CREATE TABLE salary_grid_rows (
    version             TEXT NOT NULL,
    ref                 TEXT NOT NULL,
    anexa               TEXT NOT NULL,
    sectiune            TEXT NOT NULL DEFAULT '',
    functie             TEXT NOT NULL,
    sinonime            TEXT NOT NULL DEFAULT '',
    regim               TEXT NOT NULL DEFAULT '',
    tip_post            TEXT NOT NULL DEFAULT '',
    nivel_administrativ TEXT NOT NULL DEFAULT '',
    banda_populatie     TEXT NOT NULL DEFAULT '',
    grad_treapta        TEXT NOT NULL DEFAULT '',
    studii              TEXT NOT NULL DEFAULT '',
    tip_unitate         TEXT NOT NULL DEFAULT '',
    act_sursa           TEXT NOT NULL DEFAULT '',
    needs_review        INTEGER NOT NULL DEFAULT 0,
    cautare             TEXT NOT NULL DEFAULT '',
    PRIMARY KEY (version, ref)
);
CREATE INDEX idx_salary_rows_fn ON salary_grid_rows(version, anexa, functie);
CREATE TABLE salary_grid_pay (
    version  TEXT NOT NULL,
    ref      TEXT NOT NULL,
    gradatie INTEGER NOT NULL,
    lei_min  INTEGER NOT NULL,
    lei_max  INTEGER NOT NULL,
    -- Anexa VI only (post pay + rank pay, ADR 0008 rule 10); NULL for every other row.
    lei_functie_min INTEGER,
    lei_functie_max INTEGER,
    lei_grad_min    INTEGER,
    lei_grad_max    INTEGER,
    PRIMARY KEY (version, ref, gradatie)
) WITHOUT ROWID;
CREATE TABLE salary_grid_link (
    law_ref   TEXT NOT NULL,
    draft_ref TEXT NOT NULL,
    PRIMARY KEY (law_ref, draft_ref)
) WITHOUT ROWID;
CREATE INDEX idx_salary_link_draft ON salary_grid_link(draft_ref);
CREATE TABLE salary_cap (
    id               INTEGER PRIMARY KEY,
    tip_unitate      TEXT NOT NULL,
    populatie_min    INTEGER,
    populatie_max    INTEGER,
    plafon_maxim_lei INTEGER NOT NULL
);
CREATE TABLE salary_param (
    key   TEXT PRIMARY KEY,
    value TEXT NOT NULL
) WITHOUT ROWID;
"""


def _draft_selector(row) -> dict:
    """The selector of one draft row, in grid vocabulary (what `Grid.select()` reads)."""
    return {"functie": row.functie, "cod": row.cod, "anexa": row.anexa, "regim": row.regim,
            "tip_post": row.tip_post, "nivel_administrativ": row.nivel_administrativ,
            "grad_treapta": row.grad_treapta, "studii": row.studii}


def salary_refs(grid) -> dict[int, str]:
    """`id(row) -> ref` for a grid. `GridRow.ref` repeats when one source row holds two study
    levels (75 law refs, for example `L153-t64!12` for PL and for M). The first row keeps the
    plain ref, so a ref in `sal_json` finds it; the next ones get `#2`, `#3`."""
    seen: dict[str, int] = {}
    out = {}
    for r in grid.rows:
        seen[r.ref] = seen.get(r.ref, 0) + 1
        out[id(r)] = r.ref if seen[r.ref] == 1 else f"{r.ref}#{seen[r.ref]}"
    return out


def salary_links(law, draft) -> list[tuple[str, str]]:
    """`(law_ref, draft_ref)`: the law rows that each draft row maps to, in the same annex.

    The annex filter keeps a draft-only annex (VI, VII, IX) from matching a law row of
    another annex by name alone: the estimator then says "no law grid" for it.
    """
    law_refs, draft_refs = salary_refs(law), salary_refs(draft)
    links = set()
    for r in draft.rows:
        for lr in law.select(salary_grid.selector_for_law(_draft_selector(r), draft)):
            if lr.anexa == r.anexa:
                links.add((law_refs[id(lr)], draft_refs[id(r)]))
    return sorted(links)


def export_salary_estimator(con: sqlite3.Connection, today=None) -> dict | None:
    """Write the tables of the estimator page (see SALARY_ESTIMATOR_DDL). Returns the coverage.

    A checkout without `data/salarii/` skips the tables; the page then says that the
    estimator is not available.
    """
    print("Exporting the salary estimator tables...", end=" ", flush=True)
    today = today or datetime.now(ZoneInfo("Europe/Bucharest")).date()
    try:
        law = salary_grid.load_grid(salary_grid.LAW_VERSION)
        draft = salary_grid.load_grid(salary_grid.DEFAULT_VERSION)
    except (FileNotFoundError, ValueError) as exc:
        print(f"skipped ({exc})")
        return None
    con.executescript(SALARY_ESTIMATOR_DDL)

    rows, pay = [], []
    for grid in (law, draft):
        refs = salary_refs(grid)
        for r in grid.rows:
            ref = refs[id(r)]
            section = r.sectiune.split(" / ")[-1].strip()[:160]
            rows.append((grid.version, ref, r.anexa, section, r.functie, " | ".join(r.sinonime),
                         r.regim, r.tip_post, r.nivel_administrativ, r.banda_populatie,
                         r.grad_treapta, r.studii, r.tip_unitate, r.act_sursa, int(r.needs_review),
                         salary_grid.norm(" ".join((r.functie,) + r.sinonime))))
            for g in range(6):
                lo, hi = grid.row_pay(r, g, today)
                parts = grid.row_parts(r, g, today)
                pay.append((grid.version, ref, g, lo, hi)
                           + ((parts[0][0], parts[0][1], parts[1][0], parts[1][1]) if parts
                              else (None, None, None, None)))
    con.executemany("INSERT INTO salary_grid_rows VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)", rows)
    con.executemany("INSERT INTO salary_grid_pay VALUES (?,?,?,?,?,?,?,?,?)", pay)

    links = salary_links(law, draft)
    con.executemany("INSERT INTO salary_grid_link VALUES (?,?)", links)
    coverage = {
        "law_rows": len(law.rows), "law_with_draft": len({a for a, _ in links}),
        "draft_rows": len(draft.rows), "draft_with_law": len({b for _, b in links}),
        "pairs": len(links),
    }

    caps = [(i, c["tip_unitate"], int(c["populatie_min"]) if c["populatie_min"] else None,
             int(c["populatie_max"]) if c["populatie_max"] else None, int(float(c["plafon_maxim_lei"])))
            for i, c in enumerate(law.plafon, start=1)]
    con.executemany("INSERT INTO salary_cap VALUES (?,?,?,?,?)", caps)

    def variant(grid) -> dict:
        v = grid.variant
        return {"version": v.id, "eticheta": v.eticheta,
                "valoare_referinta_lei": v.valoare_referinta_lei, "status_juridic": v.status_juridic}

    steps = [m for m in law.params.get("salariu_minim_brut", []) if m["de_la"] <= today.isoformat()]
    floor = max(steps, key=lambda m: m["de_la"]) if steps else None
    params = {
        "law": variant(law), "draft": variant(draft),
        "gradatii": law.params["gradatii"]["niveluri"],
        "salariu_minim": {"lei": floor["lei"], "de_la": floor["de_la"], "act": floor["act"]} if floor else None,
        "exported_on": today.isoformat(),
        "link": coverage,
    }
    con.executemany("INSERT INTO salary_param VALUES (?,?)",
                    [(k, json.dumps(v, ensure_ascii=False)) for k, v in params.items()])
    print(f"{len(rows)} rows, {len(pay)} pay figures, {len(links)} links "
          f"(law {coverage['law_with_draft']}/{coverage['law_rows']}, "
          f"draft {coverage['draft_with_law']}/{coverage['draft_rows']}), {len(caps)} caps")
    return coverage


SALARY_LIMITS_DDL = """
DROP TABLE IF EXISTS salary_limits;
-- The numbers of /despre/#ce-nu-stim (SALARY-LABELS-LIMITS): the coverage of the estimate and the
-- median gap between the draft figure and the law in force. Computed here, from this file, so the
-- page never types a number. key -> JSON.
CREATE TABLE salary_limits (
    key   TEXT PRIMARY KEY,
    value TEXT NOT NULL
) WITHOUT ROWID;
"""


def salary_limits(rows) -> dict:
    """The coverage counts and the median gap, from `(baza, sal_min, sal_draft_min, stated, project_hire)` rows.

    `stated` is 1 when the posting states a pay (a project-hired post states one only if its pay is
    read). The groups follow the order of ADR 0008 rule 4 and do not overlap: stated pay, declared pay,
    law in force, draft figure, none. An empty `baza` with a figure counts as the draft. A project-hired
    post never takes a grid figure. `gap_pct` is the median of draft / law - 1, in whole percent, over
    the postings that have a law figure and a draft figure; None when there are none.
    """
    out = {"N": 0, "A": 0, "Dc": 0, "L": 0, "D": 0, "F": 0}
    gaps = []
    for baza, lo, draft, stated, hire in rows:
        out["N"] += 1
        if stated:
            out["A"] += 1
        elif hire or not lo or lo <= 0:
            out["F"] += 1
        elif baza == "declaratii":
            out["Dc"] += 1
        elif baza == "lege_in_vigoare":
            out["L"] += 1
        else:
            out["D"] += 1
        if not hire and baza == "lege_in_vigoare" and lo and lo > 0 and draft and draft > 0:
            gaps.append(draft / lo - 1)
    gaps.sort()
    mid = len(gaps) // 2
    median = None if not gaps else (gaps[mid] if len(gaps) % 2 else (gaps[mid - 1] + gaps[mid]) / 2)
    out["gap_pct"] = None if median is None else round(median * 100)
    out["gap_n"] = len(gaps)
    return out


def export_salary_limits(con: sqlite3.Connection) -> None:
    print("Exporting the salary limits...", end=" ", flush=True)
    con.executescript(SALARY_LIMITS_DDL)
    rows = con.execute("""SELECT sal_baza, sal_min, sal_draft_min,
               CASE WHEN COALESCE(project_hire, 0) = 1 THEN COALESCE(proj_pay_amount, 0) > 0
                    ELSE COALESCE(inf_salary_min, 0) > 0 END, COALESCE(project_hire, 0)
        FROM job_postings""").fetchall()
    numbers = salary_limits(rows)
    con.executemany("INSERT INTO salary_limits VALUES (?,?)",
                    [(k, json.dumps(v)) for k, v in numbers.items()])
    print(f"N={numbers['N']}, gap {numbers['gap_pct']}% over {numbers['gap_n']}")


SALARY_TITLE_DDL = """
DROP TABLE IF EXISTS salary_title;
-- The title shortcut of /estimator-salariu/: a job title of the postings in this file, the
-- first law row of their estimate and the grade that the estimate read from the title
-- (`grad_treapta` of its selector, empty when the title has none). `cautare` is the
-- accent-free search text. Built from job_postings + posting_text.sal_json of this same file.
CREATE TABLE salary_title (
    titlu    TEXT NOT NULL,
    cautare  TEXT NOT NULL,
    ref      TEXT NOT NULL,
    grad     TEXT NOT NULL DEFAULT '',
    nr       INTEGER NOT NULL
);
CREATE INDEX idx_salary_title_ref ON salary_title(ref);
"""

SALARY_INS_DDL = """
DROP TABLE IF EXISTS salary_ins_context;
-- The INS earnings line of /estimator-salariu/: a copy of data/salarii/ins-context.csv
-- (ops/build-ins-context.py). `judet` is empty for the national figure.
CREATE TABLE salary_ins_context (
    matrice       TEXT NOT NULL,
    sectiune_caen TEXT NOT NULL,
    judet         TEXT NOT NULL DEFAULT '',
    perioada      TEXT NOT NULL,
    masura        TEXT NOT NULL,
    valoare       REAL NOT NULL,
    unitate       TEXT NOT NULL,
    extras_la     TEXT NOT NULL DEFAULT '',
    PRIMARY KEY (matrice, sectiune_caen, judet, perioada, masura)
) WITHOUT ROWID;
"""

SALARY_INS_CSV = Path(__file__).resolve().parent / "data" / "salarii" / "ins-context.csv"


#: A title with one posting and more words than this is an announcement text, not a title.
SALARY_TITLE_MAX_WORDS = 8


def _title_display(raw: str) -> str:
    """One spelling of a title: spaces collapsed; a SHOUTED title in sentence case."""
    t = " ".join(raw.split()).strip(" ,;")
    return t.capitalize() if t.isupper() else t


def build_salary_titles(postings, valid_refs) -> list[tuple]:
    """`(titlu, cautare, ref, grad, nr)` from `(title, sal_json)` pairs.

    A posting counts when its estimate is the law one (`baza` lege_in_vigoare) and its first row
    is in `valid_refs`. Postings with one normalised title make one entry; its ref and grade
    are the commonest pair. A title with at least 2 postings stays. A title with 1 posting stays
    unless it has more than SALARY_TITLE_MAX_WORDS words or is a near-duplicate of a kept title that has the same ref: its words contain the
    words of that title, or the reverse, or the two share 80% of their words.
    """
    from collections import Counter
    groups: dict[str, dict] = {}
    for title, sal_json in postings:
        try:
            est = json.loads(sal_json) if sal_json else None
        except (TypeError, ValueError):
            continue
        if not isinstance(est, dict) or est.get("baza") != "lege_in_vigoare" or not est.get("randuri"):
            continue
        ref = est["randuri"][0]
        key = salary_grid.norm(title)
        if ref not in valid_refs or not key:
            continue
        g = groups.setdefault(key, {"raw": Counter(), "pair": Counter(), "n": 0})
        g["raw"][_title_display(title)] += 1
        g["pair"][(ref, str((est.get("selector") or {}).get("grad_treapta") or ""))] += 1
        g["n"] += 1
    kept: list[tuple] = []
    kept_words: dict[str, list[frozenset]] = {}
    for key, g in sorted(groups.items(), key=lambda kv: (-kv[1]["n"], kv[0])):
        (ref, grad), _ = g["pair"].most_common(1)[0]
        words = frozenset(key.split())
        if g["n"] < 2:
            if len(words) > SALARY_TITLE_MAX_WORDS:
                continue
            same = kept_words.get(ref, [])
            if any(words >= w or w >= words or len(words & w) / len(words | w) >= 0.8 for w in same):
                continue
        kept_words.setdefault(ref, []).append(words)
        kept.append((g["raw"].most_common(1)[0][0], key, ref, grad, g["n"]))
    return kept


def export_salary_titles(con: sqlite3.Connection) -> int | None:
    """Write salary_title from the postings of this file. Needs the grid tables; None without them."""
    try:
        law_version = json.loads(con.execute("SELECT value FROM salary_param WHERE key = 'law'").fetchone()[0])["version"]
        valid = {r[0] for r in con.execute("SELECT ref FROM salary_grid_rows WHERE version = ?", (law_version,))}
        postings = con.execute("SELECT j.title, t.sal_json FROM job_postings j "
                               "JOIN posting_text t ON t.posting_id = j.id WHERE t.sal_json IS NOT NULL").fetchall()
    except sqlite3.Error as exc:
        print(f"salary_title skipped ({exc})")
        return None
    con.executescript(SALARY_TITLE_DDL)
    rows = build_salary_titles(postings, valid)
    con.executemany("INSERT INTO salary_title VALUES (?,?,?,?,?)", rows)
    print(f"salary_title: {len(rows)} titles from {len(postings)} postings")
    return len(rows)


def export_salary_ins_context(con: sqlite3.Connection, path: Path = SALARY_INS_CSV) -> int | None:
    """Copy data/salarii/ins-context.csv into salary_ins_context. A checkout without the file skips it."""
    import csv
    try:
        with open(path, encoding="utf-8", newline="") as fh:
            rows = [(r["matrice"], r["sectiune_caen"], r["judet"], r["perioada"], r["masura"],
                     float(r["valoare"]), r["unitate"], r["extras_la"]) for r in csv.DictReader(fh)]
    except (OSError, KeyError, ValueError) as exc:
        print(f"salary_ins_context skipped ({exc})")
        return None
    con.executescript(SALARY_INS_DDL)
    con.executemany("INSERT OR REPLACE INTO salary_ins_context VALUES (?,?,?,?,?,?,?,?)", rows)
    print(f"salary_ins_context: {len(rows)} rows")
    return len(rows)


DECLARED_DDL = """
DROP TABLE IF EXISTS declared_employers;
DROP TABLE IF EXISTS declared_groups;
DROP TABLE IF EXISTS declared_institutions;
-- The pay of the asset declarations per institution (ADR 0008 rule 9), a copy of
-- data/salarii/declaratii-grupuri.csv. Net per month at the 2026 level, rounded to 50 lei.
-- `employer_id` is the main employer of the institution: of the employers that match it, the one
-- with the most postings (or NULL). The institution page links to it.
CREATE TABLE declared_institutions (
    slug         TEXT PRIMARY KEY,
    institutie_id TEXT NOT NULL UNIQUE,
    name         TEXT NOT NULL,
    judet        TEXT NOT NULL,
    judet_slug   TEXT NOT NULL,
    n_total      INTEGER NOT NULL,
    groups       INTEGER NOT NULL,
    employer_id  INTEGER REFERENCES employers(id)
);
CREATE INDEX idx_declared_institutions_employer ON declared_institutions(employer_id);
CREATE INDEX idx_declared_institutions_judet ON declared_institutions(judet_slug);
CREATE TABLE declared_groups (
    institution_slug TEXT NOT NULL REFERENCES declared_institutions(slug),
    functie          TEXT NOT NULL,
    familie          TEXT NOT NULL,
    n                INTEGER NOT NULL,
    mediana_net      INTEGER NOT NULL,
    p25_net          INTEGER NOT NULL,
    p75_net          INTEGER NOT NULL,
    mediana_net_2023 INTEGER NOT NULL,
    factor           REAL NOT NULL,
    factor_sursa     TEXT NOT NULL,
    eroare_tipica    REAL NOT NULL
);
CREATE INDEX idx_declared_groups_inst ON declared_groups(institution_slug);
-- Every employer that matches an institution. The site has several employer records for one body
-- ("Primăria Comunei Bascov" and "Primăria Comunei Bascov, județul Argeș"); each of their pages
-- shows the section of the institution.
CREATE TABLE declared_employers (
    employer_id      INTEGER PRIMARY KEY REFERENCES employers(id),
    institution_slug TEXT NOT NULL REFERENCES declared_institutions(slug)
);
CREATE INDEX idx_declared_employers_inst ON declared_employers(institution_slug);
"""


def _load_judete():
    """webapp/apps/jobs/judete.py is pure Python: load it by path, without Django."""
    import importlib.util
    spec = importlib.util.spec_from_file_location("judete_for_export", ROOT / "webapp" / "apps" / "jobs" / "judete.py")
    mod = importlib.util.module_from_spec(spec)
    sys.modules[spec.name] = mod        # NamedTuple and dataclass lookups need the module
    spec.loader.exec_module(mod)
    return mod


def _slugify(text: str) -> str:
    """Lower-case ASCII with hyphens."""
    import re
    import unicodedata
    t = unicodedata.normalize("NFKD", text or "")
    t = "".join(c for c in t if not unicodedata.combining(c)).lower()
    return re.sub(r"[^a-z0-9]+", "-", t).strip("-")


DECLARED_SLUG_MAX = 110


def declared_slug(name: str, county_slug: str) -> str:
    """The slug of an institution: its name and county. Same input, same slug (no counter)."""
    base = _slugify(name)[:DECLARED_SLUG_MAX].strip("-")
    return f"{base}-{county_slug}" if county_slug and not base.endswith("-" + county_slug) else base


def build_declared(rows: list[dict], employers: dict, employer_counties: list[tuple], judete=None) -> dict:
    """Build the rows of declared_institutions and declared_groups.

    rows: the dicts of data/salarii/declaratii-grupuri.csv.
    employers: {employer_id: name}.
    employer_counties: (employer_id, county name, postings) per employer and county.
    Returns {"institutions": [...], "groups": [...], "employers": [(employer_id, slug)], "extra_employers": [...],
    "slug_clashes": int}. `employers` links every matching employer; `extra_employers` lists those that are not
    the main employer of their institution (institutie_id, employer_id, postings, main employer_id).
    """
    judete = judete or _load_judete()
    groups = declaratii.Groups(rows)
    by_inst: dict[str, list[dict]] = {}
    for r in rows:
        by_inst.setdefault(r["institutie_id"], []).append(r)

    # The employer match: the county of most of the postings, then Groups.employer().
    per_emp: dict[int, dict[str, int]] = {}
    for eid, county, n in employer_counties:
        per_emp.setdefault(eid, {})[county] = per_emp.setdefault(eid, {}).get(county, 0) + n
    matches: dict[str, list[tuple[int, int]]] = {}      # institutie_id -> [(postings, employer_id)]
    for eid, counts in per_emp.items():
        county = sorted(counts.items(), key=lambda kv: (-kv[1], kv[0]))[0][0]
        inst = groups.employer(employers.get(eid, ""), county)
        if inst:
            matches.setdefault(inst, []).append((sum(counts.values()), eid))
    employer_of: dict[str, int] = {}
    extra: list[tuple] = []
    for inst, cands in matches.items():
        cands.sort(key=lambda c: (-c[0], c[1]))         # the main employer: more postings first; then the lower id
        employer_of[inst] = cands[0][1]
        extra.extend((inst, eid, n, cands[0][1]) for n, eid in cands[1:])

    institutions, out_groups, seen, slug_of = [], [], {}, {}
    clashes = 0
    for inst_id in sorted(by_inst):
        g = by_inst[inst_id]
        county_raw = g[0]["judet"]
        parse = judete.normalize_judet(county_raw)
        county = parse.judet or county_raw.title()
        county_slug = _slugify(county)
        slug = declared_slug(g[0]["institutie"], county_slug)
        if slug in seen:                                # two ids with one slug: a short hash keeps it stable
            import hashlib
            clashes += 1
            slug = f"{slug}-{hashlib.sha1(inst_id.encode('utf-8')).hexdigest()[:6]}"
        seen[slug] = inst_id
        slug_of[inst_id] = slug
        institutions.append((slug, inst_id, g[0]["institutie"], county, county_slug,
                             sum(int(r["n"]) for r in g), len(g), employer_of.get(inst_id)))
        for r in sorted(g, key=lambda r: (-int(r["n"]), r["functie"])):
            d = declaratii.estimate_dict(r)["declaratii"]
            out_groups.append((slug, r["functie"], r["familie"], d["n"], d["mediana_net"], d["p25_net"], d["p75_net"],
                               d["mediana_net_2023"], d["factor"], d["factor_sursa"], d["eroare_tipica"]))
    links = sorted((eid, slug_of[inst]) for inst, cands in matches.items() for _, eid in cands)
    return {"institutions": institutions, "groups": out_groups, "employers": links, "extra_employers": extra,
            "slug_clashes": clashes}


def export_declared_institutions(cur, con: sqlite3.Connection, path: Path = declaratii.GROUPS_CSV) -> dict | None:
    """Write declared_institutions and declared_groups from the CSV. A checkout without the file skips them."""
    groups = declaratii.Groups.load(path)
    if not groups.rows:
        print("declared_institutions skipped (no groups file)")
        return None
    cur.execute("SELECT jp.employer_id AS eid, j.name AS county, COUNT(*) AS n FROM jobs_jobposting jp "
                "JOIN jobs_judet j ON j.id = jp.judet_id WHERE jp.employer_id IS NOT NULL GROUP BY jp.employer_id, j.name")
    counties = [(r["eid"], r["county"], r["n"]) for r in cur.fetchall()]
    employers = dict(con.execute("SELECT id, name FROM employers"))
    built = build_declared(groups.rows, employers, counties)
    con.executescript(DECLARED_DDL)
    con.executemany("INSERT INTO declared_institutions VALUES (?,?,?,?,?,?,?,?)", built["institutions"])
    con.executemany("INSERT INTO declared_groups VALUES (?,?,?,?,?,?,?,?,?,?,?)", built["groups"])
    con.executemany("INSERT INTO declared_employers VALUES (?,?)", built["employers"])
    matched = sum(1 for i in built["institutions"] if i[7] is not None)
    print(f"declared_institutions: {len(built['institutions'])} institutions, {len(built['groups'])} groups, "
          f"{matched} with an employer; {len(built['employers'])} employer pages linked "
          f"({len(built['extra_employers'])} are extra records of an institution's employer); "
          f"{built['slug_clashes']} slug clashes")
    return {"institutions": len(built["institutions"]), "groups": len(built["groups"]), "matched": matched,
            "employers": len(built["employers"]), "extra_employers": built["extra_employers"]}


EMPLOYER_ORG_CSV = Path(__file__).resolve().parent / "data" / "org" / "employer-org.csv"

EMPLOYER_ORG_DDL = """
DROP TABLE IF EXISTS employer_org;
-- DATA-ORG-06: the verified link of an employer to its record on org.gov2.ro. The rows come from the
-- snapshot data/org/employer-org.csv (ops/build-employer-org.py). `cif` is NULL for a record with no CIF.
CREATE TABLE employer_org (
    employer_id INTEGER PRIMARY KEY REFERENCES employers(id),
    org_id      TEXT NOT NULL,
    cif         TEXT,
    org_url     TEXT NOT NULL
);
"""


def export_employer_org(con: sqlite3.Connection, path: Path = EMPLOYER_ORG_CSV) -> dict:
    """Write employer_org from the snapshot, joined on employers.slug. A missing snapshot gives an empty table."""
    con.executescript(EMPLOYER_ORG_DDL)
    if not path.exists():
        print(f"WARNING: employer_org is empty ({path} not found)")
        return {"snapshot": 0, "matched": 0, "unmatched": 0}
    with open(path, encoding="utf-8", newline="") as fh:
        snap = list(csv.DictReader(fh))
    ids = dict(con.execute("SELECT slug, id FROM employers"))
    rows = [(ids[r["slug"]], r["org_id"], r["cif"] or None, r["org_url"]) for r in snap if r["slug"] in ids]
    con.executemany("INSERT OR REPLACE INTO employer_org VALUES (?,?,?,?)", rows)
    print(f"employer_org: {len(snap)} snapshot rows, {len(rows)} match an employer, {len(snap) - len(rows)} do not")
    return {"snapshot": len(snap), "matched": len(rows), "unmatched": len(snap) - len(rows)}


def git_sha() -> str:
    """Short HEAD sha of the checkout that produced this file, or "" outside git."""
    try:
        out = subprocess.run(
            ["git", "rev-parse", "--short", "HEAD"],
            cwd=os.path.dirname(os.path.abspath(__file__)),
            capture_output=True, text=True, timeout=10,
        )
    except (OSError, subprocess.SubprocessError):
        return ""
    return out.stdout.strip() if out.returncode == 0 else ""


def read_index_scan() -> dict:
    """The index step's scan stamp (fetch-index.py → data/index-scan.json).

    Absent or malformed → {} — a legacy export must stay unknown, never
    "checked now"."""
    try:
        with open("data/index-scan.json", encoding="utf-8") as fh:
            data = json.load(fh)
        return data if isinstance(data, dict) else {}
    except (OSError, ValueError):
        return {}


def write_build_meta(con: sqlite3.Connection, *, active_only: bool,
                     run_id: str = "", detail_fetched_at_max=None,
                     detail_fetched_rows: int = 0):
    counts = {
        t: con.execute(f"SELECT COUNT(*) FROM {t}").fetchone()[0]
        for t in ("job_postings", "employers", "calendar_events")
    }
    scan = read_index_scan()
    con.execute(
        "INSERT INTO build_meta(id, built_at, git_sha, source_host, active_only, "
        "job_postings, employers, calendar_events, run_id, index_checked_at, "
        "index_scan_pages, index_scan_complete, detail_fetched_at_max, "
        "detail_fetched_rows) VALUES (1,?,?,?,?,?,?,?,?,?,?,?,?,?)",
        (
            datetime.now(timezone.utc).isoformat(timespec="seconds"),
            git_sha(),
            socket.gethostname(),
            int(active_only),
            counts["job_postings"],
            counts["employers"],
            counts["calendar_events"],
            run_id,
            scan.get("checked_at") or None,
            scan.get("pages_scanned"),
            int(scan.get("outcome") == "complete"),
            detail_fetched_at_max,
            detail_fetched_rows,
        ),
    )


#: A stated salary below this is not monthly pay: posting 16966 states 60 lei, an
#: hourly rate (DATA-SALARY-NOT-MONTHLY). Below the floor the export drops the stated
#: figure, so the row falls back to the estimate. The full-time minimum wage is
#: 4,050-4,325 lei, so even a quarter-time post states more than 1,000 lei.
STATED_SALARY_MIN_LEI = 1000


def _stated_salary(inferred: dict) -> tuple:
    """`(min, max)` of the stated salary, or `(None, None)` when it is not monthly pay."""
    lo, hi = inferred.get("salary_min"), inferred.get("salary_max")
    try:
        if lo is None or float(lo) < STATED_SALARY_MIN_LEI:
            return None, None
    except (TypeError, ValueError):
        return None, None
    return lo, hi


def _estimate_range(inferred_years, salary_json_text):
    """The rule-11 range of the law estimate of one posting, or None (ADR 0008 rule 11)."""
    if not salary_json_text:
        return None
    try:
        est = json.loads(salary_json_text)
    except (json.JSONDecodeError, TypeError):
        return None
    source = salary_pay.estimate_source(est)
    if not source:
        return None
    grid = salary_grid.load_grid(salary_grid.LAW_VERSION)
    return salary_pay.pay_range(
        source, est["lei_min"], est.get("lei_max"), years=inferred_years,
        local=salary_pay.is_local_range(est), figure_at=salary_pay.law_figure_at(est, grid), grid=grid)


def _pay_range_columns(inferred: dict, salary_json_text) -> tuple:
    """The eight `pay_*` columns of one posting (ADR 0008 rule 11), all None when the rule does not apply.

    The stated pay (same test as the export of `inf_salary_min`) comes first, as in `SALARY_EXPR`;
    else the estimate, when `salary_pay.estimate_source()` says it is a figure of the law in force.
    With a stated pay, `pay_est_min`/`pay_est_max` carry the estimate's own range, for the comparison note.
    """
    years = inferred.get("experience_years")
    try:
        years = float(years) if years is not None else None
    except (TypeError, ValueError):
        years = None
    lo, hi = _stated_salary(inferred)
    if lo is not None:
        try:
            lo = float(lo)
            hi = float(hi) if hi is not None else None
        except (TypeError, ValueError):
            return (None,) * 8
        est = _estimate_range(years, salary_json_text)
        est_cols = (est["low"]["total"], est["high"]["total"]) if est else (None, None)
        return salary_pay.columns(salary_pay.pay_range("stated", lo, hi, years=years)) + est_cols
    return salary_pay.columns(_estimate_range(years, salary_json_text)) + (None, None)


def _salary_columns(salary_json_text) -> dict:
    """Flatten `JobPosting.salary_estimate` into sortable columns.

    Empty until `estimate-salaries.py` has run, so the salary facet simply stays
    hidden rather than half-populated.
    """
    empty = {"min": None, "max": None, "confidence": "", "variant": "",
             "baza": "", "draft_min": None, "draft_max": None}
    if not salary_json_text:
        return empty
    try:
        est = json.loads(salary_json_text)
    except (json.JSONDecodeError, TypeError):
        return empty
    if not isinstance(est, dict):
        return empty
    baza = est.get("baza") or ""
    # The draft figure: the `proiect` block, or the top level when the draft is the primary figure.
    draft = est.get("proiect") if isinstance(est.get("proiect"), dict) else (est if baza in ("", "proiect") else {})
    return {
        "min": est.get("lei_min"), "max": est.get("lei_max"),
        "confidence": est.get("incredere") or "", "variant": est.get("varianta") or "",
        "baza": baza, "draft_min": draft.get("lei_min"), "draft_max": draft.get("lei_max"),
    }


#: Everything the site publishes is in Romanian local time; the database stores
#: instants. One conversion point, named, rather than a bare `str()[:10]`.
BUCHAREST = ZoneInfo("Europe/Bucharest")


def _local_date(value) -> str | None:
    """The calendar date a timestamp falls on *in Bucharest*.

    A naive `str(value)[:10]` reads whatever timezone the connection happened to
    be in. `data_limita_depunere` is stored at local midnight — 21:00 UTC the
    previous day in summer — so under a UTC session that lops a day off every
    deadline, silently and only on the machine that matters.
    """
    if value is None:
        return None
    tzinfo = getattr(value, "tzinfo", None)
    if tzinfo is not None:
        return value.astimezone(BUCHAREST).date().isoformat()
    return str(value)[:10]


def _apply_deadline(v4_deadline, data_limita_depunere, expires_at, published_at=None) -> dict:
    """The last day anyone can apply, and where that date came from.

    Three sources, best first:
      `concurs`   the competition calendar parsed by prompt v4 — the actual
                  "data limită de depunere a dosarelor" row;
      `anunt`     the deadline the scraper lifted off the posting card;
      `expirare`  no deadline known, so fall back to `expires_at`.

    A candidate dated before the publication day (Bucharest date) is impossible
    (DATA-DEADLINE-SANITY): the model read a stale or wrong-year date. The function
    skips it and takes the next source. When every candidate is impossible it
    returns no date. A skipped source is named in `rejected`; the key exists only
    when a source was skipped. Without `published_at` nothing is checked.

    The fallback matters: v4 has not run over the corpus, and only 81 of 1,621
    active postings carry a scraped deadline. Falling back keeps the site no
    worse than it was, and every posting v4 reaches gets quietly more accurate.
    """
    published = _local_date(published_at) if published_at else None
    candidates = (
        ("concurs", str(v4_deadline)[:10] if v4_deadline else None),
        ("anunt", _local_date(data_limita_depunere) if data_limita_depunere else None),
        ("expirare", _local_date(expires_at) if expires_at else None),
    )
    rejected = []
    for source, day in candidates:
        if not day:
            continue
        if published and day < published:
            rejected.append(source)
            continue
        out = {"date": day, "source": source}
        if rejected:
            out["rejected"] = rejected
        return out
    out = {"date": None, "source": ""}
    if rejected:
        out["rejected"] = rejected
    return out


def _application_status(deadline: dict, today: str) -> str:
    """FIX-05: the one status vocabulary every surface filters on.

    Confirmed dates (concurs/anunt) that are still ahead are open; the expiry
    fallback is UNCONFIRMED — visibly separate from open — and any date in the
    past is closed. No date anywhere is unknown. Cancellation is handled by
    exclusion: cancelled postings never reach this table.
    """
    d, src = deadline["date"], deadline["source"]
    if d is None:
        return "unknown"
    if d < today:
        return "closed"
    if src in ("concurs", "anunt"):
        return "confirmed_open"
    if src == "expirare":
        return "unconfirmed"
    return "unknown"


def _v4_columns(schema_json_text) -> dict:
    """Flatten the prompt-v4 scalars worth faceting or sorting on.

    A v3 payload has none of these keys and returns empty, exactly as a v2
    payload does for `_v3_columns`.
    """
    empty = {"funding_source": "", "funding_programme": "", "employer_sector": "",
             "parent_institution": "", "application_deadline": None}
    if not schema_json_text:
        return empty
    try:
        s = json.loads(schema_json_text)
    except (json.JSONDecodeError, TypeError):
        return empty
    if not isinstance(s, dict):
        return empty
    funding = s.get("funding") or {}
    employer = s.get("employer_context") or {}
    calendar = s.get("competition_calendar") or {}
    return {
        "funding_source": funding.get("source") or "",
        "funding_programme": funding.get("programme") or "",
        "employer_sector": employer.get("sector") or "",
        "parent_institution": employer.get("parent_institution") or "",
        "application_deadline": calendar.get("application_deadline"),
    }


def _v5_columns(schema_json_text) -> dict:
    """Flatten the prompt-v5 facts worth filtering on (BETA-V5).

    A v4 (or older) payload has none of these keys and returns the empty values, so a
    mixed v4/v5 corpus exports cleanly. Values were validated by
    schema_models.JobPostingExtractionV5 at extraction time; this only re-checks types.
    """
    empty = {"recruitment_kind": "", "internal_only": None, "vacancies_total": None, "fte": None,
             "post_status": "", "end_date": None, "channels": "[]", "work_localities": "[]"}
    if not schema_json_text:
        return empty
    try:
        s = json.loads(schema_json_text)
    except (json.JSONDecodeError, TypeError):
        return empty
    if not isinstance(s, dict) or "recruitment" not in s:
        return empty
    rec = s.get("recruitment") or {}
    contract = s.get("contract") or {}
    application = s.get("application") or {}
    internal = rec.get("internal_only") if isinstance(rec, dict) else None
    seats = s.get("vacancies_total")
    fte = contract.get("fte") if isinstance(contract, dict) else None
    end = contract.get("end_date") if isinstance(contract, dict) else None
    channels = application.get("channels") if isinstance(application, dict) else []
    locs = s.get("work_localities") or []
    return {
        "recruitment_kind": (rec.get("kind") or "") if isinstance(rec, dict) else "",
        "internal_only": None if internal is None else (1 if internal else 0),
        "vacancies_total": seats if isinstance(seats, int) and seats > 0 else None,
        "fte": float(fte) if isinstance(fte, (int, float)) and 0 < fte < 1 else None,
        "post_status": (contract.get("post_status") or "") if isinstance(contract, dict) else "",
        "end_date": end if isinstance(end, str) and len(end) == 10 else None,
        "channels": json.dumps(sorted({c for c in channels or [] if isinstance(c, str) and c}),
                               ensure_ascii=False),
        "work_localities": json.dumps(list(dict.fromkeys(x.strip() for x in locs if isinstance(x, str) and x.strip())),
                                      ensure_ascii=False),
    }


def _v3_columns(schema_json_text) -> dict:
    """Flatten prompt-v3 `schema_json` into queryable SQLite columns.

    Returns empty defaults for a v2 row or no schema at all, so the browse
    facets simply stay empty until a v3 extraction has run.
    """
    empty = {
        "eqf_level": None, "study_level": "", "isced_fields": "[]", "study_labels": "[]",
        "skills": "[]", "languages": "[]", "credentials": "[]",
        "policy_domains": "[]", "exam_stages": "[]", "positions": None,
        "contract_duration": "", "schedule": "", "hours_per_week": None,
        "shift_work": None, "remote_mode": "", "seniority_hint": "",
        "bibliography": "[]",
    }
    if not schema_json_text:
        return empty
    try:
        s = json.loads(schema_json_text)
    except (json.JSONDecodeError, TypeError):
        return empty
    if not isinstance(s, dict) or "education" not in s:
        return empty  # v2 payload

    def dumps(seq):
        return json.dumps(sorted({x for x in seq if x}), ensure_ascii=False)

    edu = s.get("education") or {}
    fields = edu.get("fields_of_study") or []
    langs = s.get("language_list") or []
    contract = s.get("contract") or {}

    return {
        "eqf_level": edu.get("eqf_level"),
        "study_level": edu.get("minimum_level") or "",
        "isced_fields": dumps(f.get("isced_field") for f in fields),
        "study_labels": dumps(f.get("label_ro") for f in fields),
        "skills": dumps(classify.skill_tags(s.get("skill_list"))),   # 261016: no soft skills
        # "en:B2" keeps language and level together for a single LIKE probe.
        # 261016: "o limbă de circulație internațională", "limbi străine" … are one
        # answer — any foreign language — and become `straina`, so the language
        # tree has one node for it instead of a dozen spellings.
        "languages": dumps(
            f"{classify.language_code(l.get('iso_code') or l.get('language'))}:{l.get('cefr') or ''}".rstrip(":")
            for l in langs
        ),
        "credentials": dumps(c.get("kind") for c in (s.get("credentials") or [])),
        "policy_domains": dumps(s.get("policy_domains") or []),
        "exam_stages": dumps(s.get("exam_stages") or []),
        "positions": len(s.get("positions") or []) or None,
        "contract_duration": contract.get("duration") or "",
        "schedule": contract.get("schedule") or "",
        "hours_per_week": contract.get("hours_per_week"),
        # Tri-state on purpose: NULL means "no contract block at all", 0 means
        # the posting was read and says no shift work.
        "shift_work": (1 if contract.get("shift_work") else 0) if contract else None,
        "remote_mode": contract.get("remote_mode") or "",
        "seniority_hint": s.get("seniority_hint") or "",
        "bibliography": dumps(s.get("bibliography_topics") or []),
    }


def _occupation_majority(cur) -> dict:
    """canonical title -> the ISCO code most of its coded postings carry.

    The occupation dictionary codes some spellings of a title and not others
    ("Medic specialist": 274 coded 2212, 85 not), so an uncoded posting borrows
    the code its title usually has.
    """
    cur.execute("""
        SELECT o.canonical, o.isco_group, COUNT(*) AS n
        FROM jobs_jobposting jp JOIN jobs_occupation o ON o.id = jp.occupation_id
        WHERE COALESCE(o.isco_group, '') <> '' AND COALESCE(o.canonical, '') <> ''
        GROUP BY o.canonical, o.isco_group
        ORDER BY o.canonical, n DESC, o.isco_group
    """)
    # Only a clear majority: "Muncitor calificat" has 4 postings coded 8342
    # (earth-moving operator) and a scatter of 7xxx — borrowing 8342 for all 474
    # would be worse than the fallback's honest "7".
    seen: dict = {}
    for row in cur.fetchall():
        seen.setdefault(row["canonical"], []).append((row["isco_group"], row["n"]))
    best = {}
    for canonical, codes in seen.items():
        top, n = codes[0]
        if n >= 5 and n >= 0.6 * sum(c for _, c in codes):
            best[canonical] = top
    return best


def _insert_postings(con: sqlite3.Connection, batch: list):
    columns = """id, url, title,
        employer_id, employer_name,
        judet_id, judet_name, judet_slug, locality,
        detalii_raw, published_at, expires_at, tip,
        job_level, job_type, employer_category, categorie,
        announcement_url, body_markdown, nr_posturi,
        contact_phone, contact_email, contact_person,
        data_limita_depunere, data_proba_scrisa,
        data_interviu, data_rezultate_finale,
        created_at, updated_at, last_seen_at,
        detail_fetched_at, detail_content_hash,
        other_links, attachment_meta, inferred, schema_json,
        schema_source_revision, schema_prompt_version,
        v3_eqf_level, v3_study_level, v3_isced_fields, v3_study_labels,
        v3_skills, v3_languages, v3_credentials,
        v3_policy_domains, v3_exam_stages, v3_positions,
        v3_contract_duration, v3_schedule, v3_hours_per_week,
        v3_shift_work, v3_remote_mode, v3_seniority_hint, v3_bibliography,
        inf_profession_family, inf_seniority, inf_anomaly_flags,
        inf_work_type, inf_remote_eligible, inf_requires_computer,
        inf_experience_years, inf_studies_required,
        inf_salary_min, inf_salary_max,
        occ_canonical, occ_cor_code, occ_isco_group, occ_confidence,
        sal_min, sal_max, sal_confidence, sal_variant,
        sal_baza, sal_draft_min, sal_draft_max, sal_json,
        v4_funding_source, v4_funding_programme,
        v4_employer_sector, v4_parent_institution, v4_application_deadline,
        v5_recruitment_kind, v5_internal_only, v5_vacancies_total, v5_fte,
        v5_post_status, v5_end_date, v5_channels, v5_work_localities,
        work_mode, funding_kind, job_regime, employer_kind, occ_group, med_specialty,
        quality, quality_json,
        apply_deadline, deadline_source, application_status,
        project_hire, proj_pay_amount, proj_pay_unit, proj_pay_basis, proj_hours_month, proj_pay_quote, proj_programme,
        pay_min, pay_max, pay_grad_min, pay_grad_max, pay_food_min, pay_food_max, pay_est_min, pay_est_max"""
    # One source of truth for the column list: the placeholders are generated
    # from it, so the column count and the value count cannot drift apart
    # (they did twice while this was hand-maintained `?` strings).
    col_list = [c.strip() for c in columns.split(",") if c.strip()]
    sql = (
        "INSERT INTO job_postings(" + ", ".join(col_list) + ") VALUES ("
        + ",".join("?" for _ in col_list) + ")"
    )
    con.executemany(sql, batch)


def _insert_roles(con: sqlite3.Connection, batch: list):
    cols = ("posting_id",) + posting_roles.ROLE_COLUMNS
    con.executemany(
        "INSERT INTO posting_roles(" + ", ".join(cols) + ") VALUES ("
        + ",".join("?" for _ in cols) + ")",
        batch,
    )


def _insert_evidence(con: sqlite3.Connection, batch: list):
    con.executemany(
        "INSERT INTO requirement_evidence(" + ", ".join(evidence.ROW_COLUMNS) + ") VALUES ("
        + ",".join("?" for _ in evidence.ROW_COLUMNS) + ")",
        batch,
    )


#: ALERT-BUILDER: the tables of history.sqlite. build_filters() and the role facets read nothing else.
#: (sqlite_stat1 is the planner's statistics; SQLite owns it.)
HISTORY_TABLES = ("judete", "employers", "job_postings", "posting_roles", "build_meta")


def strip_for_history(path: str) -> int:
    """Drop every table that the history file does not need, then VACUUM.

    job_postings_fts goes first: it is a virtual table, and its shadow tables go with it.
    Dropping a shadow table by hand corrupts the file (and the sqlite3 shell may lack FTS5,
    so this runs in Python).
    """
    con = sqlite3.connect(path)
    try:
        con.execute("DROP TABLE IF EXISTS job_postings_fts")
        for (name,) in con.execute("SELECT name FROM sqlite_master WHERE type = 'table'").fetchall():
            if name not in HISTORY_TABLES and not name.startswith("sqlite_"):
                con.execute(f'DROP TABLE "{name}"')
        con.commit()
        con.execute("VACUUM")
        con.commit()
        integrity = con.execute("PRAGMA integrity_check").fetchone()[0]
        rows = con.execute("SELECT COUNT(*) FROM job_postings").fetchone()[0]
    finally:
        con.close()
    if integrity != "ok":
        raise SystemExit(f"ERROR: integrity_check on the stripped history file returned {integrity!r}")
    return rows


def previous_build(path: str) -> dict | None:
    """Read job_postings count + active_only out of an existing export.

    Returns None when the file is absent, unreadable, or predates build_meta —
    every one of those means "no baseline", not "a failure".
    """
    if not os.path.exists(path):
        return None
    try:
        con = sqlite3.connect(f"file:{path}?mode=ro", uri=True)
    except sqlite3.Error:
        return None
    try:
        rows = con.execute("SELECT COUNT(*) FROM job_postings").fetchone()[0]
        try:
            active_only = con.execute(
                "SELECT active_only FROM build_meta WHERE id = 1"
            ).fetchone()[0]
        except sqlite3.Error:
            active_only = None          # pre-build_meta export
        return {"job_postings": rows, "active_only": active_only}
    except sqlite3.Error:
        return None
    finally:
        con.close()


def verify(path: str, *, min_rows: int, previous: dict | None, active_only: bool) -> int:
    """Fail loudly rather than promote a broken or suspiciously empty export.

    The live site once served three active postings for five weeks because a bad
    export was deployed and nobody read the output — see docs/backlog.md. These are
    the checks that would have stopped it at the door.

    Returns the job_postings count.
    """
    try:
        con = sqlite3.connect(f"file:{path}?mode=ro", uri=True)
    except sqlite3.Error as exc:
        raise SystemExit(f"ERROR: cannot open the export at {path}: {exc}") from exc
    try:
        try:
            integrity = con.execute("PRAGMA integrity_check").fetchone()[0]
            rows = con.execute("SELECT COUNT(*) FROM job_postings").fetchone()[0]
            fts = con.execute("SELECT COUNT(*) FROM job_postings_fts").fetchone()[0]
        except sqlite3.Error as exc:
            # A truncated or scribbled-on file. Report it as a refusal to promote,
            # not as a traceback, so the caller's cleanup runs and cron logs a reason.
            raise SystemExit(f"ERROR: the export at {path} is unreadable: {exc}") from exc

        if integrity != "ok":
            raise SystemExit(f"ERROR: integrity_check on {path} returned {integrity!r}")

        if rows < min_rows:
            raise SystemExit(
                f"ERROR: export has {rows} job_postings, below the --min-rows floor "
                f"of {min_rows}. Not promoting. Re-run with --force to override."
            )
        if fts != rows:
            print(
                f"  WARNING: FTS index has {fts} rows against {rows} postings — "
                f"search will be incomplete.",
                file=sys.stderr,
            )

        # DATA-STUDIES-NOT: a medical title with the level `generala` is probably a wrong
        # extraction. The export does not change it: it lists the postings.
        try:
            generala = con.execute(
                "SELECT DISTINCT j.id, COALESCE(r.title, j.title) FROM posting_roles r "
                "JOIN job_postings j ON j.id = r.posting_id WHERE r.study_level = 'generala'"
            ).fetchall()
        except sqlite3.Error:
            generala = []
        medical = [(i, t) for i, t in generala if posting_roles.is_medical_title(t)]
        if medical:
            print(
                f"  WARNING: {len(medical)} postings have a medical title and the level "
                f"'generala' (ids {', '.join(str(i) for i, _ in medical[:20])}"
                f"{', ...' if len(medical) > 20 else ''}). Check the extraction.",
                file=sys.stderr,
            )

        # DATA-04: every posting has at least its implicit role row. The PHP
        # requirement filters match through posting_roles, so a posting missing
        # from it would silently vanish from every filtered search.
        try:
            no_role = con.execute(
                "SELECT COUNT(*) FROM job_postings j WHERE NOT EXISTS "
                "(SELECT 1 FROM posting_roles r WHERE r.posting_id = j.id)"
            ).fetchone()[0]
        except sqlite3.OperationalError:
            no_role = 0     # no posting_roles table at all: a minimal test schema
        if no_role:
            raise SystemExit(
                f"ERROR: {no_role} job_postings have no posting_roles row. Filtered "
                f"searches would drop them. Not promoting."
            )

        # UX-13: evidence rows hang off real postings and carry a status the page
        # understands. Both are guaranteed by construction; this is the cheap tripwire
        # for a future change that breaks either (a bad row would render a wrong label).
        try:
            orphans = con.execute(
                "SELECT COUNT(*) FROM requirement_evidence e WHERE NOT EXISTS "
                "(SELECT 1 FROM job_postings j WHERE j.id = e.posting_id)"
            ).fetchone()[0]
            bad_status = con.execute(
                "SELECT COUNT(*) FROM requirement_evidence "
                "WHERE status NOT IN ('verified', 'unverified', 'absent') "
                "   OR (status = 'verified' AND (quote IS NULL OR part IS NULL))"
            ).fetchone()[0]
        except sqlite3.OperationalError:
            orphans = bad_status = 0    # no requirement_evidence table: a minimal test schema
        if orphans or bad_status:
            raise SystemExit(
                f"ERROR: requirement_evidence has {orphans} rows for postings that are not "
                f"exported and {bad_status} rows with an invalid status. Not promoting."
            )

        # Only compare against a baseline built the same way; an --active-only run
        # is legitimately a fifth the size of a full one.
        if previous and previous["active_only"] in (None, int(active_only)):
            before = previous["job_postings"]
            if before and rows < before * 0.5:
                raise SystemExit(
                    f"ERROR: export has {rows} job_postings, down from {before} in the "
                    f"file it would replace. That is a collapse, not a day's churn — "
                    f"check the scrape and the import, then --force if it is real."
                )
        return rows
    finally:
        con.close()


def main():
    ap = argparse.ArgumentParser(description="Export PostgreSQL → posturi.sqlite")
    ap.add_argument("--out", default=None,
                    help="Output SQLite file path (default: webapp-php/posturi.sqlite, "
                         "or webapp-php/history.sqlite with --history)")
    ap.add_argument("--history", action="store_true",
                    help="Build the history file for the alert builder: every posting, and only the "
                         "tables that the filters read. Same schema as posturi.sqlite. Ignores --active-only.")
    ap.add_argument("--active-only", action="store_true",
                    help="Only export postings with expires_at >= today")
    ap.add_argument("--min-rows", type=int, default=100, metavar="N",
                    help="Refuse to promote an export with fewer than N job_postings "
                         "(default: 100). A run that also has a previous export to "
                         "compare against additionally refuses a >50%% drop.")
    ap.add_argument("--force", action="store_true",
                    help="Promote even if the row-count floors would refuse. "
                         "Integrity check still applies.")
    args = ap.parse_args()
    if args.history:
        args.active_only = False
    if args.out is None:
        args.out = "webapp-php/history.sqlite" if args.history else "webapp-php/posturi.sqlite"

    out_path = args.out
    # Build beside the target, never onto it: create_schema() DROPs every table, so
    # a crash used to leave the deploy source gutted, ready to ship an empty site.
    tmp_path = out_path + ".tmp"
    previous = previous_build(out_path)

    print("Connecting to PostgreSQL...")
    try:
        pg = pg_connect()
    except Exception as e:
        print(f"ERROR: Cannot connect to PostgreSQL: {e}", file=sys.stderr)
        sys.exit(1)

    for stale in (tmp_path, tmp_path + "-wal", tmp_path + "-shm"):
        if os.path.exists(stale):
            os.remove(stale)

    print(f"Building {tmp_path}...")
    con = sqlite3.connect(tmp_path)
    try:
        create_schema(con)
        with con:
            export(pg, con, active_only=args.active_only)
        # Statistics for the correlated EXISTS on posting_roles: PRAGMA optimize does not
        # reliably analyze a table no query has touched yet, and without rows in
        # sqlite_stat1 the planner picks the wrong index (see build_filters()).
        con.execute("ANALYZE posting_roles;")
        con.execute("PRAGMA optimize;")
        con.commit()
        con.execute("VACUUM;")          # compacts the FTS index; smaller rsync delta
        con.commit()
        ver = con.execute("SELECT sqlite_version()").fetchone()[0]
    finally:
        con.close()
        pg.close()

    try:
        rows = verify(
            tmp_path,
            min_rows=0 if args.force else args.min_rows,
            previous=None if args.force else previous,
            active_only=args.active_only,
        )
    except SystemExit:
        os.remove(tmp_path)     # a rejected build is 50 MB of nothing
        raise

    if args.history:
        # After verify(): it reads the FTS index, which the strip drops.
        rows = strip_for_history(tmp_path)

    os.replace(tmp_path, out_path)
    # A -wal/-shm pair from a WAL-era build describes the file we just replaced.
    for stale in (out_path + "-wal", out_path + "-shm"):
        if os.path.exists(stale):
            os.remove(stale)

    size_mb = os.path.getsize(out_path) / (1024 * 1024)
    print(f"\nDone. SQLite file: {out_path}  ({size_mb:.1f} MB)")
    print(f"  job_postings: {rows}")
    if previous:
        print(f"  previous:     {previous['job_postings']}")
    print(f"  SQLite version: {ver}")


if __name__ == "__main__":
    main()
