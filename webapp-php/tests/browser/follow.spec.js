// ALERT-BUILDER-V3 browser checks: the masthead item "Urmărește" and its count of new postings since the last visit of the
// Flux tab (static/follow-count.js), and the promotion of the builder (/salvate/, home page, the follow block of the list).
// /flux.json is mocked: the count must not depend on the fixture's dates.
const { test, expect } = require('@playwright/test');

const SEARCHES = 'posturi.searches.v1';
const SEEN = 'posturi.flux.seen';
const CACHE = 'posturi.flux.count';
const KEY = 'judet%5B%5D=cluj';
const nav = (page) => page.locator('nav[aria-label="Navigare principală"]');
const count = (page) => nav(page).locator('[data-saved-count]');

const pageErrors = new WeakMap();
test.beforeEach(async ({ page }) => {
  const errs = [];
  pageErrors.set(page, errs);
  page.on('pageerror', (e) => errs.push(e.message));
});
test.afterEach(async ({ page }) => {
  expect(pageErrors.get(page), 'uncaught page errors').toEqual([]);
});

/** Seed the browser stores from a light page, then mock /flux.json (rows published on the given days). Returns the request log. */
async function setup(page, { searches = true, seen = null, days = [] } = {}) {
  const log = [];
  await page.route('**/flux.json*', async (route) => {
    log.push(route.request().url());
    await route.fulfill({
      contentType: 'application/json',
      body: JSON.stringify({
        today: '2026-10-03',
        rows: days.map((d, i) => ({ id: 1000 + i, published_at: d, src: [0] })),
        sources: [{ kind: 'search', ref: KEY, total: days.length, truncated: false }],
      }),
    });
  });
  await page.goto('/despre/');
  await page.evaluate(([k, key, s, withSearch]) => {
    localStorage.clear();
    if (withSearch) {
      localStorage.setItem(k, JSON.stringify({ version: 1, defaultId: null, searches: {
        [key]: { key, qs: key, sort: '', label: 'Cluj', savedAt: '2026-09-01T10:00:00.000Z', openedAt: null } } }));
    }
    if (s) localStorage.setItem('posturi.flux.seen', s);
  }, [SEARCHES, KEY, seen, searches]);
  return log;
}

test('the masthead item is „Urmărește” (with the bell), still the address /salvate/', async ({ page }) => {
  await page.goto('/posturi/');
  const link = nav(page).locator('a[href="/salvate/"]');
  await expect(link).toContainText('Urmărește');
  await expect(link).not.toContainText('Salvate');
  await expect(link.locator('svg')).toHaveCount(1);
  const o = await page.evaluate(() => document.scrollingElement.scrollWidth - document.scrollingElement.clientWidth);
  expect(o).toBeLessThanOrEqual(1);
  await page.goto('/salvate/');
  await expect(page.locator('h1')).toHaveText('Urmărește');
});

test('no saved search and no followed employer: no request and no count', async ({ page }) => {
  const log = await setup(page, { searches: false, days: ['2026-10-02'] });
  await page.goto('/posturi/');
  await expect(count(page)).toBeHidden();
  await page.waitForTimeout(400);
  expect(log, 'no /flux.json request').toEqual([]);
  // The first run stores the time: the count starts at 0 for the reader who saves a search later.
  expect(await page.evaluate((k) => localStorage.getItem(k), SEEN)).not.toBeNull();
});

