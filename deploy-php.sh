#!/usr/bin/env bash
# Rebuild + deploy: PostgreSQL -> SQLite -> shared host.
#
# Usage:
#   ./deploy-php.sh [user@host] [remote_path] [flags]
#
#   --code-only   push the PHP tree, never the database. Manual releases from the Mac.
#   --data-only   push only posturi.sqlite (and history.sqlite, when the file exists). What the cron on the VPS runs.
#   --no-export   deploy the posturi.sqlite that is already there, don't rebuild it.
#   --dry-run     show what rsync would move, change nothing.
#   --allow-no-anomalies  deploy a database without the anomaly_signals and
#                 anomaly_checks tables. Without this flag the script refuses it.
#
# Why the split: code deploys are manual from the development machine, while the
# data deploy runs unattended twice a day from the VPS. If the cron pushed the whole
# directory, the VPS's older checkout would silently revert templates pushed from the
# Mac. Each side ships only what it owns.
#
# Examples:
#   ./deploy-php.sh user@example.com 'public_html'              # both, one shot
#   ./deploy-php.sh --code-only                                 # after a template change
#   ./deploy-php.sh --data-only --no-export                     # cron, after pipeline.py
#   DEPLOY_HOST=user@example.com DEPLOY_PATH=public_html ./deploy-php.sh
set -euo pipefail

SCRIPT_DIR="$(cd "$(dirname "$0")" && pwd)"
DB_FILE="$SCRIPT_DIR/webapp-php/posturi.sqlite"
# ALERT-BUILDER: the history file of /alerte/nou/. Built by export-to-sqlite.py --history,
# once a day (ops/run-pipeline.sh). Shipped with the data, never with the code.
HISTORY_FILE="$SCRIPT_DIR/webapp-php/history.sqlite"

# Prefer the project venv (same convention as pipeline.py's VENV_PYTHON) so this
# runs correctly from a plain shell, not just one with the venv activated.
if [[ -x "$SCRIPT_DIR/.venv/bin/python" ]]; then
    PYTHON="$SCRIPT_DIR/.venv/bin/python"
else
    PYTHON="python3"
fi

deploy_code=1
deploy_data=1
do_export=1
dry_run=0
verify_only=0
allow_no_anomalies=0
positional=()

for arg in "$@"; do
    case "$arg" in
        --code-only) deploy_data=0 ;;
        --data-only) deploy_code=0 ;;
        --no-export) do_export=0 ;;
        --dry-run)   dry_run=1 ;;
        --allow-no-anomalies) allow_no_anomalies=1 ;;
        --verify)    verify_only=1 ;;
        -h|--help)   sed -n '2,22p' "$0"; exit 0 ;;
        -*)          echo "Unknown flag: $arg" >&2; exit 2 ;;
        *)           positional+=("$arg") ;;
    esac
done

die() { echo "ERROR: $*" >&2; exit 1; }

# env_value(), shared with ops/run-pipeline.sh.
. "$SCRIPT_DIR/ops/env.sh"
ENV_FILE="$SCRIPT_DIR/.env"

