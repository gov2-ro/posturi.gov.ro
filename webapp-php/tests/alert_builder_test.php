<?php
/**
 * ALERT-BUILDER — /alerte/nou/ and history.sqlite (brief docs/briefs/2026-12-09-alert-builder-history.md).
 *
 * The history file is the fixture database plus 12 closed postings of the regime `militara`, published in
 * June, July and September 2026. The live fixture has no such posting, so the alert has 0 active matches
 * and a non-empty history. Also checks the facet toggle of the list (phase 3).
 *
 * Usage: php tests/alert_builder_test.php
 */

require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/fixtures/build_db.php';
require_once __DIR__ . '/fixtures/server.php';
require_once __DIR__ . '/fixtures/make_alerts.php';
require_once __DIR__ . '/fixtures/page_helpers.php';

putenv('POSTURI_TODAY=2026-10-03');
$tmp = sys_get_temp_dir() . '/posturi-builder-' . getmypid();
mkdir($tmp);
$alerts_dir = $tmp . '/alerts';
make_alerts_dir($alerts_dir);
putenv('ALERTS_DIR=' . $alerts_dir);

$main = $tmp . '/main.sqlite';
$hist = $tmp . '/history.sqlite';
build_fixture_db($main);

// ---- The history fixture: the live fixture and 12 clones of posting 1001 ----
copy($main, $hist);
$h = new PDO('sqlite:' . $hist);
$h->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$cols = array_column($h->query('PRAGMA table_info(job_postings)')->fetchAll(PDO::FETCH_ASSOC), 'name');
// month => [number of clones, gross figure of the clones]; 2 of the 3 June clones also have the sector `sanatate`.
$plan = ['2026-06' => [3, 4000], '2026-07' => [5, 5000], '2026-09' => [4, 6000]];
$next = 90000;
foreach ($plan as $month => [$n, $gross]) {
    for ($i = 0; $i < $n; $i++) {
        $id = ++$next;
        $over = [
            'id' => $id, 'url' => "'https://example.test/h$id'", 'job_regime' => "'militara'", 'published_at' => "'$month-1" . ($i + 1) . "'",
            'application_status' => "'closed'", 'sal_min' => $gross, 'sal_max' => $gross, 'inf_salary_min' => 'NULL', 'pay_min' => 'NULL',
            'project_hire' => 0, 'v4_employer_sector' => $month === '2026-06' && $i < 2 ? "'sanatate'" : "''",
            // a value that only the history holds: no live posting has it
            'v3_schedule' => $month === '2026-09' && $i === 0 ? "'tura_noua'" : "''",
        ];
        $sel = implode(', ', array_map(fn($c) => $over[$c] ?? $c, $cols));
        $h->exec('INSERT INTO job_postings (' . implode(', ', $cols) . ') SELECT ' . $sel . ' FROM job_postings WHERE id = 1001');
    }
}
// ALERT-BUILDER-UI: a closed posting whose id the live database holds in archived_postings (9001); 35 closed postings
// of the regime `bulk_b` (only in the history, for the limit of 30 past rows); 35 open postings of the regime `bulk_a`
// (only in the live database, for the limit of 30 active rows).
$clone = function (PDO $db, int $id, array $over) use ($cols): void {
    $over += ['id' => $id, 'url' => "'https://example.test/c$id'", 'application_status' => "'closed'", 'project_hire' => 0,
              'sal_min' => 4000, 'sal_max' => 4000, 'inf_salary_min' => 'NULL', 'pay_min' => 'NULL'];
    $sel = implode(', ', array_map(fn($c) => $over[$c] ?? $c, $cols));
    $db->exec('INSERT INTO job_postings (' . implode(', ', $cols) . ') SELECT ' . $sel . ' FROM job_postings WHERE id = 1001');
};
$clone($h, 9001, ['job_regime' => "'politie'", 'published_at' => "'2026-09-05'"]);
for ($i = 0; $i < 35; $i++) $clone($h, 95000 + $i, ['job_regime' => "'bulk_b'", 'published_at' => "'2026-08-" . sprintf('%02d', 1 + $i % 28) . "'"]);
$m = new PDO('sqlite:' . $main);
$m->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
for ($i = 0; $i < 35; $i++) $clone($m, 96000 + $i, ['job_regime' => "'bulk_a'", 'application_status' => "'confirmed_open'", 'published_at' => "'2026-09-" . sprintf('%02d', 1 + $i % 28) . "'"]);
$m = null;
$h->exec("UPDATE build_meta SET built_at = '2026-10-03T05:00:00+00:00' WHERE id = 1");
$h = null;
putenv('POSTURI_DB=' . $main);
putenv('POSTURI_HISTORY_DB=' . $hist);

require_once __DIR__ . '/../db.php';
require_once __DIR__ . '/../query.php';
require_once __DIR__ . '/../inc/alerts.php';
require_once __DIR__ . '/../inc/alert_builder.php';

run_suite('the builder covers every parameter of the list', function () {
    $all = array_merge(QUERY_SCALARS, MULTI_PARAMS, QUERY_FACETS);
    $known = array_merge(ab_params(), array_keys(AB_LEFT_OUT));
    $missing = array_values(array_diff($all, $known));
    assert_same([], $missing, 'every list parameter is in the builder or in AB_LEFT_OUT (with its reason)');
    $unknown = array_values(array_diff(ab_params(), $all));
    assert_same([], $unknown, 'every parameter of the builder is a list parameter');
    foreach (['page', 'sort', 'title', 'status', 'expires_after', 'expires_before'] as $p) {
        assert_true(isset(AB_LEFT_OUT[$p]) && !in_array($p, ab_params(), true), "$p is left out");
    }
    $interes = array_values(array_filter(ab_groups(), fn($g) => $g['param'] === 'interes'))[0]['vocab'];
    foreach (INTERES_PHASE_B as $v) assert_true(!isset($interes[$v]), "the phase B value $v needs the anomaly tables: not offered");
});

