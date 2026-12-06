import { expect, test as base, type Locator, type Page, type Route } from '@playwright/test';
import { axeViolations, login, useScheme } from './support';

// 指標卡 (/admin/metrics, MetricsShowcaseController) and the home page's built-in metric cards (DashboardController)
// against the real Laravel + Inertia stack. A range switch asks the page's own URL for one card (X-Brume-Metric) and
// replaces the address (no history entry). Other specs ship, delete and add orders, so every test starts from the
// seeded orders put back by the workbench-only /admin/_demo/orders/reset route (and the 41 `LT-` Grid 示範 items by
// /admin/_demo/list-tools/reset, for the home 庫存提醒); the figures below are those of a fresh seed. Nothing may leave
// the origin and no page may raise an unhandled error. Linux baselines are generated in CI.

const test = base.extend<{ guard: { errors: string[] } }>({
  guard: [
    async ({ page, baseURL }, use) => {
      const external: string[] = [];
      const errors: string[] = [];
      const origin = new URL(baseURL ?? '').origin;
      await page.route(
        (url) => url.origin !== origin && !/^(data|blob|about):/.test(url.protocol),
        (route) => {
          external.push(route.request().url());
          return route.abort('blockedbyclient');
        },
      );
      page.on('pageerror', (error) => errors.push(error.message));
      await use({ errors });
      expect(external, 'requests left the origin').toEqual([]);
      expect(errors, 'unhandled page errors').toEqual([]);
    },
    { auto: true },
  ],
});

const METRICS = '/admin/metrics';

