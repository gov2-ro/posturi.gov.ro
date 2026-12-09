<?php
/**
 * ALERT-BUILDER — /alerte/nou/: build an alert for any filter, see its history, then subscribe.
 *
 * Brief: docs/briefs/2026-12-09-alert-builder-history.md. The list hides an option that no active
 * posting matches. A reader cannot subscribe to a filter that they cannot see. The builder shows
 * every option: the fixed vocabularies of the code, plus the values that history.sqlite holds.
 *
 * The history is history.sqlite (export-to-sqlite.py --history): every posting, the job_postings
 * schema of posturi.sqlite, no long texts, no FTS. build_filters() runs on it unchanged.
 */
declare(strict_types=1);

require_once __DIR__ . '/v5.php';

/** First month of the history. The months before it are not continuous in the data. */
const AB_HISTORY_FROM = '2026-05';
/** Below this many postings in the whole history, the page says "rar" and draws no chart. */
const AB_RARE_BELOW = 10;
/** A salary median rests on this many figures or more; below it the page says so. */
const AB_SALARY_MIN_FIGURES = 5;
/** The most rows of the lists "Active acum" and "Anunțuri închise" (ALERT-BUILDER-UI). */
const AB_ROWS = 30;

/**
 * The upper end of the pay figure that SALARY_EXPR gives the lower end of, from the same source: the range of
 * the law in force (`pay_max`), else the stated maximum, else the estimate. A source without a maximum gives
 * its lower end. On 2026-11-23, 61% of the postings with a figure had a range, the top 1.49 times the bottom
 * on average (up to 4.5), so the lower end alone reads as a starting pay.
 */
const AB_SALARY_HIGH_EXPR = 'CASE WHEN j.project_hire = 1 THEN ' . PROJECT_MONTH_EXPR . '
    WHEN j.pay_min IS NOT NULL THEN MAX(j.pay_min, COALESCE(j.pay_max, j.pay_min))
    WHEN j.inf_salary_min IS NOT NULL THEN MAX(j.inf_salary_min, COALESCE(j.inf_salary_max, j.inf_salary_min))
    ELSE MAX(j.sal_min, COALESCE(j.sal_max, j.sal_min)) END';

/**
 * Parameters of the list that the builder does not offer, with the reason. A test checks that every
 * parameter of QUERY_SCALARS, MULTI_PARAMS and QUERY_FACETS is in the builder or here.
 */
const AB_LEFT_OUT = [
    'page' => 'view', 'sort' => 'view', 'title' => 'view',
    'status' => 'the alert is for the open postings; the history counts all of them',
    'expires_after' => 'a date of today', 'expires_before' => 'a date of today',
    'published' => 'one day', 'employer' => 'scope of an employer page', 'employer_id' => 'scope of an employer page',
    'schema' => 'pipeline diagnostic', 'anomaly' => 'pipeline diagnostic', 'stage' => 'dropped from the list',
    'eqf' => 'the study level says it', 'seniority' => 'dropped from the list', 'work_type' => 'dropped from the list',
    'type' => 'dropped from the list', 'categorie' => 'dropped from the list',
    'loc' => 'needs a county first', 'skill_mode' => 'sent with the skills',
    'family_not' => 'exclusion', 'occupation_not' => 'exclusion', 'inst_not' => 'exclusion', 'sector_not' => 'exclusion',
    'regime_not' => 'exclusion', 'funding_not' => 'exclusion', 'duration_not' => 'exclusion', 'isced_not' => 'exclusion',
    'skill_not' => 'exclusion', 'lang_not' => 'exclusion', 'credential_not' => 'exclusion', 'domain_not' => 'exclusion',
    'cor_not' => 'exclusion', 'studies_level_not' => 'exclusion', 'exp_level_not' => 'exclusion',
];

/**
 * The groups of the form, in the order of the filter list. Keys:
 *   param  the list parameter (the form field is param_field($param))
 *   label  the Romanian name of the group
 *   kind   check (checkboxes) | pick (text fields with a datalist, for a long list) | switch | text | computer
 *   vocab  value => label of the fixed vocabulary (check) ; col: the column of job_postings that holds more values
 *   json   a posting_roles / job_postings column with a JSON array of values (pick)
 *
 * @return list<array<string,mixed>>
 */
