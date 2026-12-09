<?php
/**
 * LIST-HISTORY: /istoric/?<filters> — the history of a search as an HTML fragment (the panel of the list page loads it).
 * One URL, one response (BETA-CACHE): a plain GET with the canonical key, so it takes the default cache headers.
 * The numbers come from ab_history() and the markup from partials/history_stats.php, as on /alerte/nou/.
 * The query is already validated by index.php (a bad query got its 400 there).
 */
declare(strict_types=1);

require_once __DIR__ . '/../inc/alert_builder.php';

header('Content-Type: text/html; charset=utf-8');
header('X-Robots-Tag: noindex');

$params = ab_filters($_GET);
$has_filter = (bool)array_diff_key($params, ['q' => 1]);
$key = $params ? search_key($params) : '';
?>
<div data-hist-fragment>
<?php if (!$has_filter): ?>
  <p class="py-2 text-sm text-ink-muted" data-hist-empty>Alege cel puțin un filtru ca să vezi istoricul căutării.</p>
<?php else:
    $hist = ab_history($params, ro_today());
    if (!$hist['available']): ?>
  <p class="py-2 text-sm" data-hist-missing>Istoricul nu este disponibil acum.</p>
<?php else:
        require __DIR__ . '/../partials/history_stats.php'; ?>
  <p class="mt-3 text-sm"><a href="/alerte/nou/?<?= e($key) ?>" class="inline-flex min-h-[44px] items-center text-gov underline" data-hist-build>Construiește o alertă din această căutare →</a></p>
<?php endif;
endif; ?>
</div>
