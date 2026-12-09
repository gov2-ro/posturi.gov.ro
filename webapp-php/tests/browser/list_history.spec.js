// LIST-HISTORY: the closed panel "Istoricul căutării" on the list, at 320, 375 and 1280 px. The server uses the fixture as live
// database and as history file (playwright.config.js, POSTURI_HISTORY_DB).
const { test, expect } = require('@playwright/test');

const shots = process.env.LH_SHOTS || '';

async function noOverflow(page, what) {
  const o = await page.evaluate(() => document.scrollingElement.scrollWidth - document.scrollingElement.clientWidth);
  expect(o, `horizontal overflow: ${what}`).toBeLessThanOrEqual(1);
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

test('the panel is closed and quiet at first, loads the history once on opening', async ({ page }) => {
  const hits = [];
  page.on('request', (r) => { if (r.url().includes('/istoric/')) hits.push(r.url()); });
  await page.goto('/?judet%5B%5D=cluj&sort=new');
  const panel = page.locator('[data-hist-panel]');
  await expect(panel).toHaveCount(1);
  expect(await panel.getAttribute('open')).toBeNull();
  await page.waitForTimeout(500);
  expect(hits, 'no request before opening').toEqual([]);
  await noOverflow(page, 'closed');
  if (shots) {
    await panel.scrollIntoViewIfNeeded();
    await page.screenshot({ path: `${shots}/closed-${page.viewportSize().width}.png` });
  }
  await panel.locator('> summary').click();
  await expect(panel.locator("[data-hist-build]")).toBeVisible();
  await expect(panel.locator('[data-hist-build]')).toHaveAttribute('href', '/alerte/nou/?judet%5B%5D=cluj');
  expect(hits.length, 'one request').toBe(1);
  expect(hits[0]).toContain('/istoric/?judet%5B%5D=cluj');
  expect(hits[0]).not.toContain('sort');
  await noOverflow(page, 'open');
  if (shots) await page.screenshot({ path: `${shots}/open-${page.viewportSize().width}.png` });
  // Close and open again: no second request.
  await panel.locator('> summary').click();
  await panel.locator('> summary').click();
  await page.waitForTimeout(300);
  expect(hits.length, 'still one request').toBe(1);
});

test('a filter change shows the panel closed again, with the new key', async ({ page }) => {
  await page.goto('/?judet%5B%5D=cluj&judet%5B%5D=bacau');
  const panel = page.locator('[data-hist-panel]');
  await panel.locator('> summary').click();
  await expect(panel.locator("[data-hist-build]")).toBeVisible();
  const key0 = await panel.getAttribute('hx-get');
  await page.locator('[data-active-chips] [data-chip-param="judet"]').first().click();
  const after = page.locator('[data-hist-panel]');
  await expect.poll(async () => await after.getAttribute('hx-get')).not.toBe(key0);
  await expect(after).toHaveCount(1);
  expect(await after.getAttribute('open')).toBeNull();
  await expect(after.locator('svg')).toHaveCount(0);
  await noOverflow(page, 'after a change');
});

test('no panel on the unfiltered list', async ({ page }) => {
  await page.goto('/posturi/');
  await expect(page.locator('[data-hist-panel]')).toHaveCount(0);
});
