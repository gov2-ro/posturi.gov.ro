<?php
/**
 * ALERT-BUILDER — /alerte/nou/: build an alert for any filter, see how often it matched, then subscribe.
 *
 * GET only; it works without JavaScript. The form lists every filter group, also the options that no active
 * posting matches today (the list hides them). The result: the chips and today's count, the four ways to follow
 * the search (partials/follow_block.php, with the search key of ADR 0001), the history (postings and median pay
 * per month, from history.sqlite), the newest active postings and the newest closed ones. With JavaScript, a filter
 * change swaps #ab-result and a sample query swaps #ab-main (HTMX). Briefs: docs/briefs/2026-12-09-alert-builder-history.md
 * and docs/briefs/2026-12-09-alert-builder-ui.md.
 */
declare(strict_types=1);

require_once __DIR__ . '/../inc/alert_builder.php';

header('Cache-Control: no-store');
header('Expires: Thu, 01 Jan 1970 00:00:00 GMT');

$raw = $alerts_get ?? [];
// HTMX sends `org.htmx.cache-buster=<id of its target>` (inc/header.php; PHP spells the key with underscores). The id
// selects the part of the page that goes back: the whole region (a sample query) or the right column (a filter change).
// Without it, a full page. The same rule as the list (BETA-CACHE); the page is no-store anyway.
$frag = (string)($raw['org_htmx_cache-buster'] ?? '');
unset($raw['org_htmx_cache-buster']);
$frag = in_array($frag, ['ab-main', 'ab-result'], true) ? $frag : '';
[$valid, $query_error] = validated_query($raw);
if ($query_error !== null) http_response_code(400);
$params = $query_error === null ? ab_filters($valid) : [];
$submitted = $raw !== [];
$today = ro_today();
$_GET = $params;   // active_filter_chips() and qs_without() read the filters from $_GET

$key = $params ? search_key($params) : '';
$active = null;
$hist = null;
$past = ['available' => false, 'rows' => [], 'total' => 0];
$active_rows = [];
if ($key !== '') {
    try {
        $active = ab_active_count($params);
        $active_rows = ab_active_rows($params);
    } catch (Throwable $e) {
        $active = null;
    }
    $hist = ab_history($params, $today);
    $past = ab_past($params);
}
$samples = ab_samples($key);

$page_title = 'Construiește o căutare';
$meta_description = 'Alege filtrele sau un exemplu. Vezi ce este activ acum și ce s-a publicat înainte. Apoi urmărește căutarea.';
$head_extra = $submitted ? '<meta name="robots" content="noindex">' : '';

/** The chosen values of a parameter, as strings. */
$chosen = static fn(string $p): array => array_map('strval', (array)($params[$p] ?? []));
$fmt = static fn(int $n): string => number_format($n, 0, ',', '.');
$n_postings = static fn(int $n): string => $n === 1 ? '1 anunț' : $fmt($n) . ' anunțuri';


$plural = static fn(int $n, string $one, string $many): string => $n === 1 ? "1 $one" : $fmt($n) . " $many";
$from_label = ab_month_label(AB_HISTORY_FROM);
$list_href = $key !== '' ? home_list_url($params) : '/posturi/';
/** One compact row of a list: the employer, the place and the figures, separated by a dot. */
$row_meta = static function (array $p, array $bits): string {
    $bits = array_values(array_filter(array_merge([(string)($p['employer_name'] ?? ''), place_label($p)], $bits), fn($b) => trim($b) !== ''));
    return implode(' · ', array_map('e', $bits));
};
$row_pay = static function (array $p): string {
    $sal = list_salary($p);
    return $sal ? $sal['text'] . ($sal['estimated'] ? ' (estimat)' : '') : '';
};
$chips = $query_error === null ? active_filter_chips() : [];
foreach ($chips as &$_c) if ($_c['href'] === '') $_c['href'] = '/alerte/nou/';   // an empty href would reload the page with its query
unset($_c);
$chips_clear_href = '/alerte/nou/';

if ($frag === '') require __DIR__ . '/../inc/header.php';
if ($frag === ''):
?>
<div class="w-full max-w-screen-xl px-4 sm:px-6 py-6" data-alert-builder hx-history="false">
  <h1 class="g2-heading-page">Construiește o căutare</h1>
  <p class="mt-2 max-w-3xl">Alege filtrele sau un exemplu. Vezi ce este activ acum și ce s-a publicat înainte. Apoi urmărește căutarea.</p>
<?php endif; // full page ?>