async function post(page: Page, path: string) {
  const token = decodeURIComponent((await page.context().cookies()).find((c) => c.name === 'XSRF-TOKEN')?.value ?? '');
  const response = await page.request.post(path, {
    headers: { 'X-XSRF-TOKEN': token, Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
  });
  expect(response.status(), path).toBe(200);
}

let seeded = false;
test.beforeEach(async ({ page }) => {
  await login(page);
  // Once per worker: nothing in this file writes.
  if (!seeded) {
    await post(page, '/admin/_demo/orders/reset');
    await post(page, '/admin/_demo/list-tools/reset');
    seeded = true;
  }
});

/** The metric card titled `title`. */
const card = (page: Page, title: string): Locator =>
  page.locator('[data-metric-card]').filter({ has: page.getByRole('heading', { name: title, exact: true }) });
const selector = (c: Locator) => c.getByRole('combobox', { name: '統計區間' });
const toast = (page: Page) => page.locator('[data-brume-toaster] [role="status"]');
/** The query parameter `name` of the current address (brackets may arrive percent-encoded). */
const param = (page: Page, name: string) => new URL(page.url()).searchParams.get(name);
const hash = (page: Page) => new URL(page.url()).hash;
/** The embedded Grid's rows (the charts carry data tables of their own). */
const gridRows = (page: Page) =>
  page.locator('table').filter({ has: page.getByRole('columnheader', { name: /訂單編號/ }) }).locator(':scope > tbody > tr');
const noPageScroll = (page: Page) => page.evaluate(() => document.documentElement.scrollWidth <= innerWidth);

async function choose(page: Page, c: Locator, label: string) {
  await selector(c).click();
  await page.getByRole('option', { name: label, exact: true }).click();
}

/** The page after its last visit finished (see list-tools.spec.ts: not `networkidle`, the CJK font loads lazily). */
async function settle(page: Page) {
  await page.waitForLoadState('load');
  await page.evaluate(() => document.fonts.ready);
  await expect(page.locator('#nprogress')).toHaveCount(0);
  await page.evaluate(() => new Promise<void>((done) => requestAnimationFrame(() => requestAnimationFrame(() => done()))));
}

async function open(page: Page, url = METRICS) {
  await page.goto(url);
  await expect(page.getByRole('heading', { name: '指標卡', level: 1 })).toBeVisible();
  await expect(card(page, '營收')).toBeVisible();
  await settle(page);
}

/** Every range switch the page sends from now on, as `<key> <path>?<query>` (query decoded). */
function switches(page: Page): string[] {
  const seen: string[] = [];
  page.on('request', (request) => {
    const key = request.headers()['x-brume-metric'];
    if (key === undefined) return;
    const url = new URL(request.url());
    seen.push(`${key} ${url.pathname}${decodeURIComponent(url.search)}`);
  });
  return seen;
}

/** Every request the page sends to the 指標卡 path from now on (switches, Grid visits, reloads). */
function pageRequests(page: Page): string[] {
  const seen: string[] = [];
  page.on('request', (request) => {
    const url = new URL(request.url());
    if (url.pathname === METRICS) seen.push(decodeURIComponent(url.search));
  });
  return seen;
}

/** Text of every metric card but `except`, by title. */
async function otherCards(page: Page, except: string): Promise<Record<string, string>> {
  const out: Record<string, string> = {};
  for (const c of await page.locator('[data-metric-card]').all()) {
    const title = (await c.getByRole('heading').first().textContent()) ?? '';
    if (title !== except && (await c.isVisible())) out[title] = (await c.textContent()) ?? '';
  }
  return out;
}

// ---------------------------------------------------------------------------------------------------
// Axe, geometry and screenshots (light 1440, dark 390): 指標卡 and the home page
// ---------------------------------------------------------------------------------------------------

const PAGES = [
  ['metrics', METRICS, '指標卡'],
  ['home', '/admin', '儀表板'],
] as const;

for (const scheme of ['light', 'dark'] as const) {
  for (const width of [1440, 390]) {
    for (const [name, path, heading] of PAGES) {
      const shot = (scheme === 'light') === (width === 1440);
      test(`${name} ${scheme} ${width}: axe, no page scroll${shot ? ', screenshot' : ''}`, async ({ page }) => {
        await useScheme(page, scheme);
        await page.setViewportSize({ width, height: 900 });
        await page.goto(path);
        await expect(page.getByRole('heading', { name: heading, level: 1, exact: true })).toBeVisible();
        await expect(page.locator('[data-metric-card] figure').first()).toBeVisible();
        await settle(page);
        expect(await noPageScroll(page), 'horizontal page scroll').toBe(true);
        expect(await axeViolations(page)).toEqual([]);
        if (shot) await expect(page).toHaveScreenshot(`metrics-${name}-${scheme}-${width}.png`, { animations: 'disabled', fullPage: true });
      });
    }
  }
}

// ---------------------------------------------------------------------------------------------------
// The cards
// ---------------------------------------------------------------------------------------------------

test('the home page draws its seven built-in cards from the seeded orders', async ({ page }) => {
  await page.goto('/admin');
  await expect(page.locator('[data-metric-card]')).toHaveCount(7);
  // October: 9 orders, 2 cancelled; the other 7 total NT$39,620 (the same figures as the former KpiRow).
  await expect(card(page, '營收')).toContainText('$39,620');
  await expect(card(page, '營收')).toContainText('10 月，統計至 10/27');
  await expect(card(page, '訂單數')).toContainText('10 月，含已取消 2 筆');
  for (const title of ['每週營收', '訂單狀態', '分類營收']) {
    await expect(card(page, title).getByRole('figure', { name: title })).toBeVisible();
  }
  // No card is ranged and none failed.
  await expect(page.getByRole('combobox', { name: '統計區間' })).toHaveCount(0);
  await expect(page.getByText('資料載入失敗')).toHaveCount(0);
});

test('指標卡 draws every kind; the failing card shows 資料載入失敗 alone and the rest of the page works', async ({ page }) => {
  await open(page);
  for (const title of ['營收', '訂單數', '新客戶', '營收走勢', '本月目標', '分類營收', '訂單進度']) {
    await expect(card(page, title)).toBeVisible();
  }
  for (const title of ['營收走勢', '本月目標', '分類營收', '訂單進度']) {
    await expect(card(page, title).locator('svg').first()).toBeVisible();
  }
  await expect(card(page, '營收')).toContainText('$47,510');
  await expect(selector(card(page, '營收'))).toHaveText('近 30 天');
  await expect(selector(card(page, '訂單數'))).toHaveText('近 7 天');
  // The class-based card (NewCustomersCard) declares its default range '7'.
  await expect(selector(card(page, '新客戶'))).toHaveText('近 7 天');
  // Static cards have no selector; the one-ring radial shows the percentage, the three-ring one a legend.
  await expect(selector(card(page, '本月目標'))).toHaveCount(0);
  await expect(card(page, '本月目標')).toContainText('%');
  for (const ring of ['已付款', '已出貨', '已完成']) await expect(card(page, '訂單進度')).toContainText(ring);

  const broken = card(page, '退款率（錯誤示範）');
  // A polite status from @brume-ui 0.1.0-alpha.40 on (an alert before): match the text, not the role.
  await expect(broken.locator('[data-metric-body] p')).toHaveText('資料載入失敗');
  await expect(selector(broken)).toHaveCount(0);
  await expect(page.getByText('資料載入失敗')).toHaveCount(1);
  // No exception text reaches the page, even with display_errors on.
  await expect(page.locator('main')).not.toContainText('退款資料來源');

  // The rest works: a switch and the Grid.
  await choose(page, card(page, '訂單數'), '近 30 天');
  await expect(card(page, '訂單數')).toContainText('10');
  await expect(gridRows(page)).toHaveCount(5);
});

test.describe('switching', () => {
  test('one request to the page URL, only that card changes, the address follows; Back leaves', async ({ page }) => {
    // Come from the home page through the menu, so Back has somewhere to go.
    await page.goto('/admin');
    await page.getByRole('navigation').first().getByRole('link', { name: '指標卡', exact: true }).click();
    await expect(page).toHaveURL(/\/admin\/metrics$/);
    await expect(card(page, '訂單數')).toBeVisible();
    await settle(page);
    const asked = switches(page);
    const toPage = pageRequests(page);
    const orders = card(page, '訂單數');
    await expect(orders.locator('[data-stat-card]')).toContainText('3');
    const others = await otherCards(page, '訂單數');
    const entries = await page.evaluate(() => history.length);

    await choose(page, orders, '近一年');
    await expect(orders.locator('[data-stat-card]')).toContainText('60');
    await expect(selector(orders)).toHaveText('近一年');
    await expect(orders).not.toHaveAttribute('aria-busy', /.*/);
    expect(asked).toEqual([`orders ${METRICS}?metric[orders]=365`]);
    expect(toPage).toEqual(['?metric[orders]=365']);
    expect(await otherCards(page, '訂單數')).toEqual(others);
    expect(param(page, 'metric[orders]')).toBe('365');
    expect(await page.evaluate(() => history.length)).toBe(entries);

    // Switching added no history entry: Back leaves the page.
    await page.goBack();
    await expect(page).toHaveURL(/\/admin$/);
    await expect(page.getByRole('heading', { name: '儀表板', level: 1 })).toBeVisible();
  });

  test('a reload keeps the switched range; switching back to the default drops the parameter', async ({ page }) => {
    await open(page);
    await choose(page, card(page, '訂單數'), '近一年');
    await expect(card(page, '訂單數').locator('[data-stat-card]')).toContainText('60');
    await page.reload();
    await expect(selector(card(page, '訂單數'))).toHaveText('近一年');
    await expect(card(page, '訂單數').locator('[data-stat-card]')).toContainText('60');
    await choose(page, card(page, '訂單數'), '近 7 天');
    await expect(card(page, '訂單數').locator('[data-stat-card]')).toContainText('3');
    await expect.poll(() => new URL(page.url()).search).toBe('');
  });

  test('the switch answers over HTTP: 404 for a card without ranges, 422 for a range not offered, the node with Vary', async ({ page }) => {
    await open(page);
    // The error card has no ranges, so a hand-made switch request for it is a 404 (the page never sends one).
    const answer = await page.request.get(`${METRICS}?metric[refund-rate]=7`, { headers: { 'X-Brume-Metric': 'refund-rate', Accept: 'application/json' } });
    expect(answer.status()).toBe(404);
    const unknown = await page.request.get(`${METRICS}?metric[revenue]=999`, { headers: { 'X-Brume-Metric': 'revenue', Accept: 'application/json' } });
    expect(unknown.status()).toBe(422);
    const ok = await page.request.get(`${METRICS}?metric[revenue]=7`, { headers: { 'X-Brume-Metric': 'revenue', Accept: 'application/json' } });
    expect(ok.status()).toBe(200);
    expect(ok.headers()['vary']).toContain('X-Brume-Metric');
    expect((await ok.json()).node).toMatchObject({ type: 'metric', key: 'revenue', range: '7', props: { value: 16420 } });
  });

  test('Review Focus 3: three quick switches (7, 30, 365) with the 30 answer last: the card and the address say 365', async ({ page }) => {
    await open(page);
    // Hold the 30 answer back until well after the 365 one.
    await page.route(
      (url) => url.pathname === METRICS,
      async (route: Route) => {
        const request = route.request();
        if (request.headers()['x-brume-metric'] === 'orders' && new URL(request.url()).searchParams.get('metric[orders]') === '30') {
          await new Promise((done) => setTimeout(done, 1500));
        }
        await route.continue().catch(() => undefined);
      },
    );
    const orders = card(page, '訂單數');
    await expect(selector(orders)).toHaveText('近 7 天');
    await choose(page, orders, '近 30 天');
    await choose(page, orders, '近一年');
    await expect(orders.locator('[data-stat-card]')).toContainText('60');
    await expect(selector(orders)).toHaveText('近一年');
    await page.waitForTimeout(2000);
    await expect(orders.locator('[data-stat-card]')).toContainText('60');
    await expect(selector(orders)).toHaveText('近一年');
    expect(param(page, 'metric[orders]')).toBe('365');
    await expect(toast(page)).toHaveCount(0);
  });

  const FAILURES: Array<[string, (route: Route) => Promise<void>, string]> = [
    ['a 500', (route) => route.fulfill({ status: 500, contentType: 'application/json', body: JSON.stringify({ message: '伺服器發生錯誤。' }) }), '操作沒有完成：伺服器發生錯誤。'],
    ['a network error', (route) => route.abort('failed'), '連不上伺服器，請檢查網路後再試一次。'],
    ['a 419 (session expired)', (route) => route.fulfill({ status: 419, contentType: 'application/json', body: JSON.stringify({ message: 'CSRF token mismatch.' }) }), '頁面已過期，請重新整理後再試一次。'],
    // A redirect the request followed to a page that is not JSON (the login page, say).
    ['a non-JSON redirect answer', (route) => route.fulfill({ status: 200, contentType: 'text/html', body: '<!doctype html><title>登入</title>' }), '操作沒有完成，請稍後再試一次。'],
  ];
  for (const [label, answer, message] of FAILURES) {
    test(`Review Focus 3: ${label} puts the range and data back, toasts, and leaves the address alone`, async ({ page }) => {
      await open(page, `${METRICS}?metric[revenue]=365`);
      const orders = card(page, '訂單數');
      const before = await orders.textContent();
      const url = page.url();
      const ours = (u: URL) => u.pathname === METRICS;
      const handler = (route: Route) => (route.request().headers()['x-brume-metric'] ? answer(route) : route.continue());
      await page.route(ours, handler);
      await choose(page, orders, '近 30 天');
      await expect(toast(page).filter({ hasText: message })).toBeVisible();
      await expect(selector(orders)).toHaveText('近 7 天');
      await expect(orders).not.toHaveAttribute('aria-busy', /.*/);
      expect(await orders.textContent()).toBe(before);
      expect(page.url()).toBe(url);
      // Still usable once the server answers again.
      await page.unroute(ours, handler);
      await choose(page, orders, '近 30 天');
      await expect(orders.locator('[data-stat-card]')).toContainText('10');
      expect(param(page, 'metric[orders]')).toBe('30');
      expect(param(page, 'metric[revenue]')).toBe('365');
    });
  }

  test('Review Focus 6: a ranged card in the second tab works once the tab is opened, switching included; the hash stays', async ({ page }) => {
    await open(page);
    await page.getByRole('tab', { name: '訂單狀態', exact: true }).click();
    await expect.poll(() => hash(page)).toBe('#breakdown=status');
    const status = card(page, '訂單狀態');
    await expect(status.getByRole('figure', { name: '訂單狀態' })).toBeVisible();
    await expect(selector(status)).toHaveText('近一年');
    await expect(status).toContainText('60');
    const asked = switches(page);
    await choose(page, status, '近 30 天');
    await expect(selector(status)).toHaveText('近 30 天');
    await expect(status.getByRole('figure', { name: '訂單狀態' })).toContainText('10');
    expect(asked).toEqual([`order-status ${METRICS}?metric[order-status]=30`]);
    expect(param(page, 'metric[order-status]')).toBe('30');
    expect(hash(page)).toBe('#breakdown=status');

    // A reload opens the same tab at the same range; the first tab's card is untouched.
    await page.reload();
    await expect(page.getByRole('tab', { name: '訂單狀態', exact: true })).toHaveAttribute('aria-selected', 'true');
    await expect(selector(card(page, '訂單狀態'))).toHaveText('近 30 天');
    await page.getByRole('tab', { name: '分類營收', exact: true }).click();
    await expect(selector(card(page, '分類營收'))).toHaveText('近一年');
  });
});

// ---------------------------------------------------------------------------------------------------
// With the embedded Grid (Review Focus 1)
// ---------------------------------------------------------------------------------------------------

test.describe('with the embedded Grid', () => {
  const RF1 = `${METRICS}?filter[status]=paid&page=2&metric[revenue]=365#breakdown=status`;

  test('Review Focus 1: paging, sorting and searching the filtered Grid keep metric[...]; a switch keeps filter, page and hash', async ({ page }) => {
    await open(page, RF1);
    await expect(selector(card(page, '營收'))).toHaveText('近一年');
    await expect(card(page, '營收')).toContainText('$274,870');
    await expect(page.getByRole('tab', { name: '訂單狀態', exact: true })).toHaveAttribute('aria-selected', 'true');
    // Nine paid orders, five per page: page 2 holds four.
    await expect(gridRows(page)).toHaveCount(4);

    // A switch keeps the Grid's filter and page and the tab hash, and does not reload the Grid.
    const toPage = pageRequests(page);
    const rows = await gridRows(page).allTextContents();
    await choose(page, card(page, '訂單數'), '近 30 天');
    await expect(card(page, '訂單數').locator('[data-stat-card]')).toContainText('10');
    expect(toPage).toHaveLength(1);
    expect(param(page, 'filter[status]')).toBe('paid');
    expect(param(page, 'page')).toBe('2');
    expect(param(page, 'metric[revenue]')).toBe('365');
    expect(param(page, 'metric[orders]')).toBe('30');
    expect(hash(page)).toBe('#breakdown=status');
    expect(await gridRows(page).allTextContents()).toEqual(rows);

    // Grid paging keeps both ranges (the page reloads its schema, so every card is recomputed at its range).
    await page.getByRole('link', { name: '第 1 頁' }).click();
    await expect.poll(() => param(page, 'page') ?? '1').toBe('1');
    await settle(page);
    await expect(gridRows(page)).toHaveCount(5);
    expect(param(page, 'metric[revenue]')).toBe('365');
    expect(param(page, 'metric[orders]')).toBe('30');
    expect(param(page, 'filter[status]')).toBe('paid');
    await expect(selector(card(page, '營收'))).toHaveText('近一年');
    await expect(selector(card(page, '訂單數'))).toHaveText('近 30 天');
    await expect(card(page, '營收')).toContainText('$274,870');

    // Sorting keeps them too.
    await page.getByRole('columnheader', { name: /金額/ }).getByRole('button').click();
    await expect.poll(() => param(page, 'sort')).not.toBeNull();
    await settle(page);
    expect(param(page, 'metric[revenue]')).toBe('365');
    expect(param(page, 'metric[orders]')).toBe('30');

    // And a search.
    await page.getByRole('searchbox').fill('BR-202610');
    await page.getByRole('searchbox').press('Enter');
    await expect.poll(() => param(page, 'q')).toBe('BR-202610');
    await settle(page);
    expect(param(page, 'metric[revenue]')).toBe('365');
    expect(param(page, 'metric[orders]')).toBe('30');
    await expect(selector(card(page, '訂單數'))).toHaveText('近 30 天');
  });

  test('Review Focus 1: the out-of-range page redirect keeps metric[...]', async ({ page }) => {
    await open(page, `${METRICS}?page=99&metric[revenue]=365`);
    await expect.poll(() => param(page, 'page')).not.toBe('99');
    expect(param(page, 'metric[revenue]')).toBe('365');
    await expect(selector(card(page, '營收'))).toHaveText('近一年');
    await expect(gridRows(page).first()).toBeVisible();
  });

  // One test per input: each is a fresh document load, so the page really reads that query.
  for (const bad of ['metric=7', 'metric[revenue][]=365', 'metric[revenue]=999', 'metric[unknown]=7', 'metric[REVENUE]=7']) {
    test(`Review Focus 2: malformed ?${bad} renders the defaults`, async ({ page }) => {
      const response = await page.goto(`${METRICS}?${bad}`);
      expect(response?.status()).toBe(200);
      await expect(selector(card(page, '營收'))).toHaveText('近 30 天');
      await expect(card(page, '營收')).toContainText('$47,510');
      await expect(selector(card(page, '訂單數'))).toHaveText('近 7 天');
    });
  }
});
