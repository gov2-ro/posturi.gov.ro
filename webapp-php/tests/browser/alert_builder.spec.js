// ALERT-BUILDER browser checks: /alerte/nou/ at 320, 375 and 1280 px, and the toggle "Arată și opțiunile
// fără anunțuri" of the filter list. The server uses the fixture as live database and as history file
// (playwright.config.js, POSTURI_HISTORY_DB).
const { test, expect } = require('@playwright/test');

const isNarrow = (page) => page.viewportSize().width < 1024;

async function noOverflow(page, what) {
  const o = await page.evaluate(() => document.scrollingElement.scrollWidth - document.scrollingElement.clientWidth);
  expect(o, `horizontal overflow: ${what}`).toBeLessThanOrEqual(1);
}

/** Open a facet group unless the browser remembers it open (the list keeps that in localStorage). */
async function openGroup(page, name) {
  const d = page.locator('#facet-' + name);
  if ((await d.getAttribute('open')) === null && (await d.getAttribute('data-pg-open')) === null) {
    await d.locator('> summary').click();
  }
}

const pageErrors = new WeakMap();
test.beforeEach(async ({ page }) => {
  const errs = [];
  pageErrors.set(page, errs);
  page.on('pageerror', (e) => errs.push(e.message));
});
test.afterEach(async ({ page }) => {
  expect(pageErrors.get(page), 'uncaught page errors').toEqual([]);
});

test('the builder form fits the screen, with every group', async ({ page }) => {
  await page.goto('/alerte/nou/');
  await expect(page.locator('h1')).toHaveText('Construiește o căutare');
  await noOverflow(page, 'empty form');
  await expect(page.locator('[data-ab-form] details[data-ab-group]').first()).toBeVisible();
  // The long lists are text fields with a datalist, not thousands of boxes.
  expect(await page.locator('datalist#ab-list-occupation option').count()).toBeGreaterThan(0);
  expect(await page.locator('input[type="checkbox"]').count()).toBeLessThan(400);
  // Open the groups with the most options: they must fit too.
  for (const g of ['judet', 'cor', 'isced']) {
    await page.locator(`details[data-ab-group="${g}"] > summary`).click();
    await expect(page.locator(`details[data-ab-group="${g}"]`)).toHaveAttribute('open', '');
  }
  await noOverflow(page, 'groups open');
});

test('a submitted filter shows the count, the follow block, the history and the rows', async ({ page }) => {
  await page.goto('/alerte/nou/');
  await page.locator('details[data-ab-group="conditii"] > summary').click();
  await page.locator('input[name="has_salary"]').check();
  await expect(page).toHaveURL(/\/alerte\/nou\/\?.*has_salary=1/);   // HTMX pushes the URL
  const result = page.locator('[data-ab-result]');
  await expect(result.locator('svg[data-ab-chart="n"]')).toBeVisible();
  await expect(result.locator('svg[data-ab-chart="pay"]')).toBeVisible();
  // The exact values are in a closed <details>.
  await expect(result.locator('table[data-ab-table]')).toBeHidden();
  await result.locator('details[data-ab-values] > summary').click();
  await expect(result.locator('table[data-ab-table]')).toBeVisible();
  await expect(page.locator('[data-ab-active]')).toContainText('active');
  expect(await result.locator('tr[data-ab-month]').count()).toBe(6);   // 2026-05 to 2026-10 (the fixture clock)
  const mail = result.locator('form[data-follow-email]');
  await expect(mail).toBeVisible();
  expect(decodeURIComponent(await mail.locator('input[name="cheie"]').inputValue())).toBe('has_salary=1');
  await expect(result.locator('[data-search-toggle]')).toBeVisible();
  await expect(result.locator('a[data-feed="posturi.rss"]')).toBeVisible();
  await result.locator('details[data-follow-calendar] > summary').click();   // V4: the calendar links are in a small menu
  await expect(result.locator('a[data-gcal]')).toBeVisible();
  await expect(result.locator('a[data-webcal]')).toBeVisible();
  await noOverflow(page, 'result');
});

