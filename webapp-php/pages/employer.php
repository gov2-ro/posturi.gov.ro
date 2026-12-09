<?php
declare(strict_types=1);

$slug = $_GET['slug'] ?? '';
if (!$slug) { http_response_code(404); echo "Not found"; exit; }

$stmt = db()->prepare("SELECT id, name, slug FROM employers WHERE slug = ?");
$stmt->execute([$slug]);
$employer = $stmt->fetch();
if (!$employer) { http_response_code(404); echo "Angajator negăsit."; exit; }

$today = ro_today();
$eid = (int)$employer['id'];

$total = (int)db()->prepare("SELECT COUNT(*) FROM job_postings WHERE employer_id = ?")->execute([$eid]) ? 0 : 0;
$stmt2 = db()->prepare("SELECT COUNT(*) FROM job_postings WHERE employer_id = ?");
$stmt2->execute([$eid]); $total = (int)$stmt2->fetchColumn();

// FIX-05: the shared status vocabulary — open applications vs known-closed.
$open_sql = "application_status IN (" . OPEN_STATUS_SQL . ")";
$stmt3 = db()->prepare("SELECT COUNT(*) FROM job_postings WHERE employer_id = ? AND $open_sql");
$stmt3->execute([$eid]); $active_count = (int)$stmt3->fetchColumn();

$stmt4 = db()->prepare("SELECT COUNT(*) FROM job_postings WHERE employer_id = ? AND application_status = 'closed'");
$stmt4->execute([$eid]); $expired_count = (int)$stmt4->fetchColumn();

// By judet
$stmt5 = db()->prepare("SELECT judet_name, judet_slug, COUNT(*) AS cnt FROM job_postings WHERE employer_id = ? AND judet_id IS NOT NULL GROUP BY judet_id ORDER BY cnt DESC");
$stmt5->execute([$eid]); $by_judet = $stmt5->fetchAll();
$max_judet = $by_judet ? $by_judet[0]['cnt'] : 1;

// Top category
$stmt6 = db()->prepare("SELECT employer_category, COUNT(*) AS cnt FROM job_postings WHERE employer_id = ? AND employer_category != '' GROUP BY employer_category ORDER BY cnt DESC LIMIT 1");
$stmt6->execute([$eid]); $top_cat_row = $stmt6->fetch();
$top_category = $top_cat_row ? $top_cat_row['employer_category'] : null;

// Active postings (50)
$stmt7 = db()->prepare("SELECT id, url, title, occ_canonical, judet_name, locality, published_at, expires_at, apply_deadline, job_level, job_type, categorie, inf_salary_min, inf_salary_max, sal_min, sal_max, sal_baza, sal_variant, pay_min, pay_max, pay_grad_min, pay_grad_max, pay_food_min, pay_food_max, project_hire, proj_pay_amount, proj_pay_unit, proj_pay_basis, proj_hours_month, proj_pay_quote FROM job_postings WHERE employer_id = ? AND $open_sql ORDER BY apply_deadline ASC LIMIT 50");
$stmt7->execute([$eid]); $active_postings = $stmt7->fetchAll();

// Recent expired (25)
$stmt8 = db()->prepare("SELECT id, url, title, occ_canonical, judet_name, locality, published_at, expires_at, apply_deadline, job_level, job_type, categorie, inf_salary_min, inf_salary_max, sal_min, sal_max, sal_baza, sal_variant, pay_min, pay_max, pay_grad_min, pay_grad_max, pay_food_min, pay_food_max, project_hire, proj_pay_amount, proj_pay_unit, proj_pay_basis, proj_hours_month, proj_pay_quote FROM job_postings WHERE employer_id = ? AND application_status = 'closed' ORDER BY published_at DESC LIMIT 25");
$stmt8->execute([$eid]); $expired_postings = $stmt8->fetchAll();

$page_title = $employer['name'];

require_once __DIR__ . '/../inc/employer_org.php';
$org_link = employer_org_link($eid);