run_suite('no group offers one label twice, and a posting with two levels matches both', function () {
    foreach (ab_groups() as $g) {
        if ($g['kind'] !== 'check') continue;
        $labels = array_column(ab_options($g), 'label');
        assert_same(array_values(array_unique($labels)), $labels, $g['param'] . ': each label once');
    }
    assert_same([['Funcții de execuție', 14], ['Funcții de conducere', 5]],
        array_map(fn($o) => [$o['val'], $o['cnt']], job_level_options([['val' => 'Funcții de execuție', 'cnt' => 12],
            ['val' => 'Funcții de conducere', 'cnt' => 3], ['val' => 'Funcții de conducere,Funcții de execuție', 'cnt' => 2]])), 'list counts');
    assert_same(['Funcții de execuție'], validated_query(['level' => ['executie', 'Funcții de execuție']])[0]['level'], 'the old spelling');
    $pdo = new PDO('sqlite::memory:');
    $pdo->exec("CREATE TABLE j (job_level TEXT); INSERT INTO j VALUES ('Funcții de conducere,Funcții de execuție'), ('Funcții de execuție'), ('')");
    $f = build_filters(['level' => ['Funcții de conducere'], 'status' => 'all']);
    $st = $pdo->prepare('SELECT COUNT(*) FROM j WHERE ' . implode(' AND ', $f['where']));
    $st->execute($f['binds']);
    assert_same(1, (int)$st->fetchColumn(), 'the combined value matches one of its levels');
});

run_suite('history_db() answers null for a missing file, and a file that is not a database', function () {
    $code = 'require %s; require %s; var_dump(history_db());';
    $run = function (string $path) use ($code): string {
        $env = ['POSTURI_HISTORY_DB' => $path, 'POSTURI_DB' => $GLOBALS['main'], 'POSTURI_TODAY' => '2026-10-03'] + getenv();
        $p = proc_open([PHP_BINARY, '-r', sprintf($code, var_export(__DIR__ . '/../db.php', true), var_export(__DIR__ . '/../helpers.php', true))],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $env);
        $out = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
        proc_close($p);
        return trim($out);
    };
    assert_same('NULL', $run($GLOBALS['tmp'] . '/no-such-file.sqlite'), 'a missing file');
    file_put_contents($GLOBALS['tmp'] . '/garbage.sqlite', 'this is not a database');
    assert_same('NULL', $run($GLOBALS['tmp'] . '/garbage.sqlite'), 'a file that is not a database');
    file_put_contents($GLOBALS['tmp'] . '/empty.sqlite', '');
    assert_same('NULL', $run($GLOBALS['tmp'] . '/empty.sqlite'), 'an empty file');
    assert_true(str_contains($run($GLOBALS['hist']), 'object('), 'the real file gives a connection');
});

run_suite('history_db() is read-only', function () {
    $pdo = history_db();
    assert_true($pdo !== null, 'the fixture history opens');
    $failed = false;
    try { $pdo->exec('DELETE FROM job_postings'); } catch (Throwable $e) { $failed = true; }
    assert_true($failed, 'a write is refused (query_only)');
});

run_suite('ab_history(): postings and median pay per month, status ignored', function () {
    $f = ['regime' => ['militara']];
    assert_same(0, ab_active_count($f), 'no live posting has the regime: 0 active matches');
    $r = ab_history($f, '2026-10-03');
    assert_true($r['available'], 'the history is available');
    assert_same(12, $r['total'], 'total');
    $by = array_column($r['months'], null, 'month');
    assert_same(['2026-05', '2026-06', '2026-07', '2026-08', '2026-09', '2026-10'], array_keys($by), 'months from 2026-05 to the month of today');
    assert_same([0, 3, 5, 0, 4, 0], array_column($r['months'], 'n'), 'postings per month (closed ones count)');
    assert_same([0, 3, 5, 0, 4, 0], array_column($r['months'], 'figures'), 'postings with a figure');
    assert_same((int)(round(net_from_gross(4000) / 10) * 10), $by['2026-06']['net'], 'June median, net of 4000 gross, to 10 lei');
    assert_same((int)(round(net_from_gross(6000) / 10) * 10), $by['2026-09']['net'], 'September median');
    assert_same(null, $by['2026-08']['net'], 'no figure, no median');
    foreach ($r['months'] as $m) {
        if ($m['net'] !== null) assert_true($m['net_hi'] >= $m['net'], "{$m['month']}: the median of the upper ends is not below the lower one");
    }
    assert_same(null, $by['2026-08']['net_hi'], 'no figure, no upper median');
    assert_true($by['2026-10']['partial'] && !$by['2026-09']['partial'], 'the current month is partial');
    assert_same('2026-10-03T05:00:00+00:00', $r['built'], 'the build time of the file');
    // The text search is ignored by the history (no FTS), and the result says so.
    $q = ab_history($f + ['q' => 'orice'], '2026-10-03');
    assert_same(12, $q['total'], 'q does not narrow the history');
    assert_true($q['q_ignored'], 'q_ignored is set');
    // Two filters narrow it: 2 postings of the sector.
    assert_same(2, ab_history($f + ['sector' => ['sanatate']], '2026-10-03')['total'], 'two filters');
    // A posting of May is outside the fixture: months before the first posting are 0, not missing.
    assert_same(0, $by['2026-05']['n'], 'a month with no posting is 0');
});