DEPLOY_HOST="${positional[0]:-${DEPLOY_HOST:-$(env_value DEPLOY_HOST)}}"
DEPLOY_PATH="${positional[1]:-${DEPLOY_PATH:-$(env_value DEPLOY_PATH)}}"
SITE_URL="${SITE_URL:-$(env_value SITE_URL)}"
CF_ZONE_ID="${CF_ZONE_ID:-$(env_value CF_ZONE_ID)}"
CF_API_TOKEN="${CF_API_TOKEN:-$(env_value CF_API_TOKEN)}"
: "${DEPLOY_PATH:=public_html}"
# UX-14: the private directory of the email alerts (subscriptions.sqlite and
# alerts-config.php). It sits outside the web root by default. The code deploy
# must never delete it, so it is excluded by name, not only by the *.sqlite pattern.
ALERTS_DIR="${ALERTS_DIR:-$(env_value ALERTS_DIR)}"
: "${ALERTS_DIR:=${DEPLOY_PATH}/../posturi-private}"
alerts_excludes=(--exclude='/posturi-private/' --exclude='/alerts-config.php' --exclude='/subscriptions.sqlite*')
case "$ALERTS_DIR" in
    "$DEPLOY_PATH"/*) alerts_excludes+=(--exclude="/${ALERTS_DIR#"$DEPLOY_PATH"/}/") ;;   # inside the web root
esac

if [[ -z "$DEPLOY_HOST" ]]; then
    echo "Usage: $0 user@host [remote_path] [--code-only|--data-only] [--no-export]"
    echo "   or: DEPLOY_HOST=user@host ./deploy-php.sh"
    echo "   or: set DEPLOY_HOST / DEPLOY_PATH in .env"
    exit 1
fi

# rsync --delete against the wrong path empties a home directory.
case "$DEPLOY_PATH" in
    ""|"/"|"."|".."|"~"|"~/") die "refusing to deploy to DEPLOY_PATH='$DEPLOY_PATH'" ;;
esac
if [[ "$DEPLOY_PATH" == "$HOME" || "$DEPLOY_PATH" == "$HOME/" ]]; then
    die "DEPLOY_PATH is this machine's home directory — that is never the remote target"
fi
if [[ "$DEPLOY_PATH" == "$HOME/"* ]]; then
    die "DEPLOY_PATH is '$DEPLOY_PATH' — an unquoted ~ expanded against the *local*
       home. The remote host has a different one. Quote it: '~/posturi.gov2.ro'"
fi

echo "==> Target: ${DEPLOY_HOST}:${DEPLOY_PATH}/"
if [[ $dry_run -eq 1 ]]; then
    echo "==> DRY RUN — nothing will be written"
    do_export=0          # a dry run has no business spending three minutes on 50 MB
fi

# ---------------------------------------------------------------------------
# Version markers (FIX-06)
# ---------------------------------------------------------------------------
# The CODE marker is stamped from git at code-deploy time, so the served
# /versiuni.json always names the exact checkout the host is running. Data-only
# pushes never touch it; code-only pushes never touch the data marker.

# The commit the PHP tree came from, `-dirty` when webapp-php/ holds uncommitted
# changes (DEPLOY-DIRTY): a code push from a dirty tree must not claim a clean
# commit on /versiuni.json. Gitignored files (the database, this stamp) don't count.
code_sha() {
    local sha
    sha=$(git -C "$SCRIPT_DIR" rev-parse --short HEAD 2>/dev/null) || { echo ""; return; }
    if [[ -n "$(git -C "$SCRIPT_DIR" status --porcelain -- webapp-php 2>/dev/null)" ]]; then
        sha="${sha}-dirty"
    fi
    echo "$sha"
}

# BETA-CACHE: Cloudflare keeps pages up to an hour (s-maxage in index.php), so
# every push purges this site's hostname. Optional — without CF_ZONE_ID and
# CF_API_TOKEN (a token with Zone → Cache Purge on the zone) the edge simply
# expires on its own. A failed purge warns and does not fail the deploy: the
# worst case is an hour of the previous version.
purge_edge() {
    [[ -n "$SITE_URL" ]] || return 0
    if [[ -z "$CF_ZONE_ID" || -z "$CF_API_TOKEN" ]]; then
        echo "    (CF_ZONE_ID / CF_API_TOKEN not set: Cloudflare cache not purged)"
        return 0
    fi
    local host resp
    host=$(printf '%s' "$SITE_URL" | sed -E 's#^[a-z]+://##; s#[/:].*$##')
    resp=$(curl -sS --max-time 30 -X POST \
        "https://api.cloudflare.com/client/v4/zones/${CF_ZONE_ID}/purge_cache" \
        -H "Authorization: Bearer ${CF_API_TOKEN}" \
        -H 'Content-Type: application/json' \
        --data "{\"hosts\":[\"${host}\"]}" 2>&1 || true)
    if printf '%s' "$resp" | grep -Eq '"success":[[:space:]]*true'; then
        echo "    Cloudflare cache purged for ${host}"
    else
        echo "    ⚠ Cloudflare purge failed (pages may be up to 1 h old): ${resp:0:300}"
    fi
}

local_data_built_at() {
    sqlite3 "$DB_FILE" "SELECT built_at FROM build_meta WHERE id=1;" 2>/dev/null || true
}

# Fetch the served /versiuni.json with cache bypass and print one field:
#   served_marker code            → the code SHA the host serves
#   served_marker data.built_at   → the data built_at the host serves
served_marker() {
    [ -n "$SITE_URL" ] || { echo ""; return; }
    curl -fsS -H 'Cache-Control: no-cache' --max-time 30 \
        "${SITE_URL%/}/versiuni.json" 2>/dev/null \
        | "$PYTHON" -c "
import json, sys
d = json.load(sys.stdin)
for key in '$1'.split('.'):
    if d is None: break
    d = d.get(key)
print(d or '')" 2>/dev/null || true
}

# Bounded retry: the shared host may serve the previous file for a moment.
verify_marker() {  # $1 = field, $2 = expected, $3 = label
    local field="$1" expected="$2" label="$3" got=""
    [ -n "$expected" ] || { echo "    (no local $label marker to compare — skipped)"; return 0; }
    for attempt in 1 2 3 4 5; do
        got="$(served_marker "$field")"
        [ "$got" = "$expected" ] && break
        sleep 5
    done
    if [ "$got" != "$expected" ]; then
        echo "    ✗ $label mismatch: served '$got', expected '$expected'"
        return 1
    fi
    echo "    ✓ $label verified: $expected"
    return 0
}


# --verify: nothing is pushed — report the drift between this checkout/build
# and what the host serves, and exit non-zero when a release is pending.
# Placed after the marker helpers below; defined here for readability.
if [[ $verify_only -eq 1 ]]; then
    [[ -n "$SITE_URL" ]] || die "--verify needs SITE_URL"
    echo "==> Comparing local markers against ${SITE_URL} (nothing is pushed)"
    drift=0
    local_code="$(code_sha)"
    served_code="$(served_marker code)"
    if [[ -z "$local_code" ]]; then
        echo "    local code marker: none (outside a git checkout)"
    elif [[ "$local_code" != "$served_code" ]]; then
        echo "    ✗ CODE release pending: local $local_code, served ${served_code:-none}"
        drift=1
    else
        echo "    ✓ code in sync: $local_code"
    fi
    local_built="$(local_data_built_at)"
    served_built="$(served_marker data.built_at)"
    if [[ -z "$local_built" ]]; then
        echo "    local data marker: none (no local build_meta)"
    elif [[ "$local_built" != "$served_built" ]]; then
        echo "    ✗ DATA release pending: local built $local_built, served ${served_built:-none}"
        drift=1
    else
        echo "    ✓ data in sync: built $local_built"
    fi
    exit $drift
fi

# ---------------------------------------------------------------------------
# Build
# ---------------------------------------------------------------------------

if [[ $deploy_code -eq 1 && ! -f "$SCRIPT_DIR/webapp-php/static/app.css" ]]; then
    die "webapp-php/static/app.css is missing — run 'npm run css' first."
fi

if [[ $deploy_data -eq 1 && $do_export -eq 1 ]]; then
    echo "==> Exporting PostgreSQL -> SQLite (active only)..."
    "$PYTHON" "$SCRIPT_DIR/export-to-sqlite.py" --active-only --out "$DB_FILE"
fi

# The export enforces its own floors, but --no-export means somebody else built this
# file. Never ship one that cannot be opened or has nothing in it.
if [[ $deploy_data -eq 1 ]]; then
    [[ -f "$DB_FILE" ]] || die "$DB_FILE not found — drop --no-export, or run export-to-sqlite.py"
    if command -v sqlite3 >/dev/null 2>&1; then
        integrity=$(sqlite3 "$DB_FILE" "PRAGMA integrity_check;" 2>&1 | head -n 1)
        [[ "$integrity" == "ok" ]] || die "$DB_FILE fails integrity_check: $integrity"
        rows=$(sqlite3 "$DB_FILE" "SELECT COUNT(*) FROM job_postings;" 2>/dev/null || echo 0)
        [[ "$rows" -gt 0 ]] || die "$DB_FILE has no job_postings — refusing to deploy an empty site"
        built=$(sqlite3 "$DB_FILE" "SELECT built_at FROM build_meta WHERE id=1;" 2>/dev/null || true)
        # Only ops/anomaly-survey.py --write-table writes these two tables. A fresh
        # export has neither, and the site would show no signals (OPS-ANOMALY-DEPLOY).
        has_signals=$(sqlite3 "$DB_FILE" "SELECT COUNT(*) FROM sqlite_master WHERE type='table' AND name='anomaly_signals';" 2>/dev/null || echo 0)
        has_checks=$(sqlite3 "$DB_FILE" "SELECT COUNT(*) FROM sqlite_master WHERE type='table' AND name='anomaly_checks';" 2>/dev/null || echo 0)
        anomaly_tables=$((has_signals + has_checks))
        n_signals=-; n_checks=-
        [[ $has_signals -eq 1 ]] && n_signals=$(sqlite3 "$DB_FILE" "SELECT COUNT(*) FROM anomaly_signals;" 2>/dev/null || echo "?")
        [[ $has_checks -eq 1 ]] && n_checks=$(sqlite3 "$DB_FILE" "SELECT COUNT(*) FROM anomaly_checks;" 2>/dev/null || echo "?")
        echo "==> Database: ${rows} postings, built ${built:-unknown}, ${n_signals} anomaly signals, ${n_checks} anomaly checks"
        if [[ $anomaly_tables -ne 2 ]]; then
            if [[ $allow_no_anomalies -eq 1 ]]; then
                echo "WARNING: $DB_FILE has ${anomaly_tables} of 2 anomaly tables — the site will show no signals."
            else
                die "$DB_FILE has ${anomaly_tables} of 2 anomaly tables — the site would show no signals.
       Run: $PYTHON ops/anomaly-survey.py webapp-php/posturi.sqlite --write-table --json data/anomaly-survey.json --csv data/anomaly-survey.csv [--index-csv data/posturi_gov_ro.csv]
       Or pass --allow-no-anomalies to deploy without signals."
            fi
        fi
    fi
fi

# ---------------------------------------------------------------------------
# Deploy
# ---------------------------------------------------------------------------

rsync_common=(-avz --no-perms --no-owner --no-group --omit-dir-times)
if [[ $dry_run -eq 1 ]]; then rsync_common+=(--dry-run); fi

if [[ $deploy_code -eq 1 ]]; then
    # Stamp the code marker before the push; the file is gitignored, so a
    # checkout without it simply has no marker until its first code deploy.
    if [[ $dry_run -eq 0 ]]; then
        code_sha > "$SCRIPT_DIR/webapp-php/static/code-version.txt"
    fi
    echo "==> Deploying code (PHP, static, .htaccess)"
    # Excluding *.sqlite* also protects it from --delete: the live database is not
    # ours to remove, and assets/, router.php and tests/ are development-only —
    # the fixture tests spawn servers and must never be web-requestable.
    rsync "${rsync_common[@]}" --delete \
        --exclude='.DS_Store' \
        --exclude='*.sw[op]' \
        --exclude='*~' \
        --exclude='assets/' \
        --exclude='router.php' \
        --exclude='tests/' \
        --exclude='*.sqlite' \
        --exclude='/history.sqlite*' \
        --exclude='*.sqlite-wal' \
        --exclude='*.sqlite-shm' \
        "${alerts_excludes[@]}" \
        "$SCRIPT_DIR/webapp-php/" \
        "${DEPLOY_HOST}:${DEPLOY_PATH}/"
fi

if [[ $deploy_data -eq 1 ]]; then
    echo "==> Deploying database"
    if [[ $dry_run -eq 0 ]]; then
        # Left over from when the export shipped a WAL database. A -wal describing a
        # file that rsync has since replaced reads as "disk image is malformed".
        ssh "$DEPLOY_HOST" \
            "rm -f ${DEPLOY_PATH}/posturi.sqlite-wal ${DEPLOY_PATH}/posturi.sqlite-shm"
    fi
    # No --delete, and no --inplace: rsync writes a temp file and renames it over the
    # target, so a request served mid-transfer still sees the whole previous database.
    rsync "${rsync_common[@]}" \
        "$DB_FILE" \
        "${DEPLOY_HOST}:${DEPLOY_PATH}/posturi.sqlite"
    # ALERT-BUILDER: the history file goes the same way (temp file, then rename). A failed
    # upload warns and does not fail the deploy: the builder shows "istoric indisponibil" without it.
    if [[ -f "$HISTORY_FILE" ]]; then
        echo "==> Deploying history.sqlite"
        if [[ $dry_run -eq 0 ]]; then
            ssh "$DEPLOY_HOST" "rm -f ${DEPLOY_PATH}/history.sqlite-wal ${DEPLOY_PATH}/history.sqlite-shm" || true
        fi
        rsync "${rsync_common[@]}" "$HISTORY_FILE" "${DEPLOY_HOST}:${DEPLOY_PATH}/history.sqlite" \
            || echo "    ⚠ history.sqlite upload failed — the alert builder keeps the previous history"
    fi
fi

# ---------------------------------------------------------------------------
# Verify — the served markers, not just an HTTP 200
# ---------------------------------------------------------------------------

if [[ $dry_run -eq 0 ]]; then
    echo "==> Purging the edge cache"
    purge_edge
fi

if [[ $dry_run -eq 0 && -n "$SITE_URL" ]]; then
    echo "==> Checking ${SITE_URL}"
    code=$(curl -fsS -o /dev/null -w '%{http_code}' --max-time 30 "$SITE_URL" || echo "000")
    [[ "$code" == "200" ]] || die "site returned HTTP ${code} after deploy"
    echo "    HTTP 200"

    verify_failed=0
    if [[ $deploy_code -eq 1 ]]; then
        verify_marker code "$(code_sha)" "code" || verify_failed=1
    fi
    if [[ $deploy_data -eq 1 ]]; then
        # A data-only push (the VPS cron) can land on a host still running code
        # from before /versiuni.json existed (FIX-06). That host cannot report
        # a marker, so a 404 there means "unverifiable", not "mismatch" —
        # failing would block every unattended run until the next code deploy
        # (REV-15). A code push ships the endpoint, so it must answer.
        endpoint=$(curl -sS -o /dev/null -w '%{http_code}' -H 'Cache-Control: no-cache' \
            --max-time 30 "${SITE_URL%/}/versiuni.json" 2>/dev/null || echo "000")
        if [[ $deploy_code -eq 0 && "$endpoint" == "404" ]]; then
            echo "    ⚠ data built_at not verified: the host serves code without /versiuni.json"
            echo "      (pre-FIX-06). Run ./deploy-php.sh --code-only from the dev machine."
        else
            verify_marker "data.built_at" "$(local_data_built_at)" "data built_at" || verify_failed=1
        fi
    fi
    [[ $verify_failed -eq 0 ]] || die "served version markers do not match this push"
fi

echo "==> Done."