function ab_groups(): array {
    $net = [];
    foreach (SALARY_NET_BUCKETS as $b) $net[$b['key']] = $b['label'];
    $net[SALARY_NONE] = SALARY_NONE_LABEL;
    $exp = [];
    foreach (EXP_BUCKETS as $b) $exp[$b['key']] = $b['label'];
    $studies = [];
    foreach (array_reverse(STUDIES_ORDER) as $k) $studies[$k] = STUDIES_LABELS[$k] ?? $k;
    $funding = FUNDING_SOURCE_LABELS;
    unset($funding['nespecificat']);
    // The phase B values read the anomaly tables, which history.sqlite does not hold.
    $interes = array_diff_key(INTERES_LABELS, array_flip(INTERES_PHASE_B));
    $langs = [];
    foreach (LANGUAGE_NAMES as $k => $v) if ($k !== 'de-at') $langs[$k] = $v;
    return [
        ['param' => 'q', 'label' => 'Cuvinte căutate', 'kind' => 'text',
         'help' => 'Alerta caută cuvintele în titlu, angajator și text. Istoricul nu le folosește.'],
        ['param' => 'judet', 'label' => 'Județ', 'kind' => 'check', 'vocab' => judet_names_sorted(), 'col' => 'judet_slug'],
        ['param' => 'family', 'label' => 'Domeniu profesional', 'kind' => 'check', 'vocab' => [], 'col' => 'inf_profession_family', 'skip' => ['altele']],
        ['param' => 'inst', 'label' => 'Instituție', 'kind' => 'check', 'vocab' => EMPLOYER_KIND_LABELS, 'col' => 'employer_kind'],
        ['param' => 'sector', 'label' => 'Sector angajator', 'kind' => 'check', 'vocab' => EMPLOYER_SECTOR_LABELS, 'col' => 'v4_employer_sector'],
        ['param' => 'employer_cat', 'label' => 'Nivel angajator', 'kind' => 'check', 'vocab' => [], 'col' => 'employer_category'],
        ['param' => 'cor', 'label' => 'Grupă ocupațională', 'kind' => 'check', 'vocab' => ISCO_GROUP_LABELS],
        ['param' => 'occupation', 'label' => 'Ocupație', 'kind' => 'pick', 'col' => 'occ_canonical',
         'help' => 'Scrie începutul și alege din listă.'],
        ['param' => 'salary_bucket', 'label' => 'Salariu net lunar', 'kind' => 'check', 'vocab' => $net],
        ['param' => 'studies_level', 'label' => 'Nivel de studii', 'kind' => 'check', 'vocab' => $studies],
        ['param' => 'isced', 'label' => 'Domeniu de studii', 'kind' => 'check', 'vocab' => ISCED_FIELD_LABELS],
        ['param' => 'exp_level', 'label' => 'Experiență minimă', 'kind' => 'check', 'vocab' => $exp],
        ['param' => 'interes', 'label' => 'Posturi interesante', 'kind' => 'check', 'vocab' => $interes],
        ['param' => 'level', 'label' => 'Funcție', 'kind' => 'check', 'vocab' => JOB_LEVEL_LABELS],
        ['param' => 'regime', 'label' => 'Tip funcție', 'kind' => 'check', 'vocab' => JOB_REGIME_LABELS, 'col' => 'job_regime'],
        ['param' => 'duration', 'label' => 'Contract', 'kind' => 'check', 'vocab' => CONTRACT_DURATION_LABELS, 'col' => 'v3_contract_duration'],
        ['param' => 'schedule', 'label' => 'Program de lucru', 'kind' => 'check', 'vocab' => SCHEDULE_LABELS, 'col' => 'v3_schedule'],
        ['param' => 'remote', 'label' => 'Telemuncă sau hibrid', 'kind' => 'switch'],
        ['param' => 'shift', 'label' => 'Ture, gărzi sau weekend', 'kind' => 'switch'],
        ['param' => 'parttime', 'label' => 'Fracțiune de normă precizată', 'kind' => 'switch'],
        ['param' => 'temp_vacant', 'label' => 'Post temporar vacant', 'kind' => 'switch'],
        ['param' => 'remote_apply', 'label' => 'Depunere fără deplasare (e-mail, poștă, online)', 'kind' => 'switch'],
        ['param' => 'has_salary', 'label' => 'Doar anunțuri cu salariu estimat', 'kind' => 'switch'],
        ['param' => 'computer', 'label' => 'Calculator', 'kind' => 'computer'],
        ['param' => 'recruitment', 'label' => 'Tip concurs', 'kind' => 'check', 'vocab' => RECRUITMENT_KIND_SHORT, 'col' => 'v5_recruitment_kind'],
        ['param' => 'funding', 'label' => 'Finanțare', 'kind' => 'check', 'vocab' => $funding, 'col' => 'funding_kind', 'skip' => ['nespecificat']],
        ['param' => 'domain', 'label' => 'Domeniu de activitate', 'kind' => 'check', 'vocab' => POLICY_DOMAIN_LABELS],
        ['param' => 'lang', 'label' => 'Limbi străine', 'kind' => 'check', 'vocab' => $langs],
        ['param' => 'skill', 'label' => 'Competențe', 'kind' => 'pick', 'json' => 'posting_roles.skills',
         'help' => 'Scrie începutul și alege din listă. Poți alege până la trei.'],
        ['param' => 'medspec', 'label' => 'Specialitate medicală', 'kind' => 'pick', 'json' => 'job_postings.med_specialty'],
        ['param' => 'credential', 'label' => 'Documente necesare', 'kind' => 'check', 'vocab' => CREDENTIAL_KIND_LABELS],
    ];
}