run_suite('the same filters, the same key: the button sends search_key()', function () {
    $params = ab_filters(validated_query(['regime' => ['militara'], 'judet' => ['cluj', 'bacau', ''], 'page' => '3', 'sort' => 'salary', 'status' => 'active', 'q' => '  '])[0]);
    assert_same(['judet' => ['cluj', 'bacau'], 'regime' => ['militara']], $params, 'empty values, page, sort and status are not filters of the alert');
    $key = search_key($params);
    assert_true(al_parse_key($key, true) !== null, 'the subscribe form accepts the key');
    assert_same('judet%5B%5D=bacau&judet%5B%5D=cluj&regime%5B%5D=militara', $key, 'sorted and encoded as in ADR 0001');
    $skill = ab_filters(validated_query(['skill' => ['Excel'], 'skill_mode' => 'all'])[0]);
    assert_same(['skill' => ['Excel']], $skill, 'skill_mode=all is the default of the group: not in the key');
    assert_same(['skill' => ['Excel'], 'skill_mode' => 'any'], ab_filters(validated_query(['skill' => ['Excel'], 'skill_mode' => 'any'])[0]), 'skill_mode=any stays');
    assert_same([], ab_filters(validated_query(['skill_mode' => 'any'])[0]), 'skill_mode alone is no filter');
    assert_same([], ab_filters(validated_query(['status' => 'closed', 'employer' => 'x', 'eqf' => ['6']])[0]), 'a parameter that the builder leaves out is dropped');
});

// ---- The pages ----
$srv = start_fixture_server($main);
$base = $srv['base'];

run_suite('/alerte/nou/: the empty form shows every group, and the options that no live posting has', function () use ($base) {
    [$status, $body, $headers] = http_page($base, '/alerte/nou/');
    assert_same(200, $status, 'status');
    assert_contains('no-store', $headers['cache-control'] ?? '', 'not cached');
    assert_not_contains('data-ab-follow', $body, 'no follow block before a search: a subscription needs a key');
    assert_not_contains('data-follow-email', $body, 'no email form before a search');
    assert_contains('Alege un filtru sau un exemplu de mai sus.', $body, 'the empty state');
    $x = xp($body);
    foreach (ab_groups() as $g) {
        $sel = $g['kind'] === 'switch' ? '//input[@name="' . $g['param'] . '"]' : ($g['kind'] === 'computer' ? '//select[@name="computer"]'
             : ($g['kind'] === 'text' ? '//input[@name="q"]' : '//*[@data-ab-group="' . $g['param'] . '"]'));
        assert_true($x->query($sel)->length > 0, 'group ' . $g['param']);
    }
    // The vocabulary has the value although no live posting has it, and so does a value that only the history holds.
    assert_true($x->query('//input[@name="regime[]" and @value="militara"]')->length === 1, 'militara (vocabulary)');
    assert_true($x->query('//input[@name="schedule[]" and @value="tura_noua"]')->length === 1, 'tura_noua (only in history.sqlite)');
    assert_true($x->query('//input[@name="remote" and @type="checkbox"]')->length === 1, 'the switch Telemuncă sau hibrid');
    assert_true($x->query('//datalist[@id="ab-list-occupation"]/option')->length > 0, 'occupations come as a datalist, not as checkboxes');
    assert_true($x->query('//input[@name="occupation[]" and @list="ab-list-occupation"]')->length >= 1, 'occupation fields');
    assert_true($x->query('//input[@name="occupation[]" and @type="checkbox"]')->length === 0, 'no checkbox for an occupation');
    assert_well_formed($body, 'the page');
    // The list page does not offer tura_noua (no live posting), the builder does.
    [, $list] = http_page($base, '/posturi/');
    assert_not_contains('value="tura_noua"', $list, 'the list hides the option');
});

run_suite('/alerte/nou/?regime[]=militara: 0 active matches, a history, the key of the button', function () use ($base) {
    [$status, $body] = http_page($base, '/alerte/nou/?regime%5B%5D=militara');
    assert_same(200, $status, 'status');
    $x = xp($body);
    assert_contains('niciun anunț activ', trim($x->query('//*[@data-ab-active]')->item(0)->textContent), 'active count');
    assert_same(6, $x->query('//tr[@data-ab-month]')->length, 'six months, 2026-05 to 2026-10');
    $row = $x->query('//tr[@data-ab-month="2026-07"]/td');
    assert_same('5', trim($row->item(0)->textContent), 'July postings');
    assert_same(2, $x->query('//svg[@data-ab-chart]')->length, '12 postings: two charts');
    assert_same(1, $x->query('//svg[@data-ab-chart="n"]')->length, 'the count chart');
    assert_same(1, $x->query('//svg[@data-ab-chart="pay"]')->length, 'the pay chart');
    assert_same(1, $x->query('//details[@data-ab-values and not(@open)]//table[@data-ab-table]')->length, 'the table is in a closed <details>');
    assert_contains('Vezi valorile pe luni', $x->query('//details[@data-ab-values]/summary')->item(0)->textContent, 'its summary');
    // Each point has a title with the month and the exact value; the current month is partial (a hollow point).
    assert_same(6, $x->query('//svg[@data-ab-chart="n"]/circle/title')->length, 'a title for each month');
    assert_contains('iulie 2026: 5 anunțuri', $x->query('//svg[@data-ab-chart="n"]/circle/title')->item(2)->textContent, 'the exact value in the title');
    assert_same(1, $x->query('//svg[@data-ab-chart="n"]/circle[contains(@class,"ab-dot-open")]')->length, 'the partial month is hollow');
    assert_contains('(în curs)', $x->query('//svg[@data-ab-chart="n"]/circle[contains(@class,"ab-dot-open")]/title')->item(0)->textContent, 'and says so');
    assert_same(2, $x->query('//svg[@data-ab-chart="pay"]//text[contains(@class,"ab-label")]')->length, 'the two lines have a direct label');
    assert_same(3, $x->query('//svg[@data-ab-chart="pay"]/circle[contains(@class,"ab-dot-lo")]')->length, 'the three months with a pay figure have a point on the starting line; the others are gaps');
    assert_same(0, $x->query('//*[@data-ab-rare]')->length, 'not rare');
    $form = $x->query('//form[@data-follow-email]')->item(0);
    assert_true($form !== null && !$form->hasAttribute('hidden'), 'the email form of the follow block is open');
    $cheie = $x->query('//form[@data-follow-email]//input[@name="cheie"]')->item(0)?->getAttribute('value');
    assert_same(search_key(['regime' => ['militara']]), $cheie, 'the key of the email form is search_key() of the filters');
    assert_same('/alerte/abonare/', $form->getAttribute('action'), 'the form posts to the subscribe page');
    assert_true(al_parse_key((string)$cheie, true) !== null, 'the subscribe form takes the key');
    assert_true($x->query('//*[@data-search-toggle]')->length === 1, 'the bookmark button of the list');
    assert_true($x->query('//a[@data-feed="posturi.rss"]')->length === 1 && $x->query('//a[@data-gcal]')->length === 1 && $x->query('//a[@data-webcal]')->length === 1, 'feeds and calendar');
    [$s2, $sub] = http_page($base, '/alerte/abonare/?cheie=' . rawurlencode((string)$cheie));
    assert_same(200, $s2, 'the subscribe form opens with the key');
    assert_not_contains('Căutarea nu este validă', $sub, 'valid key');
    assert_true($x->query('//input[@name="regime[]" and @value="militara" and @checked]')->length === 1, 'the form keeps the choice');
    // The link to the list is the same key.
    $list_href = $x->query('//a[@data-ab-list-link]')->item(0)?->getAttribute('href');
    assert_same(null, $list_href, '0 active matches: no list link');
});

