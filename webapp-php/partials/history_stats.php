<?php
/**
 * The statistics of a search over time (ALERT-BUILDER-V3): the "rar" text below 10 postings, else two small charts on the
 * same month axis (postings per month; median net pay, starting and maximum), the notes, and the table of exact values in
 * a closed <details>. One partial, so that the alert builder and a later panel on the list page show the same thing.
 *
 * In: $hist, the result of ab_history() (inc/alert_builder.php). No other input. The heading of the section is the caller's.
 *
 * Why two charts and not one with two y axes: the count is in postings and the pay in lei; a second axis makes the
 * crossings of the lines arbitrary. No absolute minimum or maximum of the pay: the ranges reach 4.5 times the starting
 * pay, so the extremes are outliers and would flatten the medians.
 */
declare(strict_types=1);

require_once __DIR__ . '/../inc/alert_builder.php';

$_hs_fmt = static fn(int $n): string => number_format($n, 0, ',', '.');
$_hs_posts = static fn(int $n): string => $n === 1 ? '1 anunț' : $_hs_fmt($n) . ' anunțuri';
if (!$hist['available']): ?>
          <p class="mt-2" data-ab-history-missing>Istoricul nu este disponibil acum. Poți să te abonezi oricum.</p>
<?php else:
    $_hs_from = ab_month_label(AB_HISTORY_FROM);
    $_hs_rare = $hist['total'] < AB_RARE_BELOW;
    if ($_hs_rare): ?>
          <p class="mt-2" data-ab-rare>rar: <?= e($_hs_posts($hist['total'])) ?> din <?= e($_hs_from) ?></p>
<?php else:
        $_hs_c = ab_charts($hist['months']);
        [$_hs_ns, $_hs_nd] = ab_line_paths($_hs_c['n']['points']);
        [$_hs_ls, $_hs_ld] = ab_line_paths($_hs_c['pay']['points'], 'y');
        [$_hs_hs, $_hs_hd] = ab_line_paths($_hs_c['pay']['points'], 'y_hi');
        $_hs_band = ab_band_path($_hs_c['pay']['points']);
        $_hs_axis = static function (array $c) use ($_hs_c): void {
            // The months before HISTORY_COMPLETE_SINCE: a muted band under the grid, with its label at the top.
            if ($_hs_c['band']): $b = $_hs_c['band']; ?>
            <rect x="<?= $b['x'] ?>" y="<?= $b['y'] ?>" width="<?= $b['w'] ?>" height="<?= $b['h'] ?>" class="ab-incomplete" data-ab-incomplete></rect>
            <text x="<?= $b['x'] + 4 ?>" y="<?= $b['y'] + 17 ?>" class="ab-axis ab-axis-small">colectare incompletă</text>
<?php       endif;
            foreach ($c['ticks'] as $t): ?>
            <line x1="<?= $_hs_c['x0'] ?>" x2="<?= $_hs_c['x1'] + 4 ?>" y1="<?= $t['y'] ?>" y2="<?= $t['y'] ?>" class="ab-grid"></line>
            <text x="<?= $_hs_c['x0'] - 6 ?>" y="<?= $t['y'] + 4 ?>" text-anchor="end" class="ab-axis"><?= e($t['label']) ?></text>
<?php       endforeach;
            foreach ($_hs_c['xs'] as $x): ?>
            <text x="<?= $x['x'] ?>" y="<?= $_hs_c['bot'] + 16 ?>" text-anchor="middle" class="ab-axis"><?= e($x['label']) ?></text>
<?php           if ($x['partial']): ?>
            <text x="<?= $x['x'] ?>" y="<?= $_hs_c['bot'] + 28 ?>" text-anchor="middle" class="ab-axis ab-axis-small">(în curs)</text>
<?php           endif;
            endforeach;
        };
?>
          <?php /* The charts repeat the values of the table below (closed <details>); the points have a <title>. */ ?>
          <div class="mt-3 flex max-w-lg flex-col gap-4" data-ab-charts>
            <figure>
              <figcaption class="g2-label">Anunțuri pe lună</figcaption>
              <svg viewBox="0 0 <?= $_hs_c['w'] ?> <?= $_hs_c['h'] ?>" role="img" class="block h-auto w-full" data-ab-chart="n"
                   aria-label="Anunțuri pe lună, din <?= e($_hs_from) ?>: <?= e(implode('; ', array_column($_hs_c['n']['points'], 'title'))) ?>">
<?php $_hs_axis($_hs_c['n']); ?>
                <path d="<?= e($_hs_ns) ?>" class="ab-line ab-line-n"></path>
<?php if ($_hs_nd !== ''): ?>
                <path d="<?= e($_hs_nd) ?>" class="ab-line ab-line-n ab-dash"></path>
<?php endif; ?>
<?php foreach ($_hs_c['n']['points'] as $p): ?>
                <circle cx="<?= $p['x'] ?>" cy="<?= $p['y'] ?>" r="4" class="ab-dot ab-dot-n<?= $p['partial'] ? ' ab-dot-open' : '' ?>"><title><?= e($p['title']) ?></title></circle>
