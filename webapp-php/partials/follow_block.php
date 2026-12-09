<?php
/**
 * The subscription block "Urmărește": the three feeds, the calendar and the email form (UX-04-FEEDS, UX-14).
 * One partial for two pages.
 *
 *   The list (pages/list.php): the default. Hidden or in the dialog for a search (the script of the list).
 *   The builder (pages/alerts_builder.php, ALERT-BUILDER-UI): $follow_here = true. The block is open in the page,
 *   has no close button, and has the bookmark button "Salvează căutarea". It is inside the swapped region,
 *   so the server renders its hrefs and its search key; $follow_params are the filters of the alert.
 *
 * In (optional): $follow_here bool, $follow_params array (the filters; feed URLs come from them, not from $_GET),
 * $follow_email bool (false hides the email form: the alerts are off).
 */
$follow_here = $follow_here ?? false;
$follow_email = $follow_email ?? true;
$fb_feed = isset($follow_params) ? static fn(string $f): string => feed_url_for($f, $follow_params) : 'feed_url';
?>
<?php /* UX-04-FEEDS, 261116: the one subscription block. Outside #filter-form
     (it holds its own email form, and forms cannot nest) and outside the white
     results box. With no filters (the landing) it stays here, open. For a
     search, the script hides it here and shows it in #follow-dialog when the
     reader presses "Urmărește". Without JavaScript it is always here, open.
     It is never inside #results, so HTMX never rebuilds it; syncFeedLinks()
     keeps every href in step with the address bar. Hrefs are server-rendered
     from the same filters (feed_url()), so the links are right without
     JavaScript too. Saved/hidden announcements are browser-local and are never
     part of these URLs. */
     $ics_abs = site_origin() . $fb_feed('posturi.ics');
     require_once __DIR__ . '/../inc/alerts_view.php'; ?>
  <section id="urmareste" aria-labelledby="urmareste-title" class="follow-block<?= $follow_here ? ' mt-0' : '' ?>">
    <div class="flex items-start justify-between gap-3">
      <h2 id="urmareste-title" class="text-base font-semibold text-ink"><?= $follow_here ? 'Urmărește căutarea' : 'Urmărește anunțurile noi' ?></h2>
<?php if (!$follow_here): ?>
      <button type="button" data-follow-close hidden aria-label="Închide"
              class="pref-btn my-0"><svg class="pref-ico" aria-hidden="true"><use href="#i-close"/></svg></button>
<?php endif; ?>
    </div>
<?php if ($follow_here): /* The bookmark of the browser: the button and the script of the list (static/searches.js). */ ?>
    <div data-search-bar hidden class="mt-2 flex flex-wrap items-center gap-x-3 gap-y-1">
      <div class="follow-group" role="group" aria-label="Căutarea aceasta">
        <button type="button" data-search-toggle hidden aria-pressed="false" class="follow-btn">
          <svg class="pref-ico" aria-hidden="true"><use href="#i-bookmark"/></svg><span data-search-toggle-label>Salvează căutarea</span></button>
      </div>
      <span data-search-msg role="status" aria-live="polite" class="text-xs text-ink-muted"></span>
    </div>