run_suite('the examples are the ready-made searches of the landing page: the same params, the same keys', function () use ($base) {
    $home = home_combos();
    $ex = ab_examples('');
    assert_true(count($home) >= 1, 'the fixture has ready-made searches');
    assert_same(count($home), count($ex), 'one example for each ready-made search');
    foreach ($home as $i => $c) {
        assert_same($c['params'], $ex[$i]['params'], $c['title'] . ': the params of the home page');
        assert_same(search_key($c['params']), $ex[$i]['key'], $c['title'] . ': the key of the home page and of the list');
        assert_same('/alerte/nou/?' . search_key($c['params']), $ex[$i]['href'], $c['title'] . ': the link');
        assert_same((int)$c['n'], $ex[$i]['n'], $c['title'] . ': the count of the home page');
        // The builder keeps every parameter of the example: a valid key, and the same key after ab_filters().
        $kept = ab_filters(validated_query($c['params'])[0]);
        assert_same(search_key($c['params']), search_key($kept), $c['title'] . ': ab_filters() keeps the whole search (exclusions too)');
        assert_true(al_parse_key(search_key($c['params']), true) !== null, $c['title'] . ': the key is valid for an alert');
    }
    $cur = array_filter(array_column(ab_examples($ex[0]['key']), 'current', 'key'));
    assert_same([$ex[0]['key']], array_keys($cur), 'only the example of the current key is current');
    assert_same(0, count(array_filter(array_column(HOME_DOMAINS, 'key'), fn($k) => str_contains(json_encode($ex), '"' . $k . '"'))), 'the professional domains are not examples');

    // With no filter the examples are open; the links are plain links to the builder.
    [, $body] = http_page($base, '/alerte/nou/');
    $x = xp($body);
    assert_same(1, $x->query('//details[@data-ab-examples and @open]')->length, 'no filter: the examples are open');
    assert_same(count($home), $x->query('//details[@data-ab-examples]//a[@data-ab-example]')->length, 'the links');
    assert_same(0, $x->query('//details[@data-ab-examples]//svg')->length, 'text only: no icon');
    assert_contains('Exemple', trim($x->query('//details[@data-ab-examples]/summary')->item(0)->textContent), 'the control "Exemple"');
    // With a filter they are closed, and the word at the end of the intro opens them.
    [, $body] = http_page($base, '/alerte/nou/?judet%5B%5D=cluj');
    $x = xp($body);
    assert_same(0, $x->query('//details[@data-ab-examples and @open]')->length, 'a filter: the examples are closed');
    assert_same(1, $x->query('//details[@data-ab-examples]/summary')->length, 'the control stays');
    // A fragment for HTMX: the id of the target selects it.
    [, $frag] = http_page($base, '/alerte/nou/?judet%5B%5D=cluj&org.htmx.cache-buster=ab-result');
    assert_not_contains('<html', $frag, 'the fragment has no page');
    assert_not_contains('data-ab-form', $frag, 'the right column does not carry the form');
    assert_contains('id="ab-result"', $frag, 'the right column');
    [, $main_frag] = http_page($base, '/alerte/nou/?judet%5B%5D=cluj&org.htmx.cache-buster=ab-main');
    assert_contains('data-ab-form', $main_frag, 'an example swaps the form too');
    assert_not_contains('<html', $main_frag, 'the region has no page');
});

run_suite('parameters outside the form (the exclusions of an example): a hidden input and a chip, the same key', function () use ($base) {
    $params = ['salary_bucket' => ['net-peste-5000'], 'isced_not' => ['09_sanatate_asistenta_sociala'], 'family_not' => ['sănătate']];
    $key = search_key($params);
    [, $body] = http_page($base, '/alerte/nou/?' . $key);
    $x = xp($body);
    assert_same(1, $x->query('//form[@data-ab-form]//input[@type="hidden" and @name="family_not[]" and @value="sănătate"]')->length, 'family_not is a hidden input of the form');
    assert_same(1, $x->query('//form[@data-ab-form]//input[@type="hidden" and @name="isced_not[]"]')->length, 'isced_not too');
    assert_same(0, $x->query('//form[@data-ab-form]//input[@name="family_not[]" and @type="checkbox"]')->length, 'no control for an exclusion');
    assert_same(1, $x->query('//*[@data-ab-summary]//a[@data-chip-param="family_not" and @data-chip-value="sănătate"]')->length, 'a chip with its ×');
    assert_same(1, $x->query('//*[@data-ab-summary]//a[@data-chip-param="isced_not"]')->length, 'a chip for isced_not');
    $cheie = $x->query('//form[@data-follow-email]//input[@name="cheie"]')->item(0)?->getAttribute('value');
    assert_same($key, $cheie, 'the key of the follow block is the key of the example (and of the home page)');
});