<?php if ($frag !== 'ab-result'): ?>
  <div id="ab-main" class="mt-4 flex flex-col gap-6 lg:grid lg:grid-cols-[20rem_minmax(0,1fr)] lg:items-start lg:gap-x-8 lg:gap-y-6">
<?php endif; ?>

    <?php /* The right column's parts and the sample queries: one region that a filter change swaps. It has no box of its
       own (`contents`), so that on a narrow screen the summary comes before the filters, and on a wide one the grid
       puts the filters on the left. */ ?>
    <div id="ab-result" class="contents">
      <nav aria-label="Exemple de căutări" class="order-1 lg:col-span-2 lg:row-start-1" data-ab-samples>
        <h2 class="g2-heading-item">Exemple</h2>
        <ul class="mt-2 flex flex-wrap gap-2">
<?php foreach ($samples as $sm): ?>
          <li><a class="g2-chip" href="<?= e($sm['href']) ?>" data-ab-sample="<?= e($sm['key']) ?>"
                 hx-get="<?= e($sm['href']) ?>" hx-target="#ab-main" hx-swap="outerHTML" hx-push-url="true"<?= $sm['current'] ? ' aria-current="true"' : '' ?>><svg class="sub-ico" aria-hidden="true"><use href="#<?= e($sm['icon']) ?>"/></svg><?= e($sm['label']) ?></a></li>
<?php endforeach; ?>
        </ul>
      </nav>

      <div id="ab-summary" class="order-2 min-w-0 lg:col-start-2 lg:row-start-2" data-ab-summary>
<?php if ($query_error !== null): ?>
        <?= al_notice('alert', 'Cerere invalidă: ' . e($query_error) . '.') ?>
<?php elseif ($key !== ''): ?>
        <div data-active-chips class="flex flex-wrap items-center gap-1.5">
          <?php require __DIR__ . '/../partials/chip_links.php'; ?>
        </div>
        <p class="mt-3" data-ab-active>
<?php if ($active === null): ?>
          Nu am putut număra anunțurile active acum.
<?php elseif ($active === 0): ?>
          Azi: <strong>niciun anunț activ</strong>.
<?php else: ?>
          Azi: <strong><?= e($plural($active, 'anunț activ', 'anunțuri active')) ?></strong>.
<?php endif; ?>
        </p>
<?php if ($active): ?>
        <p class="mt-1 lg:hidden"><a href="#ab-rest" class="text-gov underline" data-ab-jump>Vezi rezultatul (<?= e($fmt($active)) ?>) <span aria-hidden="true">↓</span></a></p>
<?php endif; ?>
<?php endif; ?>
      </div>

      <div id="ab-rest" class="order-4 flex min-w-0 flex-col gap-8 lg:col-start-2 lg:row-start-3" data-ab-result>
<?php if ($query_error !== null): ?>
<?php elseif ($submitted && $key === ''): ?>
        <?= al_notice('note', 'Alege cel puțin un filtru.') ?>
<?php elseif ($key === ''): ?>
        <p data-ab-empty>Alege un filtru sau un exemplu de mai sus.</p>
<?php else: ?>

        <div data-ab-follow>
<?php $follow_here = true; $follow_params = $params; $follow_email = al_enabled(); require __DIR__ . '/../partials/follow_block.php'; ?>
<?php if (!al_enabled()): ?>
          <?= al_notice('note', 'Alertele pe email nu sunt disponibile încă. Încearcă mai târziu.') ?>
<?php endif; ?>
        </div>

        <section aria-labelledby="ab-stat-h" data-ab-stats>
          <h2 id="ab-stat-h" class="g2-heading-section">Statistici</h2>
<?php if (!$hist['available']): ?>
          <p class="mt-2" data-ab-history-missing>Istoricul nu este disponibil acum. Poți să te abonezi oricum.</p>
<?php else:
    $rare = $hist['total'] < AB_RARE_BELOW;
    $max_n = max(1, ...array_column($hist['months'], 'n'));
?>
<?php if ($rare): ?>
          <p class="mt-2" data-ab-rare>rar: <?= e($n_postings($hist['total'])) ?> din <?= e($from_label) ?></p>
<?php else: ?>
          <?php /* The bars repeat the second column of the table; the table is the accessible form. */ ?>
          <svg viewBox="0 0 320 64" preserveAspectRatio="none" aria-hidden="true" data-ab-chart
               class="mt-3 block h-16 w-full max-w-md overflow-visible">
            <line x1="0" x2="320" y1="63.5" y2="63.5" class="pg-baseline" vector-effect="non-scaling-stroke"></line>