// Per-angajator feeds: the three site-wide feeds accept `?employer=<slug>` and
// scope themselves to this profile. Advertise them in <head> for feed readers…
$feed_qs = '?employer=' . rawurlencode($employer['slug']);
$head_extra =
    '<link rel="alternate" type="application/rss+xml" title="' . e($employer['name'] . ' — RSS') . '" href="/posturi.rss' . e($feed_qs) . '">' . "\n  " .
    '<link rel="alternate" type="application/atom+xml" title="' . e($employer['name'] . ' — Atom') . '" href="/posturi.atom' . e($feed_qs) . '">' . "\n  " .
    '<link rel="alternate" type="application/json" title="' . e($employer['name'] . ' — JSON') . '" href="/posturi.json' . e($feed_qs) . '">';

require __DIR__ . '/../inc/header.php';
?>
<div class="w-full px-4 sm:px-6 py-6">

  <div class="mb-4 text-sm">
    <a href="/angajatori/" class="text-gov hover:underline">← Angajatori</a>
    <span class="ml-3 text-ink-muted"><a href="/pentru-angajatori/anunt/" class="text-gov underline hover:no-underline">Asistent redactare anunțuri angajare</a></span>
  </div>

  <div class="border-b border-line pb-5 mb-6">
    <h1 class="font-display text-[1.7rem] sm:text-[2rem] font-semibold italic text-ink leading-tight mb-2">
      <?= e($employer['name']) ?>
    </h1>
    <?php if ($top_category): ?>
      <div class="text-sm text-ink-muted"><?= e($top_category) ?></div>
    <?php endif; ?>
    <?php if ($org_link): ?>
      <p class="g2-text-meta mt-1" data-employer-org><?php if ($org_link['cif'] !== null): ?>CUI <?= e($org_link['cif']) ?> · <?php endif; ?><a class="g2-link-quiet" href="<?= e($org_link['url']) ?>">Fișa instituției pe org.gov2.ro →</a></p>
    <?php endif; ?>
  </div>

  <!-- Stats row -->
  <div class="grid grid-cols-3 gap-4 mb-8">
    <div class="bg-surface border border-line rounded-lg p-4 text-center">
      <div class="text-2xl font-display font-semibold text-gov"><?= $total ?></div>
      <div class="text-xs text-ink-muted font-mono mt-1 uppercase tracking-wide">Total anunțuri</div>
    </div>
    <div class="bg-surface border border-line rounded-lg p-4 text-center">
      <div class="text-2xl font-display font-semibold text-ok-ink"><?= $active_count ?></div>
      <div class="text-xs text-ink-muted font-mono mt-1 uppercase tracking-wide">Active</div>
    </div>
    <div class="bg-surface border border-line rounded-lg p-4 text-center">
      <div class="text-2xl font-display font-semibold text-ink-muted"><?= count($by_judet) ?></div>
      <div class="text-xs text-ink-muted font-mono mt-1 uppercase tracking-wide">Județe</div>
    </div>
  </div>

  <?php /* Feeds scoped to this angajator — the site-wide handlers read
     `?employer=<slug>` (build_filters()) and name themselves after the
     profile. iCal carries only postings with a submission deadline. */ ?>
  <div class="mb-8 -mt-3 flex flex-wrap items-baseline gap-x-4 gap-y-2 text-xs text-ink-muted">
    <span class="font-semibold uppercase tracking-widest">Feed</span>
    <a href="/posturi.rss<?= e($feed_qs) ?>" class="py-1 text-gov hover:underline">RSS</a>
    <a href="/posturi.atom<?= e($feed_qs) ?>" class="py-1 text-gov hover:underline">Atom</a>
    <a href="/posturi.ics<?= e($feed_qs) ?>" class="py-1 text-gov hover:underline">Calendar iCal</a>
    <a href="/posturi.json<?= e($feed_qs) ?>" class="py-1 text-gov hover:underline">JSON API</a>
  </div>

  <?php /* UX-FOLLOW-EMP: follow this employer in the browser (static/employers.js, `posturi.employers.v1`, cap 10) and ask for an
     email alert on it. The alert key is search_key() of `employer=<slug>` (ADR 0001): the same subscribe form as for a saved search.
     The toggle needs JavaScript and stays hidden without it; the alert link is a plain link. */
  $follow_key = search_key(['employer' => $employer['slug']]);
  $follow_alert_href = '/alerte/abonare/?cheie=' . rawurlencode($follow_key) . '&sort=&nume=' . rawurlencode($employer['name']); ?>
  <div class="mb-8 -mt-3" data-employer-follow-block>
    <div class="flex flex-wrap gap-2" role="group" aria-label="Angajatorul acesta">
      <span class="follow-group" data-employer-follow-wrap hidden>
        <button type="button" data-employer-follow aria-pressed="false"
                data-slug="<?= e($employer['slug']) ?>" data-name="<?= e($employer['name']) ?>" class="follow-btn">
          <svg class="pref-ico" aria-hidden="true"><use href="#i-bookmark"/></svg>
          <span data-employer-follow-label>Urmărește angajatorul</span></button>
      </span>
      <span class="follow-group">
        <a href="<?= e($follow_alert_href) ?>" data-employer-alert class="follow-btn">Alertă pe email<span class="sr-only">: <?= e($employer['name']) ?></span></a>
      </span>
    </div>
    <p data-employer-msg role="status" aria-live="polite" class="min-h-4 mt-1 text-xs text-ink-muted"></p>
    <p data-employer-limit hidden class="mt-1 max-w-xl border border-note-line bg-note px-3 py-2 text-xs leading-snug text-note-ink">
      Urmărești deja 10 angajatori. Șterge unul din <a href="/salvate/?vedere=liste" class="underline">Urmărește</a>, apoi încearcă din nou.
    </p>
  </div>

  <?php /* SALARY-DECLARATII-PAGE: the pay of the asset declarations, when the employer matches an institution. */
  $declared_inst = declared_institution_of_employer($eid);
  if ($declared_inst): $declared_slug = $declared_inst['slug']; ?>
  <div class="mb-8" data-employer-declared>
    <?php require __DIR__ . '/../partials/declared_pay.php'; ?>
    <p class="mt-3 max-w-3xl"><a href="/salarii-declarate/<?= e($declared_inst['slug']) ?>/" class="text-gov underline" data-declared-page-link>Pagina salariilor declarate la această instituție →</a></p>
  </div>
  <?php endif; ?>

  <div class="flex gap-8 items-start">
    <!-- Sidebar: by judet -->
    <?php if ($by_judet): ?>
    <aside class="w-56 shrink-0 hidden md:block">
      <h2 class="font-display text-base italic font-semibold text-ink mb-3">Distribuție județe</h2>
      <div class="space-y-2">
        <?php foreach ($by_judet as $jd): ?>
        <div>
          <div class="flex justify-between text-xs mb-0.5">
            <a href="/?judet=<?= urlencode($jd['judet_slug']) ?>&employer_id=<?= $eid ?>" class="text-gov hover:underline"><?= e($jd['judet_name']) ?></a>
            <span class="text-ink-faint font-mono"><?= $jd['cnt'] ?></span>
          </div>
          <div class="h-1.5 bg-sunken rounded-full overflow-hidden">
            <div class="h-full bg-gov rounded-full" style="width:<?= round(100 * $jd['cnt'] / $max_judet) ?>%"></div>
          </div>
        </div>
        <?php endforeach; ?>
      </div>
    </aside>
    <?php endif; ?>

    <!-- Listings -->
    <?php /* UX-SALARY-BOX: at most the width of one row of the main list (measured: 460 px at 1280, 509 px at 1920; 32rem = 512 px). */ ?>
    <div class="flex-1 min-w-0 max-w-lg">
      <?php if ($active_postings || $expired_postings): ?>
      <div data-pref-banner hidden class="mb-4 border border-info-line bg-info px-3 py-2 text-xs leading-snug text-info-ink">
        <p data-pref-banner-page hidden><span data-pref-banner-count></span> pe această pagină.
          <button type="button" data-pref-toggle-hidden aria-pressed="false"
                  class="ml-1 min-h-[2rem] px-1 font-medium underline focus:outline-none focus-visible:ring-2 focus-visible:ring-focus"><span data-pref-toggle-label>Arată</span></button></p>
        <p data-pref-banner-all hidden class="font-medium">Toate anunțurile de pe această pagină sunt ascunse în acest browser.</p>
      </div>
      <?php endif; ?>
      <?php if ($active_postings): ?>
      <section class="mb-8">
        <h2 class="font-display text-lg italic font-semibold text-ink mb-3 pb-2 border-b border-line">
          Anunțuri active (<?= count($active_postings) ?>)
        </h2>
        <?php foreach ($active_postings as $p): $dl = posting_deadline($p); $days = days_until($dl['date']); $est = $dl['source'] === 'expirare'; $dt = display_title($p); ?>
        <div class="py-3 border-b border-line last:border-0 data-[pref-hidden=true]:opacity-60"<?= pref_attrs($p, $employer['name']) ?> data-pref-hideable>
          <div class="flex items-start justify-between gap-3">
            <div class="min-w-0">
              <?php /* min-w-0: the salary line must wrap inside the row, not push the page wider. */ ?>
              <div class="leading-snug"><a href="<?= e(job_url($p)) ?>" class="font-display text-sm italic font-semibold text-ink hover:text-gov"><?= e($dt['primary']) ?></a><?= pref_controls($p) ?></div>
              <?php if ($dt['secondary']): ?>
                <div class="text-xs not-italic text-ink-faint"><?= e($dt['secondary']) ?></div>
              <?php endif; ?>
              <div class="mt-0.5 flex flex-wrap gap-x-2 text-xs text-ink-muted">
                <?php if ($place = place_label($p)): ?><span><?= e($place) ?></span><?php endif; ?>
                <?php if ($p['job_level']): ?><span>· <?= e($p['job_level']) ?></span><?php endif; ?>
                <?php if ($p['categorie']): ?><span>· <?= e($p['categorie']) ?></span><?php endif; ?>
              </div>
              <?php require __DIR__ . '/../partials/pay_line.php'; ?>
              <?= pref_flag() ?>
            </div>
            <?php if ($days !== null): ?>
            <div class="shrink-0 text-right">
              <span class="text-xs font-mono <?= $days <= 3 ? 'text-alert-ink font-semibold' : ($days <= 7 ? 'text-note-ink' : 'text-ink-muted') ?>">
                <?= $est ? '≈' : '' ?><?= $days ?>z
              </span>
              <div class="text-xs text-ink-muted font-mono"><?= fmt_date($dl['date']) ?></div>
              <?php if ($est): ?><div class="deadline-fallback max-w-[9.5rem] text-[11px] italic leading-snug text-ink-muted"><?= e(DEADLINE_FALLBACK_NOTE) ?></div><?php endif; ?>
            </div>
            <?php else: ?>
            <div class="shrink-0 text-right text-xs font-mono text-ink-muted">Termen neprecizat</div>
            <?php endif; ?>
          </div>
        </div>
        <?php endforeach; ?>
      </section>
      <?php endif; ?>

      <?php if ($expired_postings): ?>
      <section>
        <h2 class="font-display text-lg italic font-semibold text-ink mb-3 pb-2 border-b border-line text-ink-muted">
          Anunțuri recente expirate
        </h2>
        <?php foreach ($expired_postings as $p): $dt = display_title($p); ?>
        <div class="py-3 border-b border-line last:border-0 opacity-70"<?= pref_attrs($p, $employer['name']) ?> data-pref-hideable>
          <div class="leading-snug"><a href="<?= e(job_url($p)) ?>" class="font-display text-sm italic font-semibold text-ink hover:text-gov"><?= e($dt['primary']) ?></a><?= pref_controls($p) ?></div>
          <?php if ($dt['secondary']): ?>
            <div class="text-xs not-italic text-ink-faint"><?= e($dt['secondary']) ?></div>
          <?php endif; ?>
          <div class="mt-0.5 flex flex-wrap gap-x-2 text-xs text-ink-muted">
            <?php if ($place = place_label($p)): ?><span><?= e($place) ?></span><?php endif; ?>
            <?php if ($p['expires_at']): ?><span class="font-mono">· Înscrieri închise · anunț expirat <?= fmt_date($p['expires_at']) ?></span><?php endif; ?>
          </div>
          <?php require __DIR__ . '/../partials/pay_line.php'; ?>
          <?= pref_flag() ?>
        </div>
        <?php endforeach; ?>
      </section>
      <?php endif; ?>

      <?php if (!$active_postings && !$expired_postings): ?>
        <p class="text-ink-muted italic">Niciun anunț disponibil.</p>
      <?php endif; ?>
    </div>
  </div>
</div>
<?php require __DIR__ . '/../inc/footer.php'; ?>
