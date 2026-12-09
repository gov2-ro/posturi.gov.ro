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
  await expect(page.locator('h1')).toHaveText('Construiește o alertă');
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

test('a submitted filter shows the count, the history and the subscribe button', async ({ page }) => {
  await page.goto('/alerte/nou/');
  await page.locator('details[data-ab-group="judet"] > summary').click();
  await page.locator('input[name="judet[]"][value="cluj"]').check();
  await page.getByRole('button', { name: 'Arată istoricul' }).click();
  await expect(page).toHaveURL(/\/alerte\/nou\/\?.*judet(%5B%5D|\[\])=cluj/);
  const result = page.locator('[data-ab-result]');
  await expect(result).toBeVisible();
  await expect(result.locator('[data-ab-active]')).toContainText('active');
  await expect(result.locator('table[data-ab-table]')).toBeVisible();
  expect(await result.locator('tr[data-ab-month]').count()).toBe(6);   // 2026-05 to 2026-10 (the fixture clock)
  const link = result.locator('a[data-ab-subscribe-link]');
  await expect(link).toHaveText('Primește alerte pe email');
  expect(decodeURIComponent((await link.getAttribute('href')) || '')).toBe('/alerte/abonare/?cheie=judet%5B%5D=cluj');
  await noOverflow(page, 'result');
  // The button opens the subscribe form for that key.
  await link.click();
  await expect(page).toHaveURL(/\/alerte\/abonare\//);
  await expect(page.locator('h1')).toHaveText('Alertă pe email');
  await expect(page.locator('input[name="email"]')).toBeVisible();
});

test('a filter with no posting still builds an alert', async ({ page }) => {
  await page.goto('/alerte/nou/?regime%5B%5D=militara');
  await expect(page.locator('[data-ab-active]')).toContainText('niciun anunț activ');
  await expect(page.locator('[data-ab-rare]')).toContainText('rar: 0 anunțuri din mai 2026');
  await expect(page.locator('svg[data-ab-chart]')).toHaveCount(0);
  await expect(page.locator('a[data-ab-subscribe-link]')).toBeVisible();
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