/**
 * The exclusions (`family_not`, `isced_not`, ...): no control in the form, but an example of the landing page can use
 * them, so the builder keeps them (a hidden input and a chip) and the search is exactly the search of the example.
 */
function ab_extra_params(): array {
    return array_keys(array_filter(AB_LEFT_OUT, fn($why) => $why === 'exclusion'));
}

/** The parameters of the builder, in form order. */
function ab_params(): array {
    return array_column(ab_groups(), 'param');
}

/** The connection that reads the option values: the history file, else the live database. */
function ab_values_db(): PDO {
    return history_db() ?? db();
}

/**
 * The options of a `check` group: the fixed vocabulary, then the values that the data holds and
 * the vocabulary lacks (labelled by filter_value_label()). A value seen once is offered.
 *
 * @return list<array{val:string,label:string}>
 */
function ab_options(array $g): array {
    $out = [];
    foreach ((array)($g['vocab'] ?? []) as $v => $label) $out[(string)$v] = (string)$label;
    $col = $g['col'] ?? null;
    if ($col !== null) {
        try {
            $st = ab_values_db()->query("SELECT DISTINCT $col FROM job_postings WHERE $col IS NOT NULL AND $col != ''");
            $found = [];
            foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $v) {
                $v = (string)$v;
                if (in_array($v, $g['skip'] ?? [], true) || isset($out[$v])) continue;
                if ($g['param'] === 'employer_cat' && preg_match('/^Func/u', $v)) continue;   // as the list: the regime has its own group
                $found[$v] = filter_value_label($g['param'], $v);
            }
            uasort($found, fn($a, $b) => strcmp(ro_sort_key($a), ro_sort_key($b)));
            $out += $found;
        } catch (Throwable $e) {
            // An older file without the column: the vocabulary alone.
        }
    }
    $list = [];
    foreach ($out as $v => $label) $list[] = ['val' => (string)$v, 'label' => $label];
    return $list;
}

/**
 * The values of a `pick` group, for its datalist: the distinct values, most frequent first.
 *
 * @return list<string>
 */