test('the layout: two columns at 1280 px, one column below, the summary before the filters', async ({ page }) => {
  await page.goto('/alerte/nou/?judet%5B%5D=cluj');
  const filters = await page.locator('#ab-filters').boundingBox();
  const rest = await page.locator('#ab-rest').boundingBox();
  const summary = await page.locator('#ab-summary').boundingBox();
  if (isNarrow(page)) {
    expect(summary.y, 'the summary comes before the filters').toBeLessThan(filters.y);
    expect(filters.y, 'the filters come before the result').toBeLessThan(rest.y);
    expect(Math.abs(filters.x - rest.x)).toBeLessThan(2);
    await expect(page.locator('[data-ab-jump]')).toBeVisible();
    await page.locator('[data-ab-jump]').click();
    await expect(page).toHaveURL(/#ab-rest$/);
  } else {
    expect(filters.x + filters.width, 'the filters are the left column').toBeLessThanOrEqual(rest.x);
    expect(Math.abs(filters.y - summary.y), 'both columns start at the same height').toBeLessThan(4);
    expect(filters.width).toBeGreaterThan(280);
    expect(filters.width).toBeLessThan(360);
    await expect(page.locator('[data-ab-jump]')).toBeHidden();
  }
  await noOverflow(page, 'layout');
});

test('an example fills the search, closes the list of examples, and "Exemple" opens it again', async ({ page }) => {
  await page.goto('/alerte/nou/');
  await expect(page.locator('[data-ab-empty]')).toContainText('Alege un filtru sau un exemplu');
  await expect(page.locator('form[data-follow-email]')).toHaveCount(0);   // a subscription needs a key
  // No filter: the examples are open, as one paragraph of text links with a count in brackets.
  const box = page.locator('details[data-ab-examples]');
  await expect(box).toHaveAttribute('open', '');
  const first = page.locator('a[data-ab-example]').first();
  const href = await first.getAttribute('href');
  expect(href).toMatch(/^\/alerte\/nou\/\?/);
  await page.evaluate(() => { window.__noReload = 1; });
  await first.click();
  await expect(page).toHaveURL((u) => u.pathname + u.search === href || decodeURIComponent(u.pathname + u.search) === decodeURIComponent(href));
  await expect(page.locator('[data-ab-summary] [data-chip-param]').first()).toBeVisible();
  await expect(page.locator('form[data-follow-email]')).toBeVisible();
  expect(await page.evaluate(() => window.__noReload), 'no full page load').toBe(1);
  // A filter: the list is closed; the word "Exemple" at the end of the intro opens it.
  await expect(page.locator('details[data-ab-examples]')).not.toHaveAttribute('open', '');
  await page.locator('details[data-ab-examples] > summary').click();
  await expect(page.locator('details[data-ab-examples]')).toHaveAttribute('open', '');
  await expect(page.locator('a[data-ab-example][aria-current="true"]')).toHaveCount(1);   // the example of this search is marked
  await noOverflow(page, 'example');
  // Back: the empty page again (the history is fetched, so the form agrees with the URL).
  await page.goBack();
  await expect(page.locator('[data-ab-empty]')).toBeVisible();
  await expect(page.locator('[data-ab-summary] [data-chip-param]')).toHaveCount(0);   // the chips agree with the URL
});

test('the exclusions of an example stay in the search: hidden input, chip with ×, the same key', async ({ page }) => {
  const key = 'family_not%5B%5D=s%C4%83n%C4%83tate&salary_bucket%5B%5D=net-peste-5000';
  await page.goto('/alerte/nou/?' + key);
  await expect(page.locator('input[type="hidden"][name="family_not[]"]')).toHaveCount(1);
  const chip = page.locator('[data-ab-summary] [data-chip-param="family_not"]');
  await expect(chip).toBeVisible();
  const cheie = () => page.locator('form[data-follow-email] input[name="cheie"]').inputValue().then(decodeURIComponent);
  expect(await cheie()).toBe('family_not[]=sănătate&salary_bucket[]=net-peste-5000');
  // A change of an ordinary filter keeps the exclusion (the hidden input goes with the form).
  await page.locator('details[data-ab-group="judet"] > summary').click();
  await page.locator('input[name="judet[]"][value="cluj"]').check();
  await expect.poll(cheie).toBe('family_not[]=sănătate&judet[]=cluj&salary_bucket[]=net-peste-5000');
  // The × removes it.
  await chip.click();
  await expect.poll(cheie).toBe('judet[]=cluj&salary_bucket[]=net-peste-5000');
  await expect(page.locator('input[type="hidden"][name="family_not[]"]')).toHaveCount(0);
});

test('the charts fit the screen; the pay chart has direct labels; the table is closed', async ({ page }) => {
  await page.goto('/alerte/nou/?has_salary=1');   // 38 postings in the fixture: not rare
  const n = page.locator('svg[data-ab-chart="n"]');
  const pay = page.locator('svg[data-ab-chart="pay"]');
  await expect(n).toBeVisible();
  await expect(pay).toBeVisible();
  const w = await page.evaluate(() => document.documentElement.clientWidth);
  for (const svg of [n, pay]) {
    const box = await svg.boundingBox();
    expect(box.x + box.width, 'chart inside the viewport').toBeLessThanOrEqual(w + 1);
    expect(box.height).toBeGreaterThan(60);
  }
  await expect(pay.locator('text.ab-label')).toHaveText(['maxim', 'de început']);
  await expect(page.locator('details[data-ab-values]')).not.toHaveAttribute('open', '');
  await noOverflow(page, 'charts');
});

test('a filter change updates the key of the email form and the RSS link; a chip removes its filter', async ({ page }) => {
  await page.goto('/alerte/nou/?judet%5B%5D=cluj');
  const cheie = () => page.locator('form[data-follow-email] input[name="cheie"]').inputValue().then(decodeURIComponent);
  expect(await cheie()).toBe('judet[]=cluj');
  await expect(page.locator('details[data-ab-group="judet"]')).toHaveAttribute('open', '');   // a group with a choice is open
  await page.locator('input[name="judet[]"][value="bacau"]').check();
  await expect.poll(cheie).toBe('judet[]=bacau&judet[]=cluj');
  const rss = page.locator('a[data-feed="posturi.rss"]');
  await expect.poll(async () => decodeURIComponent((await rss.getAttribute('href')) || '')).toContain('judet[0]=cluj');   // V4: the tiles are in the order of the map, not alphabetical
  expect(decodeURIComponent((await rss.getAttribute('href')) || '')).toContain('judet[1]=bacau');
  await expect(page).toHaveURL(/bacau/);
  // The chip of Cluj: the control clears and the result follows.
  await page.locator('[data-ab-summary] [data-chip-param="judet"][data-chip-value="cluj"]').click();
  await expect.poll(cheie).toBe('judet[]=bacau');
  await expect(page.locator('input[name="judet[]"][value="cluj"]')).not.toBeChecked();
  await noOverflow(page, 'chips');
});

test('a filter with no posting still builds an alert', async ({ page }) => {
  await page.goto('/alerte/nou/?regime%5B%5D=militara');
  await expect(page.locator('[data-ab-active]')).toContainText('niciun anunț activ');
  await expect(page.locator('[data-ab-rare]')).toContainText('rar: 0 anunțuri din mai 2026');
  await expect(page.locator('svg[data-ab-chart]')).toHaveCount(0);
  await expect(page.locator('form[data-follow-email]')).toBeVisible();
  await noOverflow(page, 'rare');
});

test('the toggle shows and hides the options with no posting, and remembers the choice', async ({ page }) => {
  await page.goto('/posturi/');
  const url = page.url();
  if (isNarrow(page)) await page.locator('#filter-toggle').click();
  const toggle = page.locator('input[data-empty-toggle]');
  await expect(toggle).toBeVisible();                 // the script unhid it
  await expect(toggle).not.toBeChecked();
  await openGroup(page, 'regime');
  const row = page.locator('#facet-regime .facet-row-empty:has(input[value="militara"])');
  await expect(row).toHaveCount(1);
  await expect(row).toBeHidden();
  await toggle.check();
  await expect(row).toBeVisible();
  await expect(row.locator('input[name="regime[]"]')).toBeEnabled();   // selectable: the reader may want an alert for it
  expect(await page.evaluate(() => localStorage.getItem('posturi.facets.empty'))).toBe('1');
  // No request, no URL parameter: the form did not see the change.
  await page.waitForTimeout(800);
  expect(page.url()).toBe(url);
  // The choice survives a reload.
  await page.reload();
  if (isNarrow(page)) await page.locator('#filter-toggle').click();
  await expect(page.locator('input[data-empty-toggle]')).toBeChecked();
  await openGroup(page, 'regime');
  await expect(page.locator('#facet-regime .facet-row-empty:has(input[value="militara"])')).toBeVisible();
  // A filter change swaps the list; the choice holds.
  await page.locator('#facet-regime .facet-row:not(.facet-row-empty) input').first().check();
  await expect(page).toHaveURL(/regime/);
  await expect(page.locator('input[data-empty-toggle]')).toBeChecked();
  await expect(page.locator('html')).toHaveAttribute('data-show-empty', '');
  await page.locator('input[data-empty-toggle]').uncheck();
  await expect(page.locator('html')).not.toHaveAttribute('data-show-empty', '');
  expect(await page.evaluate(() => localStorage.getItem('posturi.facets.empty'))).toBe('0');
  await noOverflow(page, 'list');
});

test('the filter list links to the builder', async ({ page }) => {
  await page.goto('/posturi/');
  if (isNarrow(page)) await page.locator('#filter-toggle').click();
  const link = page.locator('.pg-build-alert a');
  await expect(link).toHaveAttribute('href', '/alerte/nou/');
  await expect(page.locator('.pg-build-alert')).toContainText('Nu găsești o opțiune?');
});