<?php endforeach; ?>
              </svg>
            </figure>
            <figure>
              <figcaption class="g2-label">Salariu net, mediana</figcaption>
<?php if (!$_hs_c['pay']['has']): ?>
              <p class="g2-text-meta" data-ab-no-pay>Niciun anunț din această căutare nu are salariu.</p>
<?php else: ?>
              <svg viewBox="0 0 <?= $_hs_c['w'] ?> <?= $_hs_c['h'] ?>" role="img" class="block h-auto w-full" data-ab-chart="pay"
                   aria-label="Salariu net, mediana, de început și maxim, în lei: <?= e(implode('; ', array_filter(array_map(fn($p) => $p ? $p['title_lo'] . ', ' . substr($p['title_hi'], strpos($p['title_hi'], ': ') + 2) : null, $_hs_c['pay']['points'])))) ?>">
<?php $_hs_axis($_hs_c['pay']); ?>
                <path d="<?= e($_hs_band) ?>" class="ab-band"></path>
                <path d="<?= e($_hs_hs) ?>" class="ab-line ab-line-hi"></path>
                <path d="<?= e($_hs_ls) ?>" class="ab-line ab-line-lo"></path>
<?php if ($_hs_hd !== ''): ?>
                <path d="<?= e($_hs_hd) ?>" class="ab-line ab-line-hi ab-dash"></path>
<?php endif;
      if ($_hs_ld !== ''): ?>
                <path d="<?= e($_hs_ld) ?>" class="ab-line ab-line-lo ab-dash"></path>
<?php endif;
      foreach ($_hs_c['pay']['points'] as $p): if ($p === null) continue; ?>
                <circle cx="<?= $p['x'] ?>" cy="<?= $p['y_hi'] ?>" r="3.5" class="ab-dot ab-dot-hi<?= $p['partial'] ? ' ab-dot-open' : '' ?>"><title><?= e($p['title_hi']) ?></title></circle>
                <circle cx="<?= $p['x'] ?>" cy="<?= $p['y'] ?>" r="3.5" class="ab-dot ab-dot-lo<?= $p['partial'] ? ' ab-dot-open' : '' ?>"><title><?= e($p['title_lo']) ?></title></circle>
<?php endforeach;
      foreach ($_hs_c['pay']['labels'] as $l): ?>
                <text x="<?= $l['x'] ?>" y="<?= $l['y'] ?>" class="ab-axis ab-label"><?= e($l['text']) ?></text>
<?php endforeach; ?>
              </svg>
<?php endif; ?>
            </figure>
          </div>
<?php endif; ?>
          <details class="mt-3" data-ab-values>
            <summary class="cursor-pointer text-sm text-gov underline">Vezi valorile pe luni</summary>
            <div class="g2-table-wrap mt-2" role="region" aria-label="Istoricul căutării, pe luni" tabindex="0">
              <table class="g2-table" data-ab-table>
                <caption class="g2-text-meta">Anunțuri publicate pe lună, din <?= e($_hs_from) ?>.</caption>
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
                    <td class="g2-cell-num"><?= e($_hs_fmt($m['n'])) ?></td>
                    <td class="g2-cell-num whitespace-nowrap"><?= $m['net'] === null ? '–' : e($_hs_fmt($m['net'])) . ($m['net_hi'] > $m['net'] ? '–' . e($_hs_fmt($m['net_hi'])) : '') . ' lei' ?></td>
                    <td class="g2-cell-num"><?= e($_hs_fmt($m['figures'])) ?></td>
                  </tr>
<?php endforeach; ?>
                </tbody>
              </table>
            </div>
          </details>
          <ul class="mt-3 max-w-3xl list-disc space-y-1 pl-5 text-sm text-ink-muted" data-ab-notes>
            <li>Istoricul numără anunțurile, nu posturile. Include și anunțurile închise.</li>
<?php if ($_hs_inc = ab_incomplete_note($hist['months'])): ?>
            <li data-ab-incomplete-note><?= e($_hs_inc) ?></li>
<?php endif; ?>
            <li>Salariul este cel anunțat, altfel cel estimat, net lunar. Prima cifră este mediana salariilor de început (fără vechime și gradații). A doua este mediana salariilor maxime ale acelorași anunțuri. Salariul unei persoane depinde de vechime și de grad. Mediana are sens de la <?= (int)AB_SALARY_MIN_FIGURES ?> anunțuri cu salariu în sus.</li>
<?php if ($hist['q_ignored']): ?>
            <li data-ab-q-note>Istoricul și anunțurile închise nu folosesc cuvintele căutate. Anunțurile active și alerta le folosesc.</li>
<?php endif; ?>
<?php if ($hist['built']): ?>
            <li>Date din <?= e((new DateTimeImmutable($hist['built']))->setTimezone(new DateTimeZone('Europe/Bucharest'))->format('d.m.Y')) ?>.</li>
<?php endif; ?>
          </ul>
<?php endif; ?>
