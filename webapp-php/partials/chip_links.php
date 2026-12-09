<?php
/**
 * The active-filter chips: one link per value, each removing only itself, the connectives between them ("sau" inside a
 * group, "și" between groups) and "Șterge tot". Shared by the list (partials/result_list.php) and the alert builder.
 *
 * In: $chips (active_filter_chips()), $chips_clear_href (the link of "Șterge tot"; default the list).
 */
$chips_clear_href = $chips_clear_href ?? '/posturi/';
?>
  <?php $prev_param = null; foreach ($chips as $chip): ?>
    <?php if ($prev_param !== null):
        $same = $prev_param === $chip['param'];
        // Within a group the word tracks that group's actual mode, so the
        // Competențe any/all switch is legible from the chips too.
        $word = ($same && facet_mode($chip['param']) !== 'all') ? 'sau' : 'și'; ?>
      <span class="px-0.5 text-[11px] uppercase tracking-wide text-ink-muted <?= $same ? '' : 'font-semibold' ?>"><?= $word ?></span>
    <?php endif; $prev_param = $chip['param']; ?>
    <a href="<?= e($chip['href']) ?>"
       data-chip-param="<?= e($chip['param']) ?>"
       data-chip-value="<?= e($chip['value']) ?>"
       <?= !empty($chip['title']) ? 'title="' . e($chip['title']) . '"' : '' ?>
       class="inline-flex items-center gap-1 rounded-full border border-info-line bg-gov-light px-2.5 py-1 text-xs text-gov transition-colors hover:border-alert-line hover:bg-alert hover:text-alert-ink">
      <?php if ($chip['group'] !== ''): ?><span class="opacity-70"><?= e($chip['group']) ?>:</span><?php endif; ?>
      <span class="font-medium"><?= e($chip['label']) ?></span>
      <span aria-hidden="true" class="text-sm leading-none">×</span>
      <span class="sr-only">— elimină filtrul</span>
    </a>
  <?php endforeach; ?>
  <?php if (count($chips) > 1): ?>
    <a href="<?= e($chips_clear_href) ?>" class="px-2 py-1 text-xs text-ink-muted underline hover:text-gov">Șterge tot</a>
  <?php endif; ?>