<?php $slot = 320 / count($hist['months']); foreach ($hist['months'] as $i => $m):
        $h = round($m['n'] / $max_n * 60, 2); ?>
            <rect x="<?= round($i * $slot + $slot * 0.1, 2) ?>" y="<?= round(63 - $h, 2) ?>" width="<?= round($slot * 0.8, 2) ?>" height="<?= $h ?>" class="fill-chart"></rect>
<?php endforeach; ?>
          </svg>
<?php endif; ?>
          <div class="g2-table-wrap mt-3" role="region" aria-label="Istoricul căutării, pe luni" tabindex="0">
            <table class="g2-table" data-ab-table>
              <caption class="g2-text-meta">Anunțuri publicate pe lună, din <?= e($from_label) ?>.</caption>
              <thead><tr>
                <th scope="col">Luna</th>
                <th scope="col" class="g2-cell-num">Anunțuri</th>
                <th scope="col" class="g2-cell-num">Salariu net median<br><span class="font-normal">de început – maxim</span></th>
                <th scope="col" class="g2-cell-num">Anunțuri cu salariu</th>
              </tr></thead>
              <tbody>
<?php foreach ($hist['months'] as $m): ?>
                <tr data-ab-month="<?= e($m['month']) ?>">
                  <th scope="row"><?= e(ab_month_label($m['month'])) ?><?= $m['partial'] ? ' (în curs)' : '' ?></th>
                  <td class="g2-cell-num"><?= e($fmt($m['n'])) ?></td>
                  <td class="g2-cell-num whitespace-nowrap"><?= $m['net'] === null ? '–' : e($fmt($m['net'])) . ($m['net_hi'] > $m['net'] ? '–' . e($fmt($m['net_hi'])) : '') . ' lei' ?></td>
                  <td class="g2-cell-num"><?= e($fmt($m['figures'])) ?></td>
                </tr>
<?php endforeach; ?>
              </tbody>
            </table>
          </div>
          <ul class="mt-3 max-w-3xl list-disc space-y-1 pl-5 text-sm text-ink-muted" data-ab-notes>
            <li>Istoricul numără anunțurile, nu posturile. Include și anunțurile închise.</li>
            <li>Salariul este cel anunțat, altfel cel estimat, net lunar. Prima cifră este mediana salariilor de început (fără vechime și gradații). A doua este mediana salariilor maxime ale acelorași anunțuri. Salariul unei persoane depinde de vechime și de grad. Mediana are sens de la <?= (int)AB_SALARY_MIN_FIGURES ?> anunțuri cu salariu în sus.</li>
<?php if ($hist['q_ignored']): ?>
            <li data-ab-q-note>Istoricul și anunțurile închise nu folosesc cuvintele căutate. Anunțurile active și alerta le folosesc.</li>
<?php endif; ?>
<?php if ($hist['built']): ?>
            <li>Date din <?= e((new DateTimeImmutable($hist['built']))->setTimezone(new DateTimeZone('Europe/Bucharest'))->format('d.m.Y')) ?>.</li>
<?php endif; ?>
          </ul>
<?php endif; ?>
        </section>

        <section aria-labelledby="ab-act-h" data-ab-active-list>
          <h2 id="ab-act-h" class="g2-heading-section">Active acum</h2>
<?php if ($active_rows): ?>
          <ul class="mt-2 text-sm" data-ab-rows="active">
<?php foreach ($active_rows as $r): $dt = display_title($r); $dl = posting_deadline($r); $pay = $row_pay($r); ?>
            <li class="border-t border-line py-2" data-ab-row="<?= (int)$r['id'] ?>">
              <a href="<?= e(job_url($r)) ?>" class="font-medium"><?= e($dt['primary']) ?></a>
              <p class="text-xs text-ink-muted"><?= $row_meta($r, array_filter([$dl['date'] ? 'termen ' . fmt_date($dl['date']) : '', $pay])) ?></p>
            </li>
<?php endforeach; ?>
          </ul>
          <p class="mt-3 text-sm"><a href="<?= e($list_href) ?>" class="text-gov underline" data-ab-list-link><?= $active === 1 ? 'Vezi anunțul în listă' : 'Vezi toate cele ' . e($fmt((int)$active)) . ' în listă' ?> <span aria-hidden="true">→</span></a></p>
<?php else: ?>
          <p class="mt-2 text-sm">Azi niciun anunț activ nu se potrivește.</p>
<?php endif; ?>
        </section>

        <section aria-labelledby="ab-past-h" data-ab-past-list>
          <h2 id="ab-past-h" class="g2-heading-section">Anunțuri închise</h2>