test('the count is the new postings since the last visit; one request an hour; a Flux visit resets it', async ({ page }) => {
  const log = await setup(page, { seen: '2026-09-15T10:00:00.000Z', days: ['2026-10-02', '2026-09-20', '2026-09-10', '2026-09-15'] });
  await page.goto('/posturi/');
  // Strictly after the day of the last visit: 2026-10-02 and 2026-09-20 (not 09-15, the day itself, and not 09-10).
  await expect(count(page)).toHaveText('(2)');
  expect(log.length).toBe(1);
  expect(log[0]).toContain('/flux.json?s%5B%5D=');
  // Another page: the answer of the last hour is used.
  await page.goto('/statistici/');
  await expect(count(page)).toHaveText('(2)');
  expect(log.length).toBe(1);
  // The saved postings are not in the count and not in the request.
  expect(log[0]).not.toContain('id[]');
  // The Flux tab resets the count.
  await page.goto('/salvate/');
  await expect(page.locator('[data-flux-panel]')).toBeVisible();
  await expect(count(page)).toBeHidden();
  const seen = await page.evaluate((k) => localStorage.getItem(k), SEEN);
  expect(Date.parse(seen)).toBeGreaterThan(Date.parse('2026-12-01T00:00:00Z'));
  await page.goto('/posturi/');
  await expect(count(page)).toBeHidden();
});

test('a new set of keys asks again; the answer is kept with its keys', async ({ page }) => {
  const log = await setup(page, { seen: '2026-09-15T10:00:00.000Z', days: ['2026-10-02'] });
  await page.goto('/posturi/');
  await expect(count(page)).toHaveText('(1)');
  const kept = await page.evaluate((k) => JSON.parse(localStorage.getItem(k)), CACHE);
  expect(kept.sig).toContain('/flux.json?s%5B%5D=');
  expect(kept.pubs).toEqual(['2026-10-02']);
  // An old answer (more than an hour) is asked again.
  await page.evaluate(([k, v]) => localStorage.setItem(k, JSON.stringify({ ...v, at: Date.now() - 2 * 3600000 })), [CACHE, kept]);
  await page.goto('/posturi/');
  await expect(count(page)).toHaveText('(1)');
  expect(log.length).toBe(2);
});

test('/salvate/: a call to action with no saved search, one plain link with one', async ({ page }) => {
  await setup(page, { searches: false });
  await page.goto('/salvate/');
  const cta = page.locator('[data-ab-cta]');
  await expect(cta).toBeVisible();
  await expect(cta.locator('a')).toHaveText('Construiește o căutare și primește anunțurile noi');
  await expect(cta.locator('a')).toHaveAttribute('href', '/alerte/nou/');
  await expect(page.locator('[data-ab-plain]')).toBeHidden();
  await setup(page, { searches: true });
  await page.goto('/salvate/');
  await expect(page.locator('[data-ab-cta]')).toBeHidden();
  await expect(page.locator('[data-ab-plain] a')).toHaveAttribute('href', '/alerte/nou/');
});

test('the home page and the follow block of the list link to the builder', async ({ page }) => {
  await page.goto('/');
  await expect(page.locator('[data-home-build-link] a')).toContainText('Construiește-ți propria căutare și urmărește-o');
  await expect(page.locator('[data-home-build-link] a')).toHaveAttribute('href', '/alerte/nou/');
  await page.goto('/?judet%5B%5D=cluj');
  const link = page.locator('#urmareste [data-ab-history] a');
  await expect(link).toHaveAttribute('href', '/alerte/nou/?judet%5B%5D=cluj');
  await expect(link).toHaveText(/Vezi istoricul acestei căutări/);
  // The block is not in the way: it opens in the dialog, and the link follows the filters.
  await page.goto('/');
  await expect(page.locator('#urmareste [data-ab-history]')).toBeHidden();
});

test('3 newer rows show (3); a Flux visit hides the count', async ({ page }) => {
  await setup(page, { seen: '2026-09-15T10:00:00.000Z', days: ['2026-10-01', '2026-10-02', '2026-10-03'] });
  await page.goto('/posturi/');
  await expect(count(page)).toHaveText('(3)');
  await expect(count(page)).toHaveAttribute('data-new-count', '3');   // below sm the nav is behind the menu button, so no toBeVisible
  await page.goto('/salvate/');
  await expect(page.locator('[data-flux-panel]')).toBeVisible();
  await expect(count(page)).not.toHaveAttribute('data-new-count', /.*/);
  await page.goto('/posturi/');
  await expect(count(page)).not.toHaveAttribute('data-new-count', /.*/);
});