run_suite('the rows: at most 30 active and 30 past, a link to our page or to the source, no follow block without a key', function () use ($base) {
    $f = ['regime' => ['bulk_a']];
    assert_same(35, ab_active_count($f), '35 open postings match');
    assert_same(30, count(ab_active_rows($f)), 'at most 30 active rows');
    $past = ab_past(['regime' => ['bulk_b']]);
    assert_same(35, $past['total'], '35 past postings match');
    assert_same(30, count($past['rows']), 'at most 30 past rows');
    $dates = array_column($past['rows'], 'published_at');
    $sorted = $dates;
    rsort($sorted);
    assert_same($sorted, $dates, 'newest first');
    // 9001 is in archived_postings of the live database: our page. The others are not: the source.
    $one = ab_past(['regime' => ['politie']]);
    assert_same(1, count($one['rows']), 'one past row');
    assert_same(true, $one['rows'][0]['ours'], 'the id is in archived_postings');
    assert_same(job_url($one['rows'][0]), $one['rows'][0]['href'], 'the link is our page');
    $mil = ab_past(['regime' => ['militara']]);
    assert_same(false, $mil['rows'][0]['ours'], 'the id is not on our site');
    assert_same('https://example.test/h' . $mil['rows'][0]['id'], $mil['rows'][0]['href'], 'the link is the source URL');
    $st = array_column(ab_past([])['rows'], 'application_status');
    assert_same([], array_values(array_intersect($st, ['confirmed_open', 'unconfirmed', 'unknown'])), 'closed only');

    [, $body] = http_page($base, '/alerte/nou/?regime%5B%5D=bulk_a');
    $x = xp($body);
    assert_same(30, $x->query('//ul[@data-ab-rows="active"]/li')->length, 'the page shows 30 active rows');
    assert_contains('Vezi toate cele 35 în listă', $x->query('//a[@data-ab-list-link]')->item(0)->textContent, 'the link to the list');
    assert_same('/?regime%5B%5D=bulk_a', $x->query('//a[@data-ab-list-link]')->item(0)->getAttribute('href'), 'the list link has the same filters');
    [, $body] = http_page($base, '/alerte/nou/?regime%5B%5D=bulk_b');
    $x = xp($body);
    assert_same(30, $x->query('//ul[@data-ab-rows="past"]/li')->length, 'the page shows 30 past rows');
    assert_contains('35 anunțuri închise din mai 2026', $x->query('//*[@data-ab-past-total]')->item(0)->textContent, 'the count of past postings');
    assert_same(30, $x->query('//ul[@data-ab-rows="past"]//a[@rel="noopener"]')->length, 'a source link has rel=noopener');
    assert_contains('la sursă (poate să nu mai existe)', $body, 'the source link is marked');
    [, $body] = http_page($base, '/alerte/nou/?regime%5B%5D=politie');
    $x = xp($body);
    assert_same(0, $x->query('//ul[@data-ab-rows="past"]//a[@rel="noopener"]')->length, 'our page: no external link');
    assert_same(1, $x->query('//ul[@data-ab-rows="past"]//a[starts-with(@href,"/job/9001-")]')->length, 'the link to our page');
    [, $body] = http_page($base, '/alerte/nou/?page=2');
    assert_not_contains('data-ab-follow', $body, 'a request with no filter: no follow block');
});

run_suite('/alerte/nou/: fewer than 10 postings in the history says "rar" and draws no chart', function () use ($base) {
    [, $body] = http_page($base, '/alerte/nou/?regime%5B%5D=militara&sector%5B%5D=sanatate');
    $x = xp($body);
    assert_same('rar: 2 anunțuri din mai 2026', trim($x->query('//*[@data-ab-rare]')->item(0)->textContent), 'the sentence');
    assert_same(0, $x->query('//svg[@data-ab-chart]')->length, 'no chart');
    [, $q] = http_page($base, '/alerte/nou/?regime%5B%5D=militara&q=spital');
    assert_contains('nu folosesc cuvintele căutate', $q, 'q note');
});

run_suite('/alerte/nou/: bad input', function () use ($base) {
    [$s, $b] = http_page($base, '/alerte/nou/?q%5B%5D=x');
    assert_same(400, $s, 'an array for a scalar parameter is a 400');
    assert_contains('nu acceptă valori multiple', $b, 'reason');
    [$s2, $b2] = http_page($base, '/alerte/nou/?page=2&sort=salary');
    assert_same(200, $s2, 'only page and sort');
    assert_contains('Alege cel puțin un filtru', $b2, 'no filter');
    [$s3, $b3] = http_page($base, '/alerte/nou/?judet%5B%5D=nu-exista');
    assert_same(200, $s3, 'an unknown value is not an error');
    assert_contains('niciun anunț activ', $b3, 'it matches nothing');
});