<?php if (!$past['available']): ?>
          <p class="mt-2 text-sm">Anunțurile închise nu sunt disponibile acum.</p>
<?php elseif (!$past['rows']): ?>
          <p class="mt-2 text-sm">Niciun anunț închis nu se potrivește, din <?= e($from_label) ?>.</p>
<?php else: ?>
          <ul class="mt-2 text-sm" data-ab-rows="past">
<?php foreach ($past['rows'] as $r): $dt = display_title($r); $pay = $row_pay($r); ?>
            <li class="border-t border-line py-2" data-ab-row="<?= (int)$r['id'] ?>" data-ab-ours="<?= $r['ours'] ? '1' : '0' ?>">
<?php if ($r['ours']): ?>
              <a href="<?= e($r['href']) ?>" class="font-medium"><?= e($dt['primary']) ?></a>
<?php elseif ($r['href'] !== ''): ?>
              <a href="<?= e($r['href']) ?>" rel="noopener" class="font-medium"><?= e($dt['primary']) ?></a>
              <span class="text-xs text-ink-muted">la sursă (poate să nu mai existe)</span>
<?php else: ?>
              <span class="font-medium"><?= e($dt['primary']) ?></span>
<?php endif; ?>
              <p class="text-xs text-ink-muted"><?= $row_meta($r, array_filter([ab_month_label(substr((string)$r['published_at'], 0, 7)), $pay])) ?></p>
            </li>
<?php endforeach; ?>
          </ul>
          <p class="mt-3 text-sm text-ink-muted" data-ab-past-total><?= e($plural($past['total'], 'anunț închis', 'anunțuri închise')) ?> din <?= e($from_label) ?><?= $past['total'] > count($past['rows']) ? '. Arătăm cele mai noi ' . AB_ROWS . '.' : '.' ?></p>
<?php endif; ?>
        </section>
<?php endif; // a search ?>
      </div>
    </div>

<?php if ($frag !== 'ab-result'): ?>
    <aside id="ab-filters" aria-labelledby="ab-filters-h" class="order-3 min-w-0 lg:col-start-1 lg:row-span-2 lg:row-start-2">
      <h2 id="ab-filters-h" class="g2-heading-section">Filtre</h2>
      <form method="get" action="/alerte/nou/" class="mt-3" data-ab-form
            hx-get="/alerte/nou/" hx-target="#ab-result" hx-swap="outerHTML" hx-push-url="true"
            hx-trigger="change delay:400ms, input delay:500ms from:#ab-q, submit" hx-sync="this:replace" hx-indicator="#ab-rest">
<?php foreach (ab_groups() as $g):
    $param = $g['param'];
    $sel = $chosen($param);
    $field = param_field($param);
    if ($g['kind'] === 'text'): ?>
    <div class="g2-field max-w-xl">
      <label class="g2-label" for="ab-q"><?= e($g['label']) ?></label>
      <input class="g2-input" id="ab-q" name="q" type="search" value="<?= e((string)($params['q'] ?? '')) ?>" maxlength="200" autocomplete="off" aria-describedby="ab-q-help">
      <p class="g2-text-meta" id="ab-q-help"><?= e($g['help']) ?></p>
    </div>
<?php
    elseif ($g['kind'] === 'check'):
        $opts = ab_options($g);
        $known = array_column($opts, 'val');
        foreach ($sel as $v) if (!in_array($v, $known, true)) $opts[] = ['val' => $v, 'label' => filter_value_label($param, $v)];
?>
    <details class="border-b border-line py-2" data-ab-group="<?= e($param) ?>"<?= $sel ? ' open' : '' ?>>
      <summary class="cursor-pointer py-1 text-sm font-semibold text-ink"><?= e($g['label']) ?><?= $sel ? ' <span class="font-mono text-gov">(' . count($sel) . ')</span>' : '' ?></summary>
      <div class="mt-1 grid grid-cols-1 gap-x-4 sm:grid-cols-2 lg:grid-cols-1">
<?php foreach ($opts as $o): ?>
        <label class="flex min-h-[2rem] items-center gap-2 py-1 text-sm text-ink">
          <input type="checkbox" class="accent-gov shrink-0" name="<?= e($field) ?>" value="<?= e($o['val']) ?>"<?= checked_if(in_array($o['val'], $sel, true)) ?>>
          <span><?= e($o['label']) ?></span>
        </label>
<?php endforeach; ?>
      </div>
    </details>