function ab_pick_values(array $g, int $limit = 600): array {
    try {
        $db = ab_values_db();
        if (isset($g['col'])) {
            $st = $db->query("SELECT {$g['col']} AS v, COUNT(*) AS n FROM job_postings WHERE {$g['col']} != '' GROUP BY 1 ORDER BY n DESC LIMIT $limit");
        } else {
            [$table, $col] = explode('.', (string)$g['json']);
            $st = $db->query("SELECT value AS v, COUNT(*) AS n FROM $table, json_each($table.$col)
                              WHERE $table.$col IS NOT NULL AND $table.$col != '[]' AND value != '' GROUP BY 1 ORDER BY n DESC LIMIT $limit");
        }
        return array_map('strval', $st->fetchAll(PDO::FETCH_COLUMN));
    } catch (Throwable $e) {
        return [];
    }
}

/**
 * The filters of a request, read from a query array that validated_query() has checked: only the
 * parameters of the form, without empty values. `skill_mode` goes with the skills only.
 */
function ab_filters(array $valid): array {
    $keep = [];
    foreach (array_merge(ab_params(), ab_extra_params()) as $p) {
        if (isset($valid[$p])) $keep[$p] = $valid[$p];
    }
    if (isset($valid['skill_mode'])) $keep['skill_mode'] = $valid['skill_mode'];
    $keep = clean_query($keep);
    if (empty($keep['skill'])) unset($keep['skill_mode']);
    if (isset($keep['skill_mode']) && $keep['skill_mode'] !== 'any') unset($keep['skill_mode']);   // 'all' is the default of the group
    return $keep;
}

/**
 * The address of the builder for a list search, or null when the builder cannot show the same search: no filter, or a
 * filter that it does not offer (AB_LEFT_OUT: a status, a date, an employer).
 */
function ab_url_for(array $get): ?string {
    $valid = clean_query(array_intersect_key($get, array_flip(array_merge(QUERY_SCALARS, MULTI_PARAMS, QUERY_FACETS))));
    $kept = ab_filters($valid);
    $lost = array_diff_key($valid, $kept, array_flip(['page', 'sort', 'title', 'skill_mode']));
    return $kept && !$lost ? '/alerte/nou/?' . search_key($kept) : null;
}

/** The months of the history, from AB_HISTORY_FROM to the month of $today (Y-m-d), oldest first. */
function ab_months(string $today): array {
    $out = [];
    $d = new DateTimeImmutable(AB_HISTORY_FROM . '-01');
    $end = new DateTimeImmutable(substr($today, 0, 7) . '-01');
    for (; $d <= $end; $d = $d->modify('+1 month')) $out[] = $d->format('Y-m');
    return $out;
}

/**
 * The FROM/WHERE parts of the active postings that match the filters, on the live database: the same
 * rule as the list (build_filters() under the default status, the text search through the FTS table).
 *
 * @return array{join:string, where:string, binds:list<mixed>}
 */
function ab_active_parts(array $params): array {
    $f = build_filters($params);
    $w = $f['where'];
    $b = $f['binds'];
    $join = '';
    if ($f['fts'] && ($m = fts_query((string)$params['q'])) !== '') {
        $join = 'JOIN job_postings_fts fts ON fts.rowid = j.id';
        $w[] = 'job_postings_fts MATCH ?';
        $b[] = $m;
    }
    return ['join' => $join, 'where' => $w ? ' WHERE ' . implode(' AND ', $w) : '', 'binds' => $b];
}

/** The postings that match the filters today, on the live database (the same count as the list). */
function ab_active_count(array $params): int {
    $a = ab_active_parts($params);
    $st = db()->prepare('SELECT COUNT(*) FROM job_postings j ' . $a['join'] . $a['where']);
    $st->execute($a['binds']);
    return (int)$st->fetchColumn();
}

/** The newest active postings that match the filters, at most AB_ROWS (rows of job_postings). */
function ab_active_rows(array $params): array {
    $a = ab_active_parts($params);
    $st = db()->prepare('SELECT j.* FROM job_postings j ' . $a['join'] . $a['where'] . ' ORDER BY j.published_at DESC, j.id DESC LIMIT ' . AB_ROWS);
    $st->execute($a['binds']);
    return $st->fetchAll();
}

/**
 * The past postings that match the filters: the closed ones of the history file, newest first, at most
 * AB_ROWS, from AB_HISTORY_FROM. The text search `q` does not apply (the history has no FTS). Each row has `href`
 * (our page when the live database holds the id in job_postings or archived_postings, else the source URL
 * on posturi.gov.ro) and `ours`. A row that the live database holds as open is dropped: it is in "Active acum".
 *
 * @return array{available:bool, rows:list<array<string,mixed>>, total:int}
 */
function ab_past(array $params): array {
    $none = ['available' => false, 'rows' => [], 'total' => 0];
    $h = history_db();
    if (!$h) return $none;
    $p = array_diff_key($params, array_flip(['q', 'page', 'sort', 'title', 'status']));
    $p['status'] = 'all';
    try {
        $f = build_filters($p);
        $w = $f['where'];
        $w[] = 'j.published_at >= ?';
        $w[] = 'j.application_status NOT IN (' . OPEN_STATUS_SQL . ')';
        $binds = array_merge($f['binds'], [AB_HISTORY_FROM . '-01']);
        $st = $h->prepare('SELECT COUNT(*) FROM job_postings j WHERE ' . implode(' AND ', $w));
        $st->execute($binds);
        $total = (int)$st->fetchColumn();
        $st = $h->prepare('SELECT j.* FROM job_postings j WHERE ' . implode(' AND ', $w) . ' ORDER BY j.published_at DESC, j.id DESC LIMIT ' . AB_ROWS);
        $st->execute($binds);
        $rows = $st->fetchAll();
    } catch (Throwable $e) {
        return $none;
    }
    // One query on the live database for the 30 ids: the page of the posting, and whether it is open there.
    $ids = array_map(fn($r) => (int)$r['id'], $rows);
    $live = [];
    $archived = [];
    if ($ids) {
        try {
            $in = implode(',', $ids);
            foreach (db()->query("SELECT id, application_status AS s FROM job_postings WHERE id IN ($in)") as $r) $live[(int)$r['id']] = (string)$r['s'];
            foreach (db()->query("SELECT id FROM archived_postings WHERE id IN ($in)") as $r) $archived[(int)$r['id']] = true;
        } catch (Throwable $e) {
            // A live database without archived_postings: the source link.
        }
    }
    $out = [];
    foreach ($rows as $r) {
        $id = (int)$r['id'];
        if (isset($live[$id]) && in_array($live[$id], ['confirmed_open', 'unconfirmed', 'unknown'], true)) continue;
        $ours = isset($live[$id]) || isset($archived[$id]);
        $r['ours'] = $ours;
        $r['href'] = $ours ? job_url($r) : (string)($r['url'] ?? '');
        $out[] = $r;
    }
    return ['available' => true, 'rows' => $out, 'total' => $total];
}

/**
 * home_combos(), kept in a file in the temp directory for as long as the database file does not change. The list
 * runs about ten count queries (0.2 s on the full export), and the builder asks for it on every change of a filter.
 * The key is the path, the size and the time of the database, and the time of helpers.php (home_combos()); a new export
 * or a new release gives a new file. A missing or unwritable
 * temp directory only costs the queries.
 */
function ab_combos(): array {
    static $mem = null;
    if ($mem !== null) return $mem;
    $db = getenv('POSTURI_DB') ?: __DIR__ . '/../posturi.sqlite';
    $file = sys_get_temp_dir() . '/posturi-combos-' . md5($db . '|' . (string)@filemtime($db) . '|' . (string)@filesize($db) . '|' . (string)@filemtime(__DIR__ . '/../helpers.php')) . '.json';
    $j = is_file($file) ? json_decode((string)@file_get_contents($file), true) : null;
    if (!is_array($j)) {
        $j = home_combos();
        $tmp = $file . '.' . getmypid();
        if (@file_put_contents($tmp, json_encode($j, JSON_UNESCAPED_UNICODE)) !== false) @rename($tmp, $file);
    }
    return $mem = $j;
}

/**
 * The examples: the ready-made searches of the landing page (home_combos(): the same list, params and keys), as links to
 * the builder. `current` is true when $key is the search key of the example. `n` is the count that the home page shows.
 *
 * @return list<array{title:string,params:array,n:int,key:string,href:string,current:bool}>
 */
function ab_examples(string $key): array {
    $out = [];
    foreach (ab_combos() as $c) {
        $k = search_key($c['params']);
        $out[] = ['title' => (string)$c['title'], 'params' => $c['params'], 'n' => (int)$c['n'], 'key' => $k,
                  'href' => '/alerte/nou/?' . $k, 'current' => $key !== '' && $k === $key];
    }
    return $out;
}

/**
 * The history of a search: postings published in each month from AB_HISTORY_FROM, and the median pay.
 *
 * Counts postings, not `nr_posturi` (DATA-NR-POSTURI). All postings count, closed ones too (status
 * `all`). The text search `q` is ignored: history.sqlite has no FTS. The pay is SALARY_EXPR, the
 * figure that the salary filter and the list use (stated pay, else the estimate); the median is of
 * the lower end of the gross figure, shown as net with net_from_gross().
 *
 * @return array{available:bool, months:list<array<string,mixed>>, total:int, q_ignored:bool, built:?string}
 */
function ab_history(array $params, string $today): array {
    $none = ['available' => false, 'months' => [], 'total' => 0, 'q_ignored' => false, 'built' => null];
    $h = history_db();
    if (!$h) return $none;
    $q_ignored = trim((string)($params['q'] ?? '')) !== '';
    $p = array_diff_key($params, array_flip(['q', 'page', 'sort', 'title', 'status']));
    $p['status'] = 'all';
    $months = array_fill_keys(ab_months($today), ['n' => 0, 'figures' => [], 'highs' => []]);
    try {
        $f = build_filters($p);
        $w = $f['where'];
        $w[] = 'j.published_at >= ?';
        $st = $h->prepare('SELECT substr(j.published_at, 1, 7) AS m, CAST(' . SALARY_EXPR . ' AS REAL) AS s, CAST(' . AB_SALARY_HIGH_EXPR . ' AS REAL) AS s_hi FROM job_postings j WHERE ' . implode(' AND ', $w));
        $st->execute(array_merge($f['binds'], [AB_HISTORY_FROM . '-01']));
        foreach ($st->fetchAll() as $r) {
            if (!isset($months[$r['m']])) continue;
            $months[$r['m']]['n']++;
            if ($r['s'] !== null && (float)$r['s'] > 0) {
                $months[$r['m']]['figures'][] = (float)$r['s'];
                $months[$r['m']]['highs'][] = max((float)$r['s'], (float)($r['s_hi'] ?? 0));
            }
        }
        $built = $h->query('SELECT built_at FROM build_meta WHERE id = 1')->fetchColumn() ?: null;
    } catch (Throwable $e) {
        // A filter that the history file cannot answer (for example a column it lacks).
        return $none;
    }
    $out = [];
    $total = 0;
    $current = substr($today, 0, 7);
    foreach ($months as $m => $v) {
        $c = count($v['figures']);
        // Each end has its own median.
        $med = static function (array $fig): float {
            sort($fig);
            $n = count($fig);
            return $n % 2 ? $fig[intdiv($n, 2)] : ($fig[$n / 2 - 1] + $fig[$n / 2]) / 2;
        };
        $net = static fn(float $g): int => (int)(round(net_from_gross($g) / 10) * 10);
        $ok = $c > 0;
        $out[] = [
            'month' => $m, 'n' => $v['n'], 'figures' => $c,
            'net' => $ok ? $net($med($v['figures'])) : null,
            'net_hi' => $ok ? $net($med($v['highs'])) : null,
            'partial' => $m === $current,
        ];
        $total += $v['n'];
    }
    return ['available' => true, 'months' => $out, 'total' => $total, 'q_ignored' => $q_ignored, 'built' => $built ? (string)$built : null];
}

/** "mai 2026" for 2026-05. */
function ab_month_label(string $ym): string {
    static $names = ['', 'ianuarie', 'februarie', 'martie', 'aprilie', 'mai', 'iunie', 'iulie', 'august', 'septembrie', 'octombrie', 'noiembrie', 'decembrie'];
    return $names[(int)substr($ym, 5, 2)] . ' ' . substr($ym, 0, 4);
}

/**
 * The note about the months before HISTORY_COMPLETE_SINCE, or null when every month of $months is complete. The month names
 * come from the data and the constant, not from a fixed text.
 *
 * @param list<array<string,mixed>> $months the months of ab_history()
 */
function ab_incomplete_note(array $months): ?string {
    $bad = array_values(array_filter(array_column($months, 'month'), fn($m) => $m < HISTORY_COMPLETE_SINCE));
    if (!$bad) return null;
    [$first, $last] = [ab_month_label($bad[0]), ab_month_label($bad[count($bad) - 1])];
    if (count($bad) === 1) return "Luna $first este incompletă: colectarea nu rula zilnic atunci, deci numărul anunțurilor este mai mic decât în realitate. Datele sunt complete din " . ab_month_label(HISTORY_COMPLETE_SINCE) . '.';
    if (substr($first, -4) === substr($last, -4)) $first = substr($first, 0, -5);   // "mai–august 2026"
    return "Lunile {$first}–{$last} sunt incomplete: colectarea nu rula zilnic atunci, deci numărul anunțurilor este mai mic decât în realitate. Datele sunt complete din " . ab_month_label(HISTORY_COMPLETE_SINCE) . '.';
}

/** Short month names of the x axis of the charts. */
const AB_MONTH_SHORT = ['', 'ian', 'feb', 'mar', 'apr', 'mai', 'iun', 'iul', 'aug', 'sep', 'oct', 'nov', 'dec'];

/** The top of a count axis: 1, 2 or 5 times a power of ten, at least 4 (the middle gridline is then a whole number). */
function ab_nice_max(int $v): int {
    if ($v <= 4) return 4;
    $e = 10 ** (int)floor(log10($v));
    $f = $v / $e;
    return (int)(($f <= 1 ? 1 : ($f <= 2 ? 2 : ($f <= 5 ? 5 : 10))) * $e);
}

/**
 * The geometry of the two charts of the history (ALERT-BUILDER-V3), in one 380 x 150 box each, on the same month axis.
 * No absolute minimum or maximum: the ranges reach 4.5 times the starting pay, so the extremes are outliers.
 * Chart "n": the postings of each month (a line from 0). Chart "pay": the median net pay, the starting and the maximum
 * median, with a band between; a month with no figure is a gap. The current month is partial: a hollow point and a
 * dashed last segment.
 *
 * @param list<array<string,mixed>> $months rows of ab_history()['months']
 */
function ab_charts(array $months): array {
    [$w, $h, $x0, $x1, $top, $bot] = [380, 150, 38, 304, 14, 112];
    $m = count($months);
    $x = static fn(int $i): float => round($m > 1 ? $x0 + $i * ($x1 - $x0) / ($m - 1) : ($x0 + $x1) / 2, 2);
    $xs = [];
    foreach ($months as $i => $mo) $xs[] = ['x' => $x($i), 'label' => AB_MONTH_SHORT[(int)substr($mo['month'], 5, 2)], 'partial' => (bool)$mo['partial']];
    $fmt = static fn(int $v): string => number_format($v, 0, ',', '.');
    $label = static fn(array $mo): string => ab_month_label($mo['month']) . ($mo['partial'] ? ' (în curs)' : '');

    // ---- the count ----
    $top_n = ab_nice_max(max(array_column($months, 'n')));
    $yn = static fn(float $v): float => round($top + (1 - $v / $top_n) * ($bot - $top), 2);
    $np = [];
    foreach ($months as $i => $mo) {
        $np[] = ['x' => $x($i), 'y' => $yn($mo['n']), 'partial' => $mo['partial'],
                 'title' => $label($mo) . ': ' . ($mo['n'] === 1 ? '1 anunț' : $fmt($mo['n']) . ' anunțuri')];
    }
    $n = ['ticks' => array_map(fn($v) => ['y' => $yn($v), 'label' => $fmt((int)$v)], [0, $top_n / 2, $top_n]), 'points' => $np];

    // ---- the pay ----
    $vals = [];
    foreach ($months as $mo) {
        if ($mo['net'] === null) continue;
        $vals[] = $mo['net'];
        $vals[] = max($mo['net'], (int)$mo['net_hi']);
    }
    $pay = ['ticks' => [], 'points' => [], 'has' => (bool)$vals, 'labels' => []];
    if ($vals) {
        $lo = (int)(floor(min($vals) * 0.92 / 500) * 500);
        $hi = (int)(ceil(max($vals) * 1.06 / 500) * 500);
        if ($hi - $lo < 1000) $hi = $lo + 1000;
        $yp = static fn(float $v): float => round($top + ($hi - $v) / ($hi - $lo) * ($bot - $top), 2);
        $pay['ticks'] = array_map(fn($v) => ['y' => $yp($v), 'label' => $fmt((int)round($v))], [$lo, ($lo + $hi) / 2, $hi]);
        $last = null;
        foreach ($months as $i => $mo) {
            if ($mo['net'] === null) { $pay['points'][] = null; continue; }
            $hi_v = max($mo['net'], (int)$mo['net_hi']);
            $pay['points'][] = ['x' => $x($i), 'y' => $yp($mo['net']), 'y_hi' => $yp($hi_v), 'partial' => $mo['partial'],
                'title_lo' => $label($mo) . ': salariu net de început ' . $fmt($mo['net']) . ' lei',
                'title_hi' => $label($mo) . ': salariu net maxim ' . $fmt($hi_v) . ' lei'];
            $last = $i;
        }
        // The direct labels, at the right end of the last month that has a figure; 12 units apart at least.
        if ($last !== null) {
            $p = $pay['points'][$last];
            $ly_hi = $p['y_hi'];
            $ly_lo = $p['y'];
            if ($ly_lo - $ly_hi < 12) {
                $mid = ($ly_lo + $ly_hi) / 2;
                $ly_hi = $mid - 6;
                $ly_lo = $mid + 6;
            }
            $pay['labels'] = [['x' => $p['x'] + 7, 'y' => round($ly_hi + 4, 2), 'text' => 'maxim'],
                              ['x' => $p['x'] + 7, 'y' => round($ly_lo + 4, 2), 'text' => 'de început']];
        }
    }
    // The band of the incomplete months: from the left of the first month to the middle between the last incomplete month and
    // the first complete one (the right edge of the chart when every month is incomplete). Null when every month is complete.
    $band = null;
    $k = 0;
    while ($k < $m && $months[$k]['month'] < HISTORY_COMPLETE_SINCE) $k++;
    if ($k > 0) {
        $right = $k < $m ? round(($x($k - 1) + $x($k)) / 2, 2) : $x1 + 4;
        $band = ['x' => $x0 - 4, 'w' => round($right - ($x0 - 4), 2), 'y' => $top - 6, 'h' => $bot - $top + 6];
    }
    return ['w' => $w, 'h' => $h, 'x0' => $x0, 'x1' => $x1, 'bot' => $bot, 'xs' => $xs, 'n' => $n, 'pay' => $pay, 'band' => $band];
}

/**
 * Path data of a line through points, in runs: a `null` point ends a run (a gap). The last segment of a run that ends in a
 * partial month is returned apart, to be dashed. `$key` is the field that holds the y value.
 *
 * @param list<array<string,mixed>|null> $pts
 * @return array{0:string,1:string} [solid path, dashed path]
 */
function ab_line_paths(array $pts, string $key = 'y'): array {
    $solid = '';
    $dash = '';
    $run = [];
    $flush = function () use (&$run, &$solid, &$dash, $key): void {
        $c = count($run);
        if ($c >= 2) {
            $cut = !empty($run[$c - 1]['partial']) ? $c - 1 : $c;
            if ($cut >= 2) $solid .= 'M' . implode(' L', array_map(fn($p) => $p['x'] . ',' . $p[$key], array_slice($run, 0, $cut))) . ' ';
            if ($cut < $c) $dash .= 'M' . $run[$c - 2]['x'] . ',' . $run[$c - 2][$key] . ' L' . $run[$c - 1]['x'] . ',' . $run[$c - 1][$key] . ' ';
        }
        $run = [];
    };
    foreach ($pts as $p) {
        if ($p === null) { $flush(); continue; }
        $run[] = $p;
    }
    $flush();
    return [trim($solid), trim($dash)];
}

/** Path data of the band between the starting and the maximum median, one closed shape for each run of months with a figure. */
function ab_band_path(array $pts): string {
    $out = '';
    $run = [];
    $flush = function () use (&$run, &$out): void {
        if (count($run) >= 2) {
            $up = array_map(fn($p) => $p['x'] . ',' . $p['y_hi'], $run);
            $down = array_map(fn($p) => $p['x'] . ',' . $p['y'], array_reverse($run));
            $out .= 'M' . implode(' L', $up) . ' L' . implode(' L', $down) . ' Z ';
        }
        $run = [];
    };
    foreach ($pts as $p) {
        if ($p === null) { $flush(); continue; }
        $run[] = $p;
    }
    $flush();
    return trim($out);
}
