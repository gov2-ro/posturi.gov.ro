// ALERT-BUILDER-V4 browser checks: the result area in two columns at 1280 px and three at 1920 px, the sticky filter column, the
// county tiles, the compact follow block. The server uses the fixture as live database and as history file (playwright.config.js).
const { test, expect } = require('@playwright/test');

const URL = '/alerte/nou/?judet%5B%5D=cluj';

async function noOverflow(page, what) {
  const o = await page.evaluate(() => document.scrollingElement.scrollWidth - document.scrollingElement.clientWidth);
  expect(o, `horizontal overflow: ${what}`).toBeLessThanOrEqual(1);
}
const box = async (page, sel) => {
  const b = await page.locator(sel).first().boundingBox();
  return { x: b.x, y: b.y + (await page.evaluate(() => window.scrollY)), w: b.width, h: b.height };
};
const only1280 = (testInfo) => testInfo.skip(testInfo.project.name !== 'desktop-1280', 'the wide viewports run once, in the 1280 project');

const pageErrors = new WeakMap();
test.beforeEach(async ({ page }) => {
  const errs = [];
  pageErrors.set(page, errs);
  page.on('pageerror', (e) => errs.push(e.message));
});
test.afterEach(async ({ page }) => {
  expect(pageErrors.get(page), 'uncaught page errors').toEqual([]);
});

test('narrow screens keep one column in the old order', async ({ page }, testInfo) => {
  test.skip(page.viewportSize().width >= 1024, 'narrow only');
  await page.goto(URL);
  await noOverflow(page, 'narrow');
  const order = ['[data-ab-summary]', '[data-ab-follow]', '[data-ab-stats]', '[data-ab-active-list]', '[data-ab-past-list]'];
  let lastY = -1;
  for (const sel of order) {
    const b = await box(page, sel);
    expect(b.y, `${sel} is below the one before`).toBeGreaterThan(lastY);
    expect(Math.abs(b.x - (await box(page, '[data-ab-summary]')).x), `${sel} in one column`).toBeLessThanOrEqual(1);
    lastY = b.y;
  }
});

test('1280 px: two result columns', async ({ page }, testInfo) => {
  only1280(testInfo);
  await page.setViewportSize({ width: 1280, height: 900 });
  await page.goto(URL);
  await noOverflow(page, '1280');
  const [stats, active, past, follow, summary] = await Promise.all(['[data-ab-stats]', '[data-ab-active-list]', '[data-ab-past-list]', '[data-ab-follow]', '[data-ab-summary]'].map((s) => box(page, s)));
  expect(stats.x).toBeLessThan(active.x - 100);
  expect(Math.abs(active.x - past.x)).toBeLessThanOrEqual(1);
  expect(past.y).toBeGreaterThan(active.y);
  expect(Math.abs(stats.y - active.y)).toBeLessThanOrEqual(2);
  expect(follow.w).toBeGreaterThan(stats.w + active.w);   // across both columns
  expect(follow.y).toBeLessThan(stats.y);
  expect(summary.y).toBeLessThan(follow.y);
});

test('1920 px: three result columns; 2560 px: no overflow, text of the chart does not grow', async ({ page }, testInfo) => {
  only1280(testInfo);
  await page.setViewportSize({ width: 1920, height: 1000 });
  await page.goto(URL);
  await noOverflow(page, '1920');
  const [stats, active, past] = await Promise.all(['[data-ab-stats]', '[data-ab-active-list]', '[data-ab-past-list]'].map((s) => box(page, s)));
  expect(stats.x).toBeLessThan(active.x);
  expect(active.x).toBeLessThan(past.x);
  expect(Math.abs(stats.y - active.y)).toBeLessThanOrEqual(2);
  expect(Math.abs(active.y - past.y)).toBeLessThanOrEqual(2);
  await page.setViewportSize({ width: 2560, height: 1200 });
  await noOverflow(page, '2560');
  await page.goto('/alerte/nou/?has_salary=1');   // enough postings in the history for the charts
  const chart = await box(page, 'svg[data-ab-chart="n"]');
  expect(chart.w).toBeLessThanOrEqual(520);   // the charts stop growing: the text stays near its size
});