<?php endif; ?>
    <div id="urmareste-linkuri" class="mt-2 text-xs text-ink-muted">
      <?php /* The three feeds on one row. The name is the link; the icon-only
         button beside it copies that link (its aria-label says which). */ ?>
      <ul class="flex flex-wrap items-center gap-x-5 gap-y-2">
        <?php foreach ([['posturi.rss', 'RSS', 'i-feed'], ['posturi.atom', 'Atom', 'i-feed'], ['posturi.ics', 'Calendar iCal', 'i-calendar']] as [$feed_file, $feed_label, $feed_icon]): ?>
        <li class="inline-flex items-center gap-1">
          <a data-feed="<?= e($feed_file) ?>" href="<?= e($fb_feed($feed_file)) ?>" class="inline-flex items-center gap-1.5 py-1 text-sm text-gov hover:underline"><svg class="sub-ico" aria-hidden="true"><use href="#<?= $feed_icon ?>"/></svg><?= e($feed_label) ?></a>
          <button type="button" data-copy="<?= e($feed_file) ?>" hidden
                  aria-label="Copiază linkul <?= e($feed_label) ?>" title="Copiază linkul <?= e($feed_label) ?>"
                  class="pref-btn my-0"><svg class="sub-ico" aria-hidden="true"><use href="#i-copy"/></svg></button>
        </li>
        <?php endforeach; ?>
      </ul>
      <p id="feed-copy-status" role="status" aria-live="polite" class="mt-1 min-h-4 text-ink"></p>
      <label id="feed-copy-fallback" hidden class="mt-1 block">
        <span class="block">Copiază manual adresa:</span>
        <input id="feed-copy-url" type="text" readonly
               class="mt-1 w-full rounded border border-line-strong bg-sunken px-2 py-1 font-mono text-xs text-ink focus:border-gov focus:outline-none focus:ring-1 focus:ring-focus">
      </label>

      <?php /* Calendar subscription. `posturi.ics` is a live query, not a
         download — the browser only saves it because of the .ics filename.
         The feed names the calendar from the filters (feed_calendar_name()). */ ?>
      <div class="mt-3 flex flex-wrap items-baseline gap-x-4 gap-y-2 border-t border-line pt-3">
        <span class="font-semibold uppercase tracking-widest">Calendar</span>
        <a id="gcal-link" data-gcal
           href="https://calendar.google.com/calendar/u/0/r/settings/addbyurl?url=<?= e(rawurlencode($ics_abs)) ?>"
           target="_blank" rel="noopener"
           class="inline-flex items-center gap-1.5 py-1 text-gov hover:underline"><svg class="sub-ico" aria-hidden="true"><use href="#i-calendar-add"/></svg>Adaugă în Google Calendar</a>
        <a id="webcal-link" data-webcal
           href="<?= e(preg_replace('#^https?://#', 'webcal://', $ics_abs)) ?>"
           class="inline-flex items-center gap-1.5 py-1 text-gov hover:underline"><svg class="sub-ico" aria-hidden="true"><use href="#i-calendar-add"/></svg>Abonare (Apple / Outlook)</a>
      </div>

<?php if (!$follow_here): ?>
      <?php /* ALERT-BUILDER-V3: the history of this search is in the builder. The script of the list fills the key (syncFollow()). */ ?>
      <p data-ab-history hidden class="mt-3 border-t border-line pt-3"><a href="/alerte/nou/" class="inline-flex items-center gap-1.5 py-1 text-sm text-gov hover:underline">Vezi istoricul acestei căutări <span aria-hidden="true">→</span></a></p>
<?php endif; ?>
<?php if ($follow_email): ?>
      <?php /* UX-14 email alert, straight from the search: the same POST as
         /alerte/abonare/ (which answers it), so the search does not have to be
         saved first. A subscription needs a search key, so this part shows only
         for a search; the script fills the key, sort and label on every sync. */ ?>
      <form data-follow-email<?= $follow_here ? '' : ' hidden' ?> method="post" action="/alerte/abonare/"
            class="mt-3 border-t border-line pt-3">
        <input type="hidden" name="cheie" value="<?= $follow_here ? e(search_key($follow_params)) : '' ?>">
        <input type="hidden" name="sort" value="">
        <input type="hidden" name="nume" value="">
        <div class="sr-only" aria-hidden="true">
          <label for="fl-website">Nu completa acest câmp</label>
          <input type="text" id="fl-website" name="website" value="" tabindex="-1" autocomplete="off">
        </div>
        <label for="fl-email" class="inline-flex items-center gap-1.5 font-semibold uppercase tracking-widest"><svg class="sub-ico" aria-hidden="true"><use href="#i-mail"/></svg>Email</label>
        <div class="mt-1 flex flex-wrap items-center gap-2">
          <input type="email" id="fl-email" name="email" required maxlength="254" autocomplete="email" inputmode="email"
                 placeholder="adresa@exemplu.ro"
                 class="h-9 w-64 max-w-full rounded border border-line-strong bg-surface px-2 text-sm text-ink focus:border-gov focus:outline-none focus:ring-1 focus:ring-focus">
          <button type="submit" class="h-9 rounded border border-gov bg-gov px-3 text-sm font-medium text-on-gov focus:outline-none focus-visible:ring-2 focus-visible:ring-focus">Abonează-mă</button>
        </div>
        <?= al_consent_html() ?>
      </form>

<?php endif; ?>

      <ul id="feed-limits" class="mt-3 list-disc space-y-1 pl-4 leading-snug">
        <li>RSS/Atom: cele mai noi <?= FEED_ITEM_LIMIT ?> de anunțuri care corespund filtrelor. Calendar: primele <?= FEED_CAL_LIMIT ?> cu dată disponibilă, în ordinea termenului.</li>
        <li>Cât de des se reîmprospătează o abonare este hotărât de cititorul de fluxuri sau de aplicația de calendar, nu de acest site. Un fișier ICS descărcat sau importat este doar o copie de moment.</li>
        <li>Fluxurile nu sunt o arhivă completă: într-o căutare cu multe rezultate noi pot lipsi anunțuri apărute între două verificări. Nu trimit notificări imediate.</li>
      </ul>
    </div>
  </section>