run_suite('a search with no result goes to the builder', function () use ($base) {
    [$s, , $h] = http_page($base, '/?regime%5B%5D=militara&sort=salary');
    assert_same(302, $s, 'no result: a redirect');
    assert_contains('/alerte/nou/?regime%5B%5D=militara', json_encode($h, JSON_UNESCAPED_SLASHES), 'to the builder, with the filters');
    foreach (['a text search' => 'q=zzqqxx', 'a status that the builder lacks' => 'regime%5B%5D=militara&status=closed',
              'a filter that the builder lacks' => 'regime%5B%5D=militara&published=2020-01-01'] as $what => $qs) {
        assert_same(200, http_page($base, '/?' . $qs)[0], "$what stays on the list");
    }
    assert_same(200, http_page($base, '/?regime%5B%5D=bulk_a')[0], 'a search with results stays on the list');
    [$sf, $frag] = http_page($base, '/?regime%5B%5D=militara&org.htmx.cache-buster=results');
    assert_same(200, $sf, 'a filter change on the list does not leave the list');
    assert_contains('href="/alerte/nou/?regime%5B%5D=militara" class="g2-btn" data-empty-builder', $frag, 'its empty state links to the builder');
    [, $q] = http_page($base, '/?q=zzqqxx');
    assert_contains('href="/alerte/nou/?q=zzqqxx"', $q, 'a text search too');
    assert_contains('ca să afli când apare unul', http_page($base, '/alerte/nou/?regime%5B%5D=militara')[1], 'the builder says why to follow');
});

run_suite('the links to the builder', function () use ($base) {
    [, $home] = http_page($base, '/alerte/');
    assert_contains('href="/alerte/nou/"', $home, '/alerte/');
    [, $saved] = http_page($base, '/salvate/');
    assert_contains('href="/alerte/nou/"', $saved, '/salvate/');
    [, $list] = http_page($base, '/posturi/');
    assert_contains('Nu găsești o opțiune?', $list, 'end of the filter list');
    assert_contains('href="/alerte/nou/"', $list, 'link at the end of the filter list');
    // ALERT-BUILDER-V3 (part D): the builder is promoted.
    assert_contains('Construiește-ți propria căutare și urmărește-o', $home_page = http_page($base, '/')[1], 'the home page');
    assert_same(1, xp($home_page)->query('//*[@data-home-build-link]/a[@href="/alerte/nou/"]')->length, 'one line under the ready-made searches');
    assert_same(1, xp($saved)->query('//*[@data-ab-cta]/p/a[@href="/alerte/nou/"]')->length, '/salvate/: the call to action (the script shows it when the reader has no key)');
    assert_contains('Abonează-te la o căutare, adaugă o alertă', $saved, 'its text');
    assert_same(1, xp($saved)->query('//*[@data-ab-plain]/a[@href="/alerte/nou/"]')->length, '/salvate/: the plain link');
    assert_same(1, xp($list)->query('//*[@data-ab-history]/a[@href="/alerte/nou/"]')->length, 'the follow block of the list: the history of this search');
    assert_contains('Vezi istoricul acestei căutări', $list, 'its text');
    [, $bld] = http_page($base, '/alerte/nou/?judet%5B%5D=cluj');
    assert_not_contains('Vezi istoricul acestei căutări', $bld, 'not on the builder itself');
    assert_same('Urmărește', trim(xp($list)->query('//nav[@aria-label="Navigare principală"]/a[@href="/salvate/"]')->item(0)->textContent), 'the masthead item');
});

run_suite('the filter list renders the options without postings, hidden, and one toggle', function () use ($base) {
    [, $list] = http_page($base, '/posturi/');
    $x = xp($list);
    assert_true($x->query('//input[@data-empty-toggle]')->length === 1, 'one toggle');
    assert_same(null, $x->query('//input[@data-empty-toggle]')->item(0)->attributes->getNamedItem('name'), 'the toggle has no name: it never reaches the URL');
    assert_true($x->query('//*[contains(@class,"facet-row-empty")]')->length > 10, 'hidden zero-count rows');
    // The schedule group has live options; the empty group "Tip concurs" has none, so the whole group is hidden by a class.
    assert_true($x->query('//details[contains(@class,"facet-group-empty")]')->length >= 1, 'a group with no live option is hidden by a class');
    foreach ($x->query('//*[contains(@class,"facet-row-empty")]//input[@type="checkbox" and @disabled]') as $in) {
        assert_true(false, 'an empty row must stay selectable (to subscribe to it): ' . $in->getAttribute('value'));
    }
    assert_true($x->query('//*[contains(@class,"facet-row-empty")]//input[@name="regime[]" and @value="militara"]')->length === 1, 'militara is in the list, hidden');
    // The URL, the key and the page cache do not change: the same request has the same facets whatever the browser chose.
    assert_not_contains('show_empty', $list, 'no URL parameter');
});

// ---- LIST-HISTORY: /istoric/ and the closed panel of the list ----
run_suite('/istoric/: the fragment of a filtered key, the same numbers as the builder, cacheable', function () use ($base) {
    $q = 'regime%5B%5D=militara';
    [$s, $b, $h] = http_page($base, '/istoric/?' . $q);
    assert_same(200, $s, 'status');
    assert_contains('public', $h['cache-control'] ?? '', 'the default cache headers of a GET');
    assert_not_contains('<html', $b, 'a fragment, not a page');
    $x = xp($b);
    assert_same(2, $x->query('//svg[@data-ab-chart]')->length, 'the two charts');
    $rows = static function (DOMXPath $x): array {
        $out = [];
        foreach ($x->query('//tr[@data-ab-month]') as $tr) $out[$tr->getAttribute('data-ab-month')] = preg_replace('/\s+/u', ' ', trim($tr->textContent));
        return $out;
    };
    [, $builder] = http_page($base, '/alerte/nou/?' . $q);
    assert_same($rows(xp($builder)), $rows($x), 'the table of the fragment equals the table of the builder');
    $r = ab_history(['regime' => ['militara']], '2026-10-03');
    foreach ($r['months'] as $m) {
        assert_contains(number_format($m['n'], 0, ',', '.'), $rows($x)[$m['month']], 'the count of ' . $m['month']);
    }
    assert_same(1, $x->query('//a[@data-hist-build and @href="/alerte/nou/?regime%5B%5D=militara"]')->length, 'the link to the builder, with the same key');
    // A search with q: the history of the filters, with the note.
    [, $bq] = http_page($base, '/istoric/?regime%5B%5D=militara&q=spital');
    assert_contains('nu folosesc cuvintele căutate', $bq, 'the q note');
    // The HTMX cache-buster does not change the answer.
    [, $bh] = http_page($base, '/istoric/?' . $q . '&org.htmx.cache-buster=x');
    assert_same($b, $bh, 'one URL, one response');
});