test('the filter column is sticky from 1280 px', async ({ page }, testInfo) => {
  only1280(testInfo);
  await page.setViewportSize({ width: 2560, height: 700 });
  await page.goto(URL);
  const cs = await page.locator('#ab-filters').evaluate((el) => { const c = getComputedStyle(el); return { pos: c.position, top: c.top, max: c.maxHeight, oy: c.overflowY }; });
  expect(cs).toMatchObject({ pos: 'sticky', top: '0px', oy: 'auto' });
  expect(cs.max).toBe('700px');
  await page.evaluate(() => { document.querySelector('#ab-rest').style.minHeight = '4000px'; });   // the fixture result is short: make the grid taller than the screen
  await page.evaluate(() => window.scrollTo(0, 900));
  const top = await page.locator('#ab-filters').evaluate((el) => el.getBoundingClientRect().top);
  expect(Math.abs(top)).toBeLessThanOrEqual(1);
});

test('below 1280 px the filters are not sticky', async ({ page }) => {
  test.skip(page.viewportSize().width >= 1280, 'narrow only');
  await page.goto(URL);
  expect(await page.locator('#ab-filters').evaluate((el) => getComputedStyle(el).position)).not.toBe('sticky');
});

test('county tiles: two clicks give judet[] twice in the URL and update the result', async ({ page }) => {
  await page.goto('/alerte/nou/');
  const tiles = page.locator('[data-ab-county-tiles] input[name="judet[]"]');
  expect(await tiles.count()).toBe(42);
  await page.locator('details[data-ab-group="judet"] > summary').click().catch(() => {});
  if (!(await page.locator('details[data-ab-group="judet"]').getAttribute('open') !== null)) await page.locator('details[data-ab-group="judet"] > summary').click();
  await page.locator('[data-ab-county-tiles] input[value="cluj"]').check();
  await page.locator('[data-ab-county-tiles] input[value="bacau"]').check();
  await expect(page).toHaveURL(/judet%5B%5D=cluj&judet%5B%5D=bacau|judet%5B%5D=bacau&judet%5B%5D=cluj/);
  await expect(page.locator('[data-ab-summary] [data-chip-param="judet"]')).toHaveCount(2);
  await expect(page.locator('[data-ab-county-tiles] input:checked')).toHaveCount(2);
  await noOverflow(page, 'tiles');
  // The tile is a real checkbox: Tab and Space work.
  await page.locator('[data-ab-county-tiles] input[value="ilfov"]').focus();
  await page.keyboard.press('Space');
  await expect(page.locator('[data-ab-summary] [data-chip-param="judet"]')).toHaveCount(3);
  // "Toate județele" clears them.
  await page.locator('[data-ab-clear-counties]').click();
  await expect(page.locator('[data-ab-county-tiles] input:checked')).toHaveCount(0);
  await expect(page).not.toHaveURL(/judet/);
});

test('county tiles fit the filter column at every width', async ({ page }) => {
  await page.goto('/alerte/nou/?judet%5B%5D=cluj');
  const g = await box(page, '[data-ab-county-tiles]');
  const f = await box(page, '#ab-filters');
  expect(g.x + g.w).toBeLessThanOrEqual(f.x + f.w + 1);
  await noOverflow(page, 'tiles');
});

test('the follow block is one row at 1280 px; the help opens and closes', async ({ page }, testInfo) => {
  await page.goto(URL);
  const help = page.locator('details[data-follow-help]');
  await expect(help).toBeVisible();
  expect(await help.getAttribute('open')).toBeNull();
  await expect(page.locator('#feed-limits')).toBeHidden();
  if (page.viewportSize().width >= 1280) {
    const tops = await page.locator('[data-follow-row] > *:visible').evaluateAll((els) => els.map((e) => Math.round(e.getBoundingClientRect().top)));
    expect(tops.length).toBeGreaterThanOrEqual(5);
    expect(Math.max(...tops) - Math.min(...tops), 'all items on one row').toBeLessThanOrEqual(2);
  }
  await noOverflow(page, 'follow block');
  await help.locator('> summary').click();
  await expect(page.locator('#feed-limits')).toBeVisible();
  await expect(page.locator('details[data-follow-help] form')).toHaveCount(0);
  await noOverflow(page, 'help open');
  // The calendar menu opens with the three links.
  await page.locator('details[data-follow-calendar] > summary').click();
  await expect(page.locator('#gcal-link')).toBeVisible();
  await expect(page.locator('#webcal-link')).toBeVisible();
  await noOverflow(page, 'calendar menu');
});
