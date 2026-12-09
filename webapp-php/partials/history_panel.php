<?php
/**
 * LIST-HISTORY: the closed panel "Istoricul căutării" of the list page. Part of #results, so every filter change brings
 * a new, closed panel with the new key. Opening it loads the fragment /istoric/?<key> once (HTMX); without JavaScript,
 * the opened panel shows a link to the same history in the builder. The panel shows only for a search with a filter
 * other than the text `q`: history.sqlite has no text index, so the history of `q` alone would be the whole file.
 *
 * In: $_GET (the validated query of the list).
 */
declare(strict_types=1);

require_once __DIR__ . '/../inc/alert_builder.php';

$_hp_filters = ab_filters($_GET);
unset($_hp_filters['q']);
if ($_hp_filters):
    $_hp_key = search_key(ab_filters($_GET));
?>
<details class="mb-3 border-b border-line pb-2" data-hist-panel
         hx-get="/istoric/?<?= e($_hp_key) ?>" hx-trigger="toggle once" hx-target="find [data-hist-body]" hx-swap="innerHTML" hx-push-url="false" hx-sync="this:drop">
  <summary class="inline-flex min-h-[44px] cursor-pointer items-center text-sm font-medium text-gov">Istoricul căutării</summary>
  <div data-hist-body>
    <p class="py-2 text-sm"><a href="/alerte/nou/?<?= e($_hp_key) ?>" class="text-gov underline" data-hist-link>Vezi istoricul căutării în constructorul de alerte →</a></p>
  </div>
</details>
<?php endif; ?>