run_suite('/istoric/: no filter, an invalid query', function () use ($base) {
    foreach (['/istoric/', '/istoric/?q=spital', '/istoric/?page=2&sort=new'] as $u) {
        [$s, $b] = http_page($base, $u);
        assert_same(200, $s, "$u: status");
        assert_true(xp($b)->query('//*[@data-hist-empty]')->length === 1, "$u: the empty state");
        assert_same(0, xp($b)->query('//svg')->length, "$u: no chart");
    }
    [$s] = http_page($base, '/istoric/?judet%5Bx%5D=1&q%5B%5D=a');
    assert_same(400, $s, 'an invalid query');
});

run_suite('the list: the closed panel of the history, only for a search with a filter', function () use ($base) {
    [, $b] = http_page($base, '/?judet%5B%5D=cluj&regime%5B%5D=bulk_a&sort=new');
    $x = xp($b);
    $d = $x->query('//details[@data-hist-panel]');
    assert_same(1, $d->length, 'one panel');
    assert_same('', (string)$d->item(0)->getAttribute('open'), 'closed');
    assert_same('/istoric/?judet%5B%5D=cluj&regime%5B%5D=bulk_a', $d->item(0)->getAttribute('hx-get'), 'the fragment URL is the key, without sort');
    assert_same(1, $x->query('//details[@data-hist-panel]//a[@data-hist-link and @href="/alerte/nou/?judet%5B%5D=cluj&regime%5B%5D=bulk_a"]')->length, 'the link without JavaScript');
    assert_not_contains('data-ab-chart', $b, 'no chart before opening');
    foreach (['/posturi/', '/?q=spital', '/?status=closed'] as $u) {
        [, $n] = http_page($base, $u);
        assert_same(0, xp($n)->query('//*[@data-hist-panel]')->length, "$u: no panel");
    }
    // The HTMX swap carries its own panel, with the new key.
    [, $f] = http_page($base, '/?regime%5B%5D=militara&org.htmx.cache-buster=results', ['HX-Request: true']);
    assert_same('/istoric/?regime%5B%5D=militara', xp($f)->query('//details[@data-hist-panel]')->item(0)->getAttribute('hx-get'), 'the fragment of the list');
});

// ---- ALERT-BUILDER-V4: the county tiles and the compact follow block ----
run_suite('the county tiles: 42 checkboxes judet[], the slugs of the home map, the same key as with the old boxes', function () use ($base) {
    [, $b] = http_page($base, '/alerte/nou/?judet%5B%5D=cluj&judet%5B%5D=bacau');
    $x = xp($b);
    $boxes = $x->query('//*[@data-ab-county-tiles]//input[@type="checkbox"]');
    assert_same(42, $boxes->length, '42 tiles');
    $slugs = [];
    foreach ($boxes as $in) {
        assert_same('judet[]', $in->getAttribute('name'), 'the field');
        assert_true($in->getAttribute('aria-label') !== '', 'the full name is the label');
        $slugs[] = $in->getAttribute('value');
        $want = in_array($in->getAttribute('value'), ['cluj', 'bacau'], true);
        assert_same($want, $in->hasAttribute('checked'), $in->getAttribute('value') . ': checked only when chosen');
    }
    assert_same(array_column(HOME_COUNTY_TILES, 0), $slugs, 'the slugs, in the order of the home map');
    assert_same('Cluj', $x->query('//input[@value="cluj"]')->item(0)->getAttribute('aria-label'), 'the name');
    assert_same(0, $x->query('//details[@data-ab-group="judet"]//label[contains(@class,"min-h-[2rem]")]')->length, 'no old list of boxes');
    // The "Toate județele" link keeps the other filters and drops the counties.
    [, $b2] = http_page($base, '/alerte/nou/?judet%5B%5D=cluj&regime%5B%5D=militara');
    assert_same('/alerte/nou/?regime%5B%5D=militara', xp($b2)->query('//a[@data-ab-clear-counties]')->item(0)->getAttribute('href'), 'clear keeps the other filters');
    [, $b3] = http_page($base, '/alerte/nou/?judet%5B%5D=cluj');
    assert_same('/alerte/nou/', xp($b3)->query('//a[@data-ab-clear-counties]')->item(0)->getAttribute('href'), 'clear with only counties');
    // A chosen value with no tile stays in the form, so the key does not change.
    [, $b4] = http_page($base, '/alerte/nou/?judet%5B%5D=nu-exista');
    assert_same(1, xp($b4)->query('//form[@data-ab-form]//input[@type="hidden"][@name="judet[]"][@value="nu-exista"]')->length, 'an unknown value is kept');
});

