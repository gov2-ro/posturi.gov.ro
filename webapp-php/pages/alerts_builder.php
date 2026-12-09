<?php
/**
 * ALERT-BUILDER — /alerte/nou/: build an alert for any filter, see how often it matched, then subscribe.
 *
 * GET only, no JavaScript needed. The form lists every filter group, also the options that no active
 * posting matches today (the list hides them). After a submit the page shows today's count, the history
 * (postings and median pay per month, from history.sqlite) and the button to the subscribe form with the
 * search key of the filters (ADR 0001). Brief: docs/briefs/2026-12-09-alert-builder-history.md.
 */
declare(strict_types=1);

require_once __DIR__ . '/../inc/alert_builder.php';

header('Cache-Control: no-store');
header('Expires: Thu, 01 Jan 1970 00:00:00 GMT');

$raw = $alerts_get ?? [];
[$valid, $query_error] = validated_query($raw);
if ($query_error !== null) http_response_code(400);
$params = $query_error === null ? ab_filters($valid) : [];
$submitted = $raw !== [];
$today = ro_today();

$key = $params ? search_key($params) : '';
$active = null;
$hist = null;
if ($key !== '') {
    try {
        $active = ab_active_count($params);
    } catch (Throwable $e) {
        $active = null;
    }
    $hist = ab_history($params, $today);
}

$page_title = 'Construiește o alertă';
$meta_description = 'Alege filtrele, vezi câte anunțuri s-au potrivit în fiecare lună și primește alerte pe email.';
$head_extra = $submitted ? '<meta name="robots" content="noindex">' : '';

/** The chosen values of a parameter, as strings. */
$chosen = static fn(string $p): array => array_map('strval', (array)($params[$p] ?? []));
$fmt = static fn(int $n): string => number_format($n, 0, ',', '.');
$n_postings = static fn(int $n): string => $n === 1 ? '1 anunț' : $fmt($n) . ' anunțuri';

require __DIR__ . '/../inc/header.php';
?>
<div class="w-full max-w-5xl px-4 sm:px-6 py-6" data-alert-builder>
  <h1 class="g2-heading-page">Construiește o alertă</h1>
  <p class="mt-2 max-w-3xl">Alege filtrele. Vezi câte anunțuri s-au potrivit în fiecare lună. Apoi primești pe email anunțurile noi.
    Formularul arată și opțiunile fără anunțuri active azi.</p>

<?php if ($query_error !== null): ?>
  <?= al_notice('alert', 'Cerere invalidă: ' . e($query_error) . '.') ?>
<?php elseif ($submitted && $key === ''): ?>
  <?= al_notice('note', 'Alege cel puțin un filtru.') ?>
<?php elseif ($key !== ''): ?>
  <section class="mt-6" aria-labelledby="ab-result" data-ab-result>
    <h2 id="ab-result" class="g2-heading-section">Rezultat</h2>
    <p class="mt-2" data-ab-active>
    <?php if ($active === null): ?>
      Nu am putut număra anunțurile active acum.
    <?php elseif ($active === 0): ?>
      Azi niciun anunț activ nu se potrivește. <a href="<?= e(al_list_href($key)) ?>" class="text-gov underline">Deschide lista</a>.
    <?php else: ?>
      Azi se potrivesc <strong><?= e($n_postings($active)) ?></strong> active. <a href="<?= e(al_list_href($key)) ?>" class="text-gov underline">Deschide lista</a>.
    <?php endif; ?>
    </p>

    <h3 class="g2-heading-item mt-6">Istoric</h3>
<?php if (!$hist['available']): ?>
    <p class="mt-2" data-ab-history-missing>Istoricul nu este disponibil acum. Poți să te abonezi oricum.</p>
<?php else:
    $from = ab_month_label(AB_HISTORY_FROM);
    $rare = $hist['total'] < AB_RARE_BELOW;
    $max_n = max(1, ...array_column($hist['months'], 'n'));
?>
<?php if ($rare): ?>
    <p class="mt-2" data-ab-rare>rar: <?= e($n_postings($hist['total'])) ?> din <?= e($from) ?></p>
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
    <div class="g2-table-wrap mt-3" role="region" aria-label="Istoricul alertei, pe luni" tabindex="0">
      <table class="g2-table" data-ab-table>
        <caption class="g2-text-meta">Anunțuri publicate pe lună, din <?= e($from) ?>.</caption>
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
            <td class="g2-cell-num"><?= $m['net'] === null ? '–' : e($fmt($m['net'])) . ($m['net_hi'] > $m['net'] ? '–' . e($fmt($m['net_hi'])) : '') . ' lei' ?></td>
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
      <li data-ab-q-note>Istoricul nu folosește cuvintele căutate. Alerta le folosește.</li>
<?php endif; ?>
<?php if ($hist['built']): ?>
      <li>Date din <?= e((new DateTimeImmutable($hist['built']))->setTimezone(new DateTimeZone('Europe/Bucharest'))->format('d.m.Y')) ?>.</li>
<?php endif; ?>
    </ul>
<?php endif; ?>

    <div class="mt-6" data-ab-subscribe>
<?php if (al_enabled()): ?>
      <a class="g2-btn" href="/alerte/abonare/?cheie=<?= e(rawurlencode($key)) ?>" data-ab-subscribe-link>Primește alerte pe email</a>
      <p class="mt-2 max-w-2xl text-sm text-ink-muted">Primești un rezumat la fiecare 3 zile, când apar anunțuri noi.</p>
<?php else: ?>
      <?= al_notice('note', 'Alertele pe email nu sunt disponibile încă. Încearcă mai târziu.') ?>
<?php endif; ?>
    </div>
  </section>
<?php endif; ?>

  <h2 class="g2-heading-section mt-8"><?= $key !== '' ? 'Schimbă filtrele' : 'Filtre' ?></h2>
  <form method="get" action="/alerte/nou/" class="mt-3" data-ab-form>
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
      <div class="mt-1 grid gap-x-4 sm:grid-cols-2 lg:grid-cols-3">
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
      <div class="mt-1 grid gap-x-4 sm:grid-cols-2">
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
      <button class="g2-btn" type="submit">Arată istoricul</button>
      <a class="g2-btn g2-secondary" href="/alerte/nou/">Șterge alegerile</a>
    </div>
  </form>
  <p class="mt-6 text-sm text-ink-muted"><a href="/alerte/" class="text-gov underline">Abonamentele mele</a></p>
</div>
<?php require __DIR__ . '/../inc/footer.php'; ?>