<?php
    elseif ($g['kind'] === 'pick'):
        $values = ab_pick_values($g);
        $id = 'ab-list-' . $param;
        $slots = array_pad($sel, max(3, count($sel)), '');
?>
    <details class="border-b border-line py-2" data-ab-group="<?= e($param) ?>"<?= $sel ? ' open' : '' ?>>
      <summary class="cursor-pointer py-1 text-sm font-semibold text-ink"><?= e($g['label']) ?><?= $sel ? ' <span class="font-mono text-gov">(' . count($sel) . ')</span>' : '' ?></summary>
<?php if (!empty($g['help'])): ?>
      <p class="g2-text-meta mt-1"><?= e($g['help']) ?></p>
<?php endif; ?>
      <div class="mt-1 flex flex-col gap-2 max-w-xl">
<?php foreach ($slots as $i => $v): ?>
        <input class="g2-input" type="text" list="<?= e($id) ?>" name="<?= e($field) ?>" value="<?= e($v) ?>" maxlength="300" autocomplete="off" aria-label="<?= e($g['label']) ?>, <?= $i + 1 ?>">
<?php endforeach; ?>
      </div>
<?php if ($param === 'skill'): $mode = ($params['skill_mode'] ?? 'all') === 'any' ? 'any' : 'all'; ?>
      <fieldset class="mt-2 flex flex-wrap gap-x-4 text-sm text-ink">
        <legend class="g2-text-meta">Câte competențe trebuie să aibă anunțul</legend>
        <label class="flex min-h-[2rem] items-center gap-2"><input type="radio" class="accent-gov" name="skill_mode" value="all"<?= checked_if($mode === 'all') ?>> toate</label>
        <label class="flex min-h-[2rem] items-center gap-2"><input type="radio" class="accent-gov" name="skill_mode" value="any"<?= checked_if($mode === 'any') ?>> oricare</label>
      </fieldset>
<?php endif; ?>
      <datalist id="<?= e($id) ?>">
<?php foreach ($values as $v): ?><option value="<?= e($v) ?>"></option>
<?php endforeach; ?>
      </datalist>
    </details>
<?php endif; endforeach; ?>

    <?php /* The yes/no switches and the computer choice: one group, after the lists. */ ?>
    <details class="border-b border-line py-2" data-ab-group="conditii"<?= array_intersect_key($params, array_flip(['remote', 'shift', 'parttime', 'temp_vacant', 'remote_apply', 'has_salary', 'computer'])) ? ' open' : '' ?>>
      <summary class="cursor-pointer py-1 text-sm font-semibold text-ink">Alte condiții</summary>
      <div class="mt-1 grid grid-cols-1 gap-x-4 sm:grid-cols-2 lg:grid-cols-1">
<?php foreach (ab_groups() as $g): if ($g['kind'] !== 'switch') continue; ?>
        <label class="flex min-h-[2rem] items-center gap-2 py-1 text-sm text-ink">
          <input type="checkbox" class="accent-gov shrink-0" name="<?= e($g['param']) ?>" value="1"<?= checked_if(isset($params[$g['param']])) ?>>
          <span><?= e($g['label']) ?></span>
        </label>
<?php endforeach; ?>
      </div>
      <div class="g2-field mt-2 max-w-xs">
        <label class="g2-label" for="ab-computer">Calculator</label>
        <select class="g2-input" id="ab-computer" name="computer">
          <option value="">Oricare</option>
          <option value="solicitat"<?= selected_if(($params['computer'] ?? '') === 'solicitat') ?>>Calculator solicitat</option>
          <option value="nesolicitat"<?= selected_if(($params['computer'] ?? '') === 'nesolicitat') ?>>Fără calculator</option>
        </select>
      </div>
    </details>
        <div class="mt-4 flex flex-wrap gap-3">
          <button class="g2-btn" type="submit">Arată rezultatul</button>
          <a class="g2-btn g2-secondary" href="/alerte/nou/">Șterge alegerile</a>
        </div>
      </form>
    </aside>
  </div>
<?php endif; ?>

<?php if ($frag === ''): ?>
  <p class="mt-6 text-sm text-ink-muted"><a href="/alerte/" class="text-gov underline">Abonamentele mele</a></p>
</div>
<script src="/static/feed-links.js?v=<?= @filemtime(__DIR__ . '/../static/feed-links.js') ?: '1' ?>"></script>
<script src="/static/alert-builder.js?v=<?= @filemtime(__DIR__ . '/../static/alert-builder.js') ?: '1' ?>" defer></script>
<?php require __DIR__ . '/../inc/footer.php'; ?>
<?php endif; ?>