run_suite('the months before HISTORY_COMPLETE_SINCE: a band in both charts and a note; none when every month is complete', function () use ($base) {
    assert_same('2026-09', HISTORY_COMPLETE_SINCE, 'the constant');
    [, $b] = http_page($base, '/alerte/nou/?has_salary=1');
    $x = xp($b);
    assert_same(2, $x->query('//svg[@data-ab-chart]//rect[@data-ab-incomplete]')->length, 'a band in each chart');
    assert_same(2, $x->query('//svg[@data-ab-chart]//text[text()="colectare incompletă"]')->length, 'its label, in each chart');
    $note = $x->query('//li[@data-ab-incomplete-note]');
    assert_same(1, $note->length, 'the note');
    assert_same('Lunile mai–august 2026 sunt incomplete: colectarea nu rula zilnic atunci, deci numărul anunțurilor este mai mic decât în realitate. Datele sunt complete din septembrie 2026.', trim($note->item(0)->textContent), 'the sentence, from the constants');
    $items = $x->query('//ul[@data-ab-notes]/li');
    assert_true(str_contains($items->item(1)->textContent, 'sunt incomplete'), 'the note is the second item');
    [, $f] = http_page($base, '/istoric/?has_salary=1');
    assert_same(2, xp($f)->query('//rect[@data-ab-incomplete]')->length, 'the fragment of the list shows it too');
    // Every month complete: no band, no note.
    $mk = fn(string $m) => ['month' => $m, 'n' => 5, 'figures' => 5, 'net' => 3000, 'net_hi' => 3500, 'partial' => false];
    $all_ok = [$mk('2026-09'), $mk('2026-10'), $mk('2026-11')];
    assert_same(null, ab_incomplete_note($all_ok), 'no note');
    assert_same(null, ab_charts($all_ok)['band'], 'no band');
    $mixed = [$mk('2026-08'), $mk('2026-09'), $mk('2026-10')];
    assert_same('Luna august 2026 este incompletă: colectarea nu rula zilnic atunci, deci numărul anunțurilor este mai mic decât în realitate. Datele sunt complete din septembrie 2026.', ab_incomplete_note($mixed), 'one month');
    $band = ab_charts($mixed)['band'];
    assert_true($band !== null && $band['w'] > 0, 'a band for the months before');
    assert_true(ab_charts([$mk('2026-07'), $mk('2026-08')])['band']['w'] > 100, 'every month incomplete: the band covers the chart');
});

run_suite('the follow block: one row, the calendar menu, "Cum să mă abonez?" closed', function () use ($base) {
    [, $b] = http_page($base, '/alerte/nou/?judet%5B%5D=cluj');
    $x = xp($b);
    $help = $x->query('//section[@id="urmareste"]//details[@data-follow-help]');
    assert_same(1, $help->length, 'the toggle');
    assert_false($help->item(0)->hasAttribute('open'), 'closed');
    assert_same('Cum să mă abonez?', trim($x->query('//details[@data-follow-help]/summary')->item(0)->textContent), 'its text');
    assert_same(1, $x->query('//details[@data-follow-help]//*[@id="feed-limits"]')->length, 'the limits are inside the toggle');
    assert_same(0, $x->query('//details[@data-follow-help]//form')->length, 'the form is not inside');
    $cal = $x->query('//details[@data-follow-calendar]');
    assert_same(1, $cal->length, 'one calendar menu');
    assert_false($cal->item(0)->hasAttribute('open'), 'closed');
    assert_same(3, $x->query('//details[@data-follow-calendar]//a')->length, 'Google, Apple/Outlook, the .ics link');
    assert_same(1, $x->query('//form[@data-follow-email]')->length, 'the email form');
    assert_contains('Prin abonare ești de acord', $help->item(0)->textContent, 'the consent text is in the toggle');
    assert_not_contains('Prin abonare', $x->query('//form[@data-follow-email]')->item(0)->textContent, 'and not under the form');
    assert_same(0, $x->query('//*[@data-follow-email-soon]')->length, 'alerts are on: no "în curând"');
});

stop_fixture_server($srv, $main);

// ---- The history file is missing ----
putenv('POSTURI_HISTORY_DB=' . $tmp . '/gone.sqlite');
build_fixture_db($main);
$srv = start_fixture_server($main);
run_suite('the builder with no history file: the count of active postings, a message, no failure', function () use ($srv) {
    [$s, $b] = http_page($srv['base'], '/alerte/nou/?judet%5B%5D=cluj');
    assert_same(200, $s, 'the page does not fail');
    $x = xp($b);
    assert_true($x->query('//*[@data-ab-history-missing]')->length === 1, 'says that the history is not available');
    assert_true(str_contains(trim($x->query('//*[@data-ab-active]')->item(0)->textContent), 'active'), 'the active count shows');
    assert_same(0, $x->query('//svg[@data-ab-chart]')->length, 'no chart');
    assert_true($x->query('//form[@data-follow-email]')->length === 1, 'the follow block stays');
    [$s2] = http_page($srv['base'], '/alerte/nou/');
    assert_same(200, $s2, 'the empty form opens');
});
run_suite('/istoric/ with no history file: the message, no failure; the list works', function () use ($srv) {
    [$s, $b] = http_page($srv['base'], '/istoric/?judet%5B%5D=cluj');
    assert_same(200, $s, 'status');
    assert_same('Istoricul nu este disponibil acum.', trim(xp($b)->query('//*[@data-hist-missing]')->item(0)->textContent), 'the text');
    [$sl, $bl] = http_page($srv['base'], '/?judet%5B%5D=cluj');
    assert_same(200, $sl, 'the list');
    assert_same(1, xp($bl)->query('//*[@data-hist-panel]')->length, 'the panel stays (it loads on demand)');
});
stop_fixture_server($srv, $main);

// ---- The email alerts are off ----
putenv('ALERTS_DIR=' . $tmp . '/no-alerts');
build_fixture_db($main);
$srv = start_fixture_server($main);
run_suite('the follow block with the email alerts off: "Email: în curând", no yellow box, no form', function () use ($srv) {
    [, $b] = http_page($srv['base'], '/alerte/nou/?judet%5B%5D=cluj');
    $x = xp($b);
    assert_same('Email: în curând', trim($x->query('//*[@data-follow-email-soon]')->item(0)->textContent), 'the text, in the row');
    assert_same(0, $x->query('//form[@data-follow-email]')->length, 'no form');
    assert_not_contains('nu sunt disponibile încă', $b, 'no box');
});
stop_fixture_server($srv, $main);

foreach (glob($tmp . '/*') ?: [] as $f) { is_dir($f) ? array_map('unlink', glob($f . '/*') ?: []) : @unlink($f); if (is_dir($f)) @rmdir($f); }
@rmdir($tmp);

finish();
