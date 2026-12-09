<?php
/**
 * ALERT-BUILDER-V4: the county selector of the alert builder, as the tile map of the home page (HOME_COUNTY_TILES) with one
 * checkbox for each tile. The field is `judet[]` and the value is the county slug, as with the old list of 42 checkboxes,
 * so the search key does not change. Every tile is a real checkbox (Tab and Space work; the focus ring shows). A ticked tile
 * is filled with the `gov` role colour. A selected value that has no tile stays in the form as a hidden input.
 *
 * In: $field (the name of the field), $sel (the chosen slugs), $opts (list of val/label: the names of the counties),
 *     $clear_href (the address of the same search without counties).
 */
declare(strict_types=1);

$_ct_names = array_column($opts, 'label', 'val');
$_ct_slugs = array_column(HOME_COUNTY_TILES, 0);
?>
      <div class="pg-tiles mt-2" role="group" aria-label="Alege județele pe hartă" data-ab-county-tiles>
<?php foreach (HOME_COUNTY_TILES as $_ct_code => [$_ct_slug, $_ct_col, $_ct_row]):
    $_ct_name = $_ct_names[$_ct_slug] ?? $_ct_slug; ?>
        <label class="pg-tile" title="<?= e($_ct_name) ?>" style="grid-column: <?= $_ct_col ?>; grid-row: <?= $_ct_row ?>">
          <input type="checkbox" name="<?= e($field) ?>" value="<?= e($_ct_slug) ?>" aria-label="<?= e($_ct_name) ?>"<?= checked_if(in_array($_ct_slug, $sel, true)) ?>>
          <span aria-hidden="true"><?= e($_ct_code) ?></span>
        </label>
<?php endforeach; ?>
      </div>
<?php foreach ($sel as $_ct_v): if (in_array($_ct_v, $_ct_slugs, true)) continue; ?>
      <input type="hidden" name="<?= e($field) ?>" value="<?= e($_ct_v) ?>" data-ab-extra>
<?php endforeach; ?>
      <p class="mt-2 text-sm"><a href="<?= e($clear_href) ?>" class="text-gov underline" data-ab-clear-counties
         hx-get="<?= e($clear_href) ?>" hx-target="#ab-main" hx-swap="outerHTML" hx-push-url="true">Toate județele</a></p>
