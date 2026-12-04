import { expect, test as base, type Locator, type Page } from '@playwright/test';
import { axeViolations, login, useScheme } from './support';

// 自訂頁面: Widgets 總覽 (/admin/widgets), 分類管理 (/admin/category-board), 訂單摘要 (/admin/order-summary)
// and the home Page (/admin, an Alert while a showcase item is sold out, then the KpiRow/ChartCard
// components). Nothing leaves the origin (every other origin is recorded and aborted) and no page may raise an
// unhandled error. Seeded data is read only; the tests that write own what they write: the home Alert test puts
// Grid 示範 item 50's stock back, the category test creates one `E2E 頁面分類` row and deletes it. Linux baselines
// are generated in CI.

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

test.beforeEach(async ({ page }) => {
  await login(page);
});

const FRAGMENT = { 'x-brume-fragment': '1' };
const rel = (page: Page) => page.url().replace(/^https?:\/\/[^/]+/, '');
const noPageScroll = (page: Page) => page.evaluate(() => document.documentElement.scrollWidth <= innerWidth);
const csrfHeaders = async (page: Page) => {
  const cookies = await page.context().cookies();
  const token = decodeURIComponent(cookies.find((c) => c.name === 'XSRF-TOKEN')?.value ?? '');
  return { 'X-XSRF-TOKEN': token, Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' };
};
const png = Buffer.from(
  'iVBORw0KGgoAAAANSUhEUgAAABAAAAAQCAIAAACQkWg2AAAACXBIWXMAAA7EAAAOxAGVKw4bAAAAGUlEQVQokWPkK5nAQApgIkn1qIZRDUNKAwB4twEycPdKNAAAAABJRU5ErkJggg==',
  'base64',
);

/** Esc until the dialog is gone: the close button's tooltip may take the first Esc. */
async function closeDialog(page: Page, dialog: Locator) {
  for (let i = 0; i < 3; i++) {
    await page.keyboard.press('Escape');
    try {
      await expect(dialog).toHaveCount(0, { timeout: 1500 });
      return;
    } catch {
      // The Esc went to the close button's tooltip; press again.
    }
  }
  await expect(dialog).toHaveCount(0);
}
/** The page after its last visit finished: network idle, Inertia's progress bar gone and two frames painted. */
async function settle(page: Page) {
  await page.waitForLoadState('networkidle');
  await expect(page.locator('#nprogress')).toHaveCount(0);
  await page.evaluate(() => new Promise<void>((done) => requestAnimationFrame(() => requestAnimationFrame(() => done()))));
}
/** Every running animation of `locator` has finished (an opening menu or dialog ignores input before that). */
const animationsDone = (locator: Locator) => locator.evaluate((el) => Promise.all(el.getAnimations({ subtree: true }).map((a) => a.finished.catch(() => undefined))));

/** Whether `locator` is the focused element, retrying (a tab list moves focus on a timer). */
const focused = (locator: Locator) => expect(locator).toBeFocused();

// ---------------------------------------------------------------------------------------------------
// Axe, geometry and screenshots. Pages are captured first, before the tests below add records.
// ---------------------------------------------------------------------------------------------------

const PAGES = [
  ['home', '/admin', '儀表板', false],
  ['widgets', '/admin/widgets', 'Widgets 總覽', true],
  ['category-board', '/admin/category-board', '分類管理', true],
  ['order-summary', '/admin/order-summary', '訂單摘要', true],
] as const;

for (const scheme of ['light', 'dark'] as const) {
  for (const width of [1440, 390]) {
    for (const [name, path, heading, shot] of PAGES) {
      test(`page ${name} ${scheme} ${width}: axe, no horizontal scroll${shot ? ', screenshot' : ''}`, async ({ page }) => {
        await useScheme(page, scheme);
        await page.setViewportSize({ width, height: 900 });
        await page.goto(path);
        await expect(page.getByRole('heading', { name: heading, level: 1, exact: true })).toBeVisible();
        await page.evaluate(() => document.fonts.ready);
        expect(await noPageScroll(page), 'horizontal page scroll').toBe(true);
        expect(await axeViolations(page)).toEqual([]);
        // The full page is compared in the two corners of the matrix (wide light, narrow dark).
        if (shot && (scheme === 'light') === (width === 1440)) {
          await expect(page).toHaveScreenshot(`page-${name}-${scheme}-${width}.png`, { animations: 'disabled', fullPage: true });
        }
      });
    }
  }
}

test('自訂頁面 menu group lists the three demos and each link opens its page', async ({ page }) => {
  await page.goto('/admin');
  const nav = page.getByRole('navigation').first();
  const group = nav.getByRole('button', { name: '自訂頁面', exact: true });
  if ((await group.getAttribute('aria-expanded')) === 'false') await group.click();
  await expect(group).toHaveAttribute('aria-expanded', 'true');
  for (const [label, path, heading] of [
    ['Widgets 總覽', '/admin/widgets', 'Widgets 總覽'],
    ['分類管理', '/admin/category-board', '分類管理'],
    ['訂單摘要', '/admin/order-summary', '訂單摘要'],
  ] as const) {
    const link = nav.getByRole('link', { name: label, exact: true });
    await expect(link).toBeVisible();
    await link.click();
    await expect(page).toHaveURL(new RegExp(`${path}$`));
    await expect(page.getByRole('heading', { name: heading, level: 1, exact: true })).toBeVisible();
  }
});

// ---------------------------------------------------------------------------------------------------
// Home: the Alert is conditional
// ---------------------------------------------------------------------------------------------------

async function showcaseValues(page: Page, id: number): Promise<Record<string, unknown>> {
  const response = await page.request.get(`/admin/grid-showcase/${id}/edit`, { headers: { 'X-Brume-Form': '1', Accept: 'application/json' } });
  expect(response.status()).toBe(200);
  return (await response.json()).page.values;
}
async function putStock(page: Page, id: number, stock: number) {
  const values = { ...(await showcaseValues(page, id)), stock };
  const response = await page.request.put(`/admin/grid-showcase/${id}`, { headers: await csrfHeaders(page), data: { values } });
  expect(response.status(), await response.text()).toBe(200);
}
/** The number of sold-out items the home Alert reports, or 0 when there is no Alert. */
async function soldOut(page: Page): Promise<number> {
  await page.goto('/admin');
  await expect(page.locator('[data-kpi-row] [data-stat-card]')).toHaveCount(4);
  const alert = page.getByRole('alert').filter({ hasText: '庫存提醒' });
  if ((await alert.count()) === 0) return 0;
  return Number((await alert.innerText()).match(/有 (\d+) 項商品庫存為 0/)?.[1]);
}

test('the home Alert appears only while a showcase item has no stock, and its count follows the data', async ({ page }) => {
  // Items 47-60 are read by no other spec; take the first one that has stock.
  let ID = 47;
  let original = 0;
  for (; ID <= 60; ID++) {
    original = Number((await showcaseValues(page, ID)).stock);
    if (original > 0) break;
  }
  expect(original, `a showcase item between 47 and 60 has stock`).toBeGreaterThan(0);
  const before = await soldOut(page);
  try {
    await putStock(page, ID, 0);
    expect(await soldOut(page)).toBe(before + 1);
    await expect(page.getByRole('alert').filter({ hasText: '庫存提醒' })).toContainText('Grid 示範');
  } finally {
    await putStock(page, ID, original);
  }
  expect(await soldOut(page)).toBe(before);
  // The charts and stat cards are the same component nodes as before the page became a Page.
  await expect(page.locator('[data-chart-card]')).toHaveCount(3);
});

// ---------------------------------------------------------------------------------------------------
// Widgets 總覽
// ---------------------------------------------------------------------------------------------------

test.describe('Widgets 總覽', () => {
  test.beforeEach(async ({ page }) => {
    await page.goto('/admin/widgets');
    await expect(page.getByRole('heading', { name: 'Widgets 總覽', level: 1 })).toBeVisible();
  });

  test('text is text: markup and a script in a widget string never run or become elements', async ({ page }) => {
    await expect(page.getByText('<script>window.__xss = 1</script>', { exact: false })).toBeVisible();
    await expect(page.locator('main img[src="x"]')).toHaveCount(0);
    expect(await page.evaluate(() => (window as unknown as { __xss?: number }).__xss ?? null)).toBeNull();
    // Only the Html widget carries markup, sanitised: its strong element is there, nothing executable.
    await expect(page.locator('main strong', { hasText: 'Html' })).toBeVisible();
    expect(await page.locator('main').evaluate((el) => el.querySelectorAll('script, iframe, object, embed').length)).toBe(0);
    // Every link a widget draws is an http(s) URL or a root-relative path.
    const hrefs = await page.locator('main a[href]').evaluateAll((els) => els.map((a) => a.getAttribute('href') ?? ''));
    for (const href of hrefs) expect(href).toMatch(/^(https?:\/\/|\/(?!\/))/);
  });

  test('every alert tone and the dismissible one render; dismissing removes only that alert', async ({ page }) => {
    const alerts = page.getByRole('alert');
    await expect(alerts.filter({ hasText: '這是一則一般提示。' })).toBeVisible();
    await expect(alerts.filter({ hasText: '付款失敗，請改用其他方式。' })).toHaveAttribute('data-tone', 'danger');
    const dismissible = alerts.filter({ hasText: '這則提示可以關閉。' });
    await dismissible.getByRole('button').click();
    await expect(dismissible).toHaveCount(0);
    await expect(alerts.filter({ hasText: '這是一則一般提示。' })).toBeVisible();
  });

  test('a collapsible card folds with aria-expanded; a collapsed 500-row table costs nothing until opened', async ({ page }) => {
    const toggle = page.getByRole('button', { name: /^可收合的卡片/ });
    await expect(toggle).toHaveAttribute('aria-expanded', 'true');
    await expect(page.getByText('點標題列的按鈕可以收合這張卡片。')).toBeVisible();
    await toggle.click();
    await expect(toggle).toHaveAttribute('aria-expanded', 'false');
    await expect(page.getByText('點標題列的按鈕可以收合這張卡片。')).toBeHidden();

    const long = page.getByRole('button', { name: /^收合的長表格/ });
    await expect(long).toHaveAttribute('aria-expanded', 'false');
    await expect(page.getByRole('cell', { name: 'ROW-500', exact: true })).toBeHidden();
    await long.click();
    await expect(long).toHaveAttribute('aria-expanded', 'true');
    await expect(page.getByRole('cell', { name: 'ROW-500', exact: true })).toBeAttached();
    expect(await page.getByRole('cell', { name: /^ROW-\d{3}$/ }).count()).toBe(500);
    // Wide tables scroll inside their own box, never the page.
    await page.setViewportSize({ width: 390, height: 900 });
    expect(await noPageScroll(page)).toBe(true);
  });

  test('the dropdown opens with the keyboard, moves with the arrows, skips nothing silently and closes with Esc', async ({ page }) => {
    const trigger = page.getByRole('button', { name: '更多', exact: true });
    await trigger.focus();
    await page.keyboard.press('Enter');
    const menu = page.getByRole('menu');
    await expect(menu).toBeVisible();
    const items = menu.getByRole('menuitem');
    await expect(items).toHaveCount(4);
    await expect(items.nth(0)).toBeFocused();
    await page.keyboard.press('ArrowDown');
    await expect(items.nth(1)).toBeFocused();
    await expect(menu.getByRole('menuitem', { name: '說明文件（另開）' })).toBeVisible();
    await expect(menu.getByRole('menuitem', { name: '停用的項目' })).toHaveAttribute('aria-disabled', 'true');
    await page.keyboard.press('Escape');
    await expect(menu).toHaveCount(0);
    await expect(trigger).toBeFocused();
    // An outside click closes it as well.
    await trigger.click();
    await expect(menu).toBeVisible();
    await expect(menu).toHaveAttribute('data-state', 'open');
    await animationsDone(menu); // the menu ignores a click that lands while it is still opening
    await page.mouse.click(1000, 20);
    await expect(menu).toHaveCount(0);
    // A link item goes where it says; a disabled one does nothing.
    await trigger.click();
    await menu.getByRole('menuitem', { name: '停用的項目' }).click({ force: true });
    await expect(menu).toBeVisible();
    await menu.getByRole('menuitem', { name: 'Grid 示範' }).click();
    await expect(page).toHaveURL(/\/admin\/grid-showcase$/);
  });

  test('a tooltip opens on keyboard focus, stays while focused and Esc hides it', async ({ page }) => {
    // Keyboard focus (Tab), not a script focus(): the tooltip follows focus-visible.
    const button = page.getByRole('main').getByRole('link', { name: '訂單', exact: true });
    await page.getByRole('main').getByRole('link', { name: /另開的連結/ }).focus();
    await page.keyboard.press('Shift+Tab');
    await expect(button).toBeFocused();
    const tip = page.getByRole('tooltip');
    await expect(tip).toHaveText('前往訂單列表');
    await animationsDone(tip);
    await expect(tip).toBeVisible();
    await page.keyboard.press('Escape');
    await expect(tip).toHaveCount(0);
  });

  test('a static modal traps focus, closes with Esc and returns focus to its trigger; opening it sends no request', async ({ page }) => {
    const requests: string[] = [];
    page.on('request', (r) => requests.push(new URL(r.url()).pathname));
    const trigger = page.getByRole('button', { name: '靜態 Modal', exact: true });
    await trigger.focus();
    await page.keyboard.press('Enter');
    const dialog = page.getByRole('dialog', { name: '靜態內容', exact: true });
    await expect(dialog).toBeVisible();
    await expect(dialog.getByText('隨頁面一起送出')).toBeVisible();
    for (let i = 0; i < 4; i++) {
      await page.keyboard.press('Tab');
      expect(await dialog.evaluate((el) => el.contains(document.activeElement))).toBe(true);
    }
    expect(requests.filter((path) => path.startsWith('/admin'))).toEqual([]);
    await closeDialog(page, dialog);
    await expect(trigger).toBeFocused();
  });

  test('tabs: arrow keys move focus and selection, the hash follows, no request is sent and no history entry is added', async ({ page }) => {
    const requests: string[] = [];
    page.on('request', (r) => requests.push(new URL(r.url()).pathname));
    const entries = await page.evaluate(() => history.length);
    const tabs = page.getByRole('tab');
    const first = tabs.filter({ hasText: '表格' });
    const second = tabs.filter({ hasText: '文字' });
    await first.focus();
    await page.keyboard.press('ArrowRight');
    await focused(second); // the arrows move focus; Enter or Space selects
    await expect(first).toHaveAttribute('aria-selected', 'true');
    await page.keyboard.press('Enter');
    await expect(second).toHaveAttribute('aria-selected', 'true');
    await expect(page.getByText('第二個分頁。')).toBeVisible();
    expect(page.url()).toContain('#gallery=text');
    await page.keyboard.press('ArrowLeft');
    await focused(first);
    await page.keyboard.press('Space');
    await expect(first).toHaveAttribute('aria-selected', 'true');
    expect(await page.evaluate(() => history.length)).toBe(entries);
    expect(requests.filter((path) => path.startsWith('/admin'))).toEqual([]);
    // The badge and the link tab.
    await expect(tabs.filter({ hasText: '待處理' })).toContainText('3');
    await expect(page.getByRole('link', { name: '訂單摘要', exact: true }).first()).toHaveAttribute('href', '/admin/order-summary');
    // A reload keeps the selected tab.
    await second.click();
    await page.reload();
    await expect(second).toHaveAttribute('aria-selected', 'true');
  });

  test('Review Focus 2: two forms with a field `name` keep their errors and typed values apart', async ({ page }) => {
    await page.evaluate(() => ((window as unknown as { __marker?: number }).__marker = 1));
    const url = rel(page);
    const one = page.locator('section').filter({ has: page.getByLabel('分類名稱') });
    const two = page.locator('section').filter({ has: page.getByLabel('選單名稱') });
    await expect(one).toHaveCount(1);
    await expect(two).toHaveCount(1);

    await two.getByLabel('選單名稱').fill('暫存的選單名稱');
    await one.getByLabel('分類名稱').fill('服飾'); // already a category: refused by the server
    const posts: string[] = [];
    page.on('request', (r) => r.method() === 'POST' && posts.push(new URL(r.url()).pathname));
    const response = page.waitForResponse((r) => new URL(r.url()).pathname === '/admin/category-entries' && r.request().method() === 'POST');
    await one.getByRole('button', { name: '儲存', exact: true }).click();
    expect((await response).status()).toBe(422);

    await expect(one.getByRole('alert').or(one.locator('[id$="-error"], [data-field-error]')).first()).toBeVisible();
    await expect(two.getByRole('alert')).toHaveCount(0);
    await expect(two.getByLabel('選單名稱')).toHaveValue('暫存的選單名稱');
    await expect(one.getByLabel('分類名稱')).toHaveValue('服飾');
    expect(rel(page)).toBe(url);
    expect(await page.evaluate(() => (window as unknown as { __marker?: number }).__marker)).toBe(1);
    expect(posts).toEqual(['/admin/category-entries']);
  });

  test('saving an embedded form that declares no after() reloads in place: the tab hash and the page stay', async ({ page }) => {
    await page.goto('/admin/widgets#gallery=text');
    const textTab = page.getByRole('tab', { name: '文字', exact: true });
    await expect(textTab).toHaveAttribute('aria-selected', 'true');
    const NAME = `E2E 頁面分類 ${Date.now().toString(36)}`;
    const one = page.locator('section').filter({ has: page.getByLabel('分類名稱') });
    await one.getByLabel('分類名稱').fill(NAME);
    const saved = page.waitForResponse((r) => r.request().method() === 'POST' && new URL(r.url()).pathname === '/admin/category-entries');
    await one.getByRole('button', { name: '儲存', exact: true }).click();
    const response = await saved;
    expect(response.status(), await response.text()).toBe(200);
    const id = (await response.json()).id as number;
    try {
      await expect(one.getByLabel('分類名稱')).toHaveValue('');
      await expect(one.getByLabel('分類名稱')).toBeEnabled();
      await settle(page);
      expect(rel(page)).toBe('/admin/widgets#gallery=text');
      await expect(textTab).toHaveAttribute('aria-selected', 'true');
    } finally {
      const removed = await page.request.post('/admin/category-entries/_brume/actions/delete', { headers: await csrfHeaders(page), data: { target: 'row', ids: [id] } });
      expect(removed.status()).toBe(200);
    }
  });

  test('saving an embedded form that declares after() follows it: the page goes to the menu list', async ({ page }) => {
    await page.goto('/admin/widgets#gallery=text');
    const NAME = `E2E 頁面選單 ${Date.now().toString(36)}`;
    const two = page.locator('section').filter({ has: page.getByLabel('選單名稱') });
    await two.getByLabel('選單名稱').fill(NAME);
    const saved = page.waitForResponse((r) => r.request().method() === 'POST' && new URL(r.url()).pathname === '/admin/nav-menus');
    await two.getByRole('button', { name: '儲存', exact: true }).click();
    const response = await saved;
    expect(response.status(), await response.text()).toBe(200);
    const id = (await response.json()).id as number;
    try {
      await expect(page).toHaveURL(/\/admin\/nav-menus$/);
    } finally {
      const removed = await page.request.post('/admin/nav-menus/_brume/actions/delete', { headers: await csrfHeaders(page), data: { target: 'row', ids: [id] } });
      expect(removed.status()).toBe(200);
    }
  });

  test.describe('Review Focus 4: lazy content that fails', () => {
    for (const [label, status, hint] of [
      ['伺服器錯誤', 500, '示範用的伺服器錯誤'],
      ['找不到', 404, ''],
      ['內容無效', 200, '無法載入這個內容'],
    ] as const) {
      test(`${label} (${status}): a visible error with a retry button, the dialog still closes, reopening refetches`, async ({ page }) => {
        const asked: number[] = [];
        page.on('response', (r) => new URL(r.url()).pathname.startsWith('/admin/fragments/fail/') && asked.push(r.status()));
        const trigger = page.getByRole('button', { name: label, exact: true });
        await trigger.click();
        const dialog = page.getByRole('dialog', { name: label, exact: true });
        const alert = dialog.getByRole('alert');
        await expect(alert).toBeVisible();
        if (hint) await expect(alert).toContainText(hint);
        await expect(dialog.getByRole('button', { name: '重試', exact: true })).toBeVisible();
        expect(asked).toEqual([status]);

        await dialog.getByRole('button', { name: '重試', exact: true }).click();
        await expect.poll(() => asked.length).toBe(2);
        await expect(alert).toBeVisible();

        await closeDialog(page, dialog);
        await expect(trigger).toBeFocused();
        await trigger.click();
        await expect.poll(() => asked.length).toBe(3);
        await expect(page.getByRole('dialog', { name: label, exact: true }).getByRole('alert')).toBeVisible();
    });
    }

    test('a failure that recovers: retry fetches again and shows the content', async ({ page }) => {
      let calls = 0;
      await page.route('**/admin/fragments/gallery-details', (route) => {
        calls += 1;
        return calls === 1 ? route.fulfill({ status: 500, contentType: 'application/json', body: JSON.stringify({ message: '暫時失敗' }) }) : route.continue();
      });
      await page.getByRole('button', { name: '延遲載入', exact: true }).click();
      const dialog = page.getByRole('dialog', { name: '延遲載入的內容', exact: true });
      await expect(dialog.getByRole('alert')).toContainText('暫時失敗');
      await dialog.getByRole('button', { name: '重試', exact: true }).click();
      await expect(dialog.getByText('這段內容是打開對話框時才向伺服器要的。')).toBeVisible();
      await expect(dialog.getByRole('button', { name: '重試', exact: true })).toHaveCount(0);
      // Every opening asks again.
      await closeDialog(page, dialog);
      await page.getByRole('button', { name: '延遲載入', exact: true }).click();
      await expect(page.getByRole('dialog', { name: '延遲載入的內容', exact: true }).getByText('這段內容是打開對話框時才向伺服器要的。')).toBeVisible();
      expect(calls).toBe(3);
    });

    test('a request that never answers leaves the dialog closable and reopening asks again', async ({ page }) => {
      let calls = 0;
      await page.route('**/admin/fragments/gallery-details', () => {
        calls += 1; // never fulfilled
      });
      const trigger = page.getByRole('button', { name: '延遲載入', exact: true });
      await trigger.click();
      const dialog = page.getByRole('dialog', { name: '延遲載入的內容', exact: true });
      await expect(dialog).toBeVisible();
      await expect.poll(() => calls).toBe(1);
      await closeDialog(page, dialog);
      await trigger.click();
      await expect.poll(() => calls).toBe(2);
    });

    // The renderer gives up on a fragment after 30 s (REQUEST_TIMEOUT_MS, not configurable from createBrumeApp).
    // The page's own timers run on Playwright's fake clock, so the 30 s pass in an instant.
    test('a request that never answers ends in a visible error with a retry button; retry asks again and succeeds', async ({ page }) => {
      await page.clock.install();
      await page.goto('/admin/widgets');
      await expect(page.getByRole('heading', { name: 'Widgets 總覽', level: 1 })).toBeVisible();
      let calls = 0;
      await page.route('**/admin/fragments/gallery-details', (route) => {
        calls += 1;
        return calls === 1 ? undefined : route.continue(); // the first request is never answered
      });
      await page.getByRole('button', { name: '延遲載入', exact: true }).click();
      const dialog = page.getByRole('dialog', { name: '延遲載入的內容', exact: true });
      await expect.poll(() => calls).toBe(1);
      await expect(dialog.getByRole('alert')).toHaveCount(0);
      await page.clock.fastForward(31_000);
      await expect(dialog.getByRole('alert')).toBeVisible();
      await expect(dialog.getByRole('button', { name: '重試', exact: true })).toBeVisible();
      await dialog.getByRole('button', { name: '重試', exact: true }).click();
      await expect(dialog.getByText('這段內容是打開對話框時才向伺服器要的。')).toBeVisible();
      await expect(dialog.getByRole('button', { name: '重試', exact: true })).toHaveCount(0);
      expect(calls).toBe(2);
    });

    test('a DialogTable whose route answers 500 shows the error and retry; the dialog closes', async ({ page }) => {
      await page.route('**/admin/fragments/order-history**', (route) => route.fulfill({ status: 500, contentType: 'application/json', body: JSON.stringify({ message: '表格暫時無法使用' }) }));
      await page.getByRole('button', { name: '分頁表格', exact: true }).click();
      const dialog = page.getByRole('dialog', { name: '最近的訂單', exact: true });
      await expect(dialog.getByRole('alert')).toContainText('表格暫時無法使用');
      await expect(dialog.getByRole('button', { name: '重試', exact: true })).toBeVisible();
      await closeDialog(page, dialog);
    });
  });

  test('a fragment route answers 404 to a browser or a script without the fragment header, and 200 with it', async ({ page }) => {
    for (const path of ['/admin/fragments/gallery-details', '/admin/fragments/order-history', '/admin/fragments/order-notes']) {
      expect((await page.request.get(path, { headers: { Accept: 'application/json' } })).status()).toBe(404);
      expect((await page.request.get(path, { headers: { ...FRAGMENT, Accept: 'application/json' } })).status()).toBe(200);
    }
    expect((await page.request.get('/admin/fragments/order-history?page=abc', { headers: FRAGMENT })).status()).toBe(200);
  });

  test('390 px: the tools, tabs and tables fit, wide content scrolls inside its box', async ({ page }) => {
    await page.setViewportSize({ width: 390, height: 900 });
    await page.goto('/admin/widgets');
    await expect(page.getByRole('heading', { name: 'Widgets 總覽', level: 1 })).toBeVisible();
    expect(await noPageScroll(page)).toBe(true);
    await page.getByRole('button', { name: '靜態 Modal', exact: true }).click();
    await expect(page.getByRole('dialog', { name: '靜態內容', exact: true })).toBeVisible();
    expect(await noPageScroll(page)).toBe(true);
  });
});

// ---------------------------------------------------------------------------------------------------
// 訂單摘要
// ---------------------------------------------------------------------------------------------------

test.describe('訂單摘要', () => {
  const heading = (page: Page) => page.getByRole('heading', { name: '訂單摘要', level: 1 });
  const selected = (page: Page) => page.getByRole('tab', { selected: true });
  const SORT = (page: Page) => page.getByRole('columnheader', { name: /金額/ }).getByRole('button');

  test('Review Focus 1: a Grid in the second tab keeps its tab, filter and page through every visit and a reload', async ({ page }) => {
    await page.goto('/admin/order-summary?q=BR&page=2#summary=recent');
    await expect(heading(page)).toBeVisible();
    await expect(selected(page)).toHaveText('最近訂單');
    // Tabs already visited stay mounted, so look at the Grid's own panel.
    const rows = page.locator('[role="tabpanel"]').filter({ has: page.getByRole('searchbox') }).locator('tbody tr');
    await expect(rows).toHaveCount(5);
    await expect(rows.first()).toContainText('BR-');
    const secondPage = await rows.first().textContent();

    // Another page: the query changes, the hash stays.
    await page.getByRole('link', { name: '第 3 頁' }).click();
    await expect(page).toHaveURL(/page=3/);
    await settle(page);
    expect(page.url()).toContain('#summary=recent');
    await expect(selected(page)).toHaveText('最近訂單');
    await expect(rows.first()).not.toHaveText(secondPage!);

    // Filter again: the page number resets, the tab stays.
    const search = page.getByRole('searchbox', { name: '搜尋' });
    await search.fill('BR-202610');
    await search.press('Enter');
    await expect(page).toHaveURL(/q=BR-202610/);
    await settle(page);
    expect(page.url()).toContain('#summary=recent');
    await expect(selected(page)).toHaveText('最近訂單');

    // Reload: the same tab and the same filtered page.
    const url = rel(page);
    const first = (await rows.first().textContent())!;
    await page.reload();
    expect(rel(page)).toBe(url);
    await expect(selected(page)).toHaveText('最近訂單');
    await expect(rows.first()).toHaveText(first);

    // Switching tabs only replaces the hash: the query, the history and the network stay as they were.
    const requests: string[] = [];
    page.on('request', (r) => requests.push(new URL(r.url()).pathname));
    const entries = await page.evaluate(() => history.length);
    const query = new URL(page.url()).search;
    await page.getByRole('tab', { name: '狀態統計', exact: true }).click();
    await expect(selected(page)).toHaveText('狀態統計');
    expect(new URL(page.url()).search).toBe(query);
    expect(page.url()).toContain('#summary=status');
    expect(await page.evaluate(() => history.length)).toBe(entries);
    expect(requests.filter((path) => path.startsWith('/admin'))).toEqual([]);
    await page.getByRole('tab', { name: '最近訂單', exact: true }).click();
    await expect(rows.first()).toHaveText(first);
  });

  test('Review Focus 1: sorting and paging keep the hash', async ({ page }) => {
    await page.goto('/admin/order-summary#summary=recent');
    await expect(selected(page)).toHaveText('最近訂單');
    await SORT(page).click();
    await expect(page).toHaveURL(/sort=amount/);
    await settle(page);
    expect(page.url()).toContain('#summary=recent');
    await expect(selected(page)).toHaveText('最近訂單');
    await page.getByRole('link', { name: '第 2 頁' }).click();
    await expect(page).toHaveURL(/page=2/);
    await settle(page);
    expect(page.url()).toContain('#summary=recent');
    await page.reload();
    await expect(selected(page)).toHaveText('最近訂單');
    await expect(page.locator('tbody tr')).toHaveCount(5);
  });

  test('Review Focus 1: sorting a searched list keeps the hash', async ({ page }) => {
    await page.goto('/admin/order-summary?q=BR#summary=recent');
    await expect(selected(page)).toHaveText('最近訂單');
    await SORT(page).click();
    await expect(page).toHaveURL(/sort=amount/);
    await settle(page);
    expect(page.url()).toContain('#summary=recent');
    await expect(selected(page)).toHaveText('最近訂單');
  });

  test('a search with a space, then a sort, keeps the hash', async ({ page }) => {
    await page.goto('/admin/order-summary#summary=recent');
    await expect(selected(page)).toHaveText('最近訂單');
    const search = page.getByRole('searchbox', { name: '搜尋' });
    await search.fill('BR 2026');
    await search.press('Enter');
    await expect(page).toHaveURL(/[?&]q=BR(\+|%20)2026/);
    await settle(page);
    expect(page.url()).toContain('#summary=recent');
    await SORT(page).click();
    await expect(page).toHaveURL(/sort=amount/);
    await settle(page);
    expect(page.url()).toContain('#summary=recent');
    expect(page.url()).toMatch(/[?&]q=BR(\+|%20)2026/);
    await expect(selected(page)).toHaveText('最近訂單');
  });

  test('the status filter keeps the hash and the tab, and filters the rows', async ({ page }) => {
    await page.goto('/admin/order-summary#summary=recent');
    await expect(selected(page)).toHaveText('最近訂單');
    const rows = page.locator('[role="tabpanel"]').filter({ has: page.getByRole('searchbox') }).locator('tbody tr');
    await expect(rows).toHaveCount(5);
    const before = await rows.allTextContents();
    await page.getByRole('button', { name: '篩選', exact: true }).click();
    await page.getByRole('combobox', { name: '狀態' }).click();
    await page.getByRole('option', { name: '已付款' }).click();
    await page.getByRole('button', { name: '套用篩選' }).click();
    await expect(page).toHaveURL(/filter(%5B|\[)status(%5D|\])=paid/);
    await settle(page);
    expect(page.url()).toContain('#summary=recent');
    await expect(selected(page)).toHaveText('最近訂單');
    await expect(page.getByRole('group', { name: '已套用的篩選' })).toContainText('已付款');
    // The status column is not shown, so compare with the server: the same query answers the paid rows only.
    const paid = await (await page.request.get('/admin/order-summary?filter[status]=paid')).text();
    const shown = await rows.allTextContents();
    expect(shown).not.toEqual(before);
    for (const text of shown) expect(paid).toContain(text.slice(0, 15));
    await page.reload();
    await expect(selected(page)).toHaveText('最近訂單');
    expect(await rows.allTextContents()).toEqual(shown);
  });

  test('the tabs: table, card, Markdown, code and a link tab; arrow keys wait for focus', async ({ page }) => {
    await page.goto('/admin/order-summary');
    await expect(heading(page)).toBeVisible();
    const tab = (name: string) => page.getByRole('tab', { name, exact: false }).filter({ hasText: name });
    await expect(selected(page)).toHaveText('狀態統計');
    await expect(page.getByRole('table').first()).toContainText('待付款');
    await expect(page.getByRole('table').first().getByRole('columnheader', { name: '筆數' })).toBeVisible();

    await tab('狀態統計').focus();
    for (const [next, content] of [
      ['最近訂單', page.getByRole('searchbox', { name: '搜尋' })],
      ['重點', page.getByText('筆訂單等待付款或出貨')],
      ['說明', page.getByText('怎麼看這頁')],
      ['查詢', page.getByText('group by status')],
    ] as const) {
      await page.keyboard.press('ArrowRight');
      await focused(tab(next));
      await page.keyboard.press('Enter');
      await expect(tab(next)).toHaveAttribute('aria-selected', 'true');
      await expect(content.first()).toBeVisible();
    }
    await expect(page.getByText('select status', { exact: false })).toBeVisible();
    // The card tab carries the pending count as a badge and a tooltip.
    await expect(tab('重點')).toContainText(/\d+/);
    // The link tab is a link to the order list.
    const link = page.getByRole('link', { name: '訂單列表', exact: true }).filter({ has: page.locator('xpath=self::*') }).first();
    await expect(page.getByRole('tab', { name: '訂單列表' }).or(link).first()).toBeVisible();
    await page.getByRole('tab', { name: '訂單列表' }).or(link).first().click();
    await expect(page).toHaveURL(/\/admin\/orders$/);
  });

  test('the DialogTable pages through the order history: ?page=N with the fragment header, previous and next', async ({ page }) => {
    await page.goto('/admin/order-summary');
    const asked: { page: string | null; header: string | undefined }[] = [];
    page.on('request', (r) => {
      const url = new URL(r.url());
      if (url.pathname === '/admin/fragments/order-history') asked.push({ page: url.searchParams.get('page'), header: r.headers()['x-brume-fragment'] });
    });
    await page.getByRole('button', { name: '訂單紀錄', exact: true }).click();
    const dialog = page.getByRole('dialog', { name: '訂單紀錄', exact: true });
    const rows = dialog.getByRole('row');
    await expect(dialog.getByRole('columnheader', { name: '訂單編號' })).toBeVisible();
    await expect(rows).toHaveCount(6); // header + five
    const firstRow = (await rows.nth(1).textContent())!;
    await expect(dialog.getByText('第 1 頁')).toBeVisible();
    await expect(dialog.getByRole('button', { name: '上一頁' })).toBeDisabled();

    await dialog.getByRole('button', { name: '下一頁' }).click();
    await expect(dialog.getByText('第 2 頁')).toBeVisible();
    await expect(rows.nth(1)).not.toHaveText(firstRow);
    await dialog.getByRole('button', { name: '上一頁' }).click();
    await expect(dialog.getByText('第 1 頁')).toBeVisible();
    await expect(rows.nth(1)).toHaveText(firstRow);
    expect(asked.map((a) => a.page)).toEqual(['1', '2', '1']);
    expect(asked.every((a) => a.header === '1')).toBe(true);
    // The dialog's pager does not touch the page URL.
    expect(rel(page)).toBe('/admin/order-summary');
  });

  test('the lazy 統計說明 modal asks every time it opens', async ({ page }) => {
    await page.goto('/admin/order-summary');
    let calls = 0;
    page.on('request', (r) => new URL(r.url()).pathname === '/admin/fragments/order-notes' && (calls += 1));
    const trigger = page.getByRole('button', { name: '統計說明', exact: true });
    for (const n of [1, 2]) {
      await trigger.click();
      const dialog = page.getByRole('dialog', { name: '統計說明', exact: true });
      await expect(dialog.getByText('金額不含運費')).toBeVisible();
      await expect.poll(() => calls).toBe(n);
      await closeDialog(page, dialog);
    }
  });

  test('the DialogForm opens the order form of its own route, with the form header, and cancels cleanly', async ({ page }) => {
    await page.goto('/admin/order-summary');
    const forms: string[] = [];
    page.on('request', (r) => r.headers()['x-brume-form'] === '1' && forms.push(new URL(r.url()).pathname));
    await page.getByRole('button', { name: '新增訂單', exact: true }).click();
    const dialog = page.getByRole('dialog', { name: '新增訂單', exact: true });
    await expect(dialog).toBeVisible();
    await expect(dialog.getByLabel('客戶')).toBeVisible();
    expect(forms).toEqual(['/admin/orders/create']);
    await dialog.getByRole('button', { name: '取消', exact: true }).click();
    await expect(dialog).toHaveCount(0);
    expect(rel(page)).toBe('/admin/order-summary');
  });

  test('390 px: the toolbar, tabs and the Grid fit without page scroll', async ({ page }) => {
    await page.setViewportSize({ width: 390, height: 900 });
    await page.goto('/admin/order-summary#summary=recent');
    await expect(heading(page)).toBeVisible();
    await expect(selected(page)).toHaveText('最近訂單');
    expect(await noPageScroll(page)).toBe(true);
  });
});

// ---------------------------------------------------------------------------------------------------
// 分類管理
// ---------------------------------------------------------------------------------------------------

test.describe('分類管理', () => {
  const NAME = `E2E 頁面分類 ${Date.now().toString(36)}`;

  test('Review Focus 7: the embedded form uploads, loads options, edits rich text, searches the map and saves through its own resource; the list gains the row', async ({ page }) => {
    await page.goto('/admin/category-board');
    await expect(page.getByRole('heading', { name: '分類管理', level: 1 })).toBeVisible();
    const tree = page.getByRole('treegrid').or(page.locator('main')).first();
    await expect(tree.getByText('家居', { exact: true }).first()).toBeVisible();

    const calls: { method: string; path: string; status?: number }[] = [];
    page.on('response', (r) => {
      const path = new URL(r.url()).pathname;
      if (path.startsWith('/admin/category-') || path.endsWith('/_brume/geocode')) {
        calls.push({ method: r.request().method(), path, status: r.status() });
      }
    });

    await page.getByLabel('分類名稱').fill(NAME);
    // Remote options: the select asks the form's own resource, not the page.
    await page.getByRole('combobox', { name: '上層分類' }).click();
    const option = page.getByRole('option', { name: '家居', exact: true });
    await expect(option).toBeVisible();
    await option.click();
    // Upload: the file goes to the form's own upload endpoint.
    const upload = page.waitForResponse((r) => r.request().method() === 'POST' && new URL(r.url()).pathname.endsWith('/_brume/upload'));
    await page.getByRole('group', { name: '封面圖', exact: true }).locator('input[type="file"]').setInputFiles({ name: 'cover.png', mimeType: 'image/png', buffer: png });
    expect((await upload).status()).toBe(200);

    // Rich text: typed text, and a pasted image that uploads to the form's own endpoint and lands as a stored URL.
    const root = page.locator('.br-rich-text').filter({ has: page.locator('iframe[title="分類說明"]') });
    await expect(root.locator('iframe.jodit-wysiwyg_iframe')).toHaveCount(1, { timeout: 15_000 });
    const handle = await root.locator('iframe.jodit-wysiwyg_iframe').elementHandle();
    const frame = (await handle?.contentFrame())!;
    await frame.locator('body').click();
    await page.keyboard.type('頁面內的說明文字');
    const editorUpload = page.waitForResponse((r) => r.request().method() === 'POST' && new URL(r.url()).pathname.endsWith('/_brume/upload'));
    await frame.evaluate((bytes) => {
      const dt = new DataTransfer();
      dt.setData('text/plain', 'plain');
      dt.items.add(new File([new Uint8Array(bytes)], 'inline.png', { type: 'image/png' }));
      (document.activeElement ?? document.body).dispatchEvent(new ClipboardEvent('paste', { clipboardData: dt, bubbles: true, cancelable: true }));
    }, [...png]);
    expect((await editorUpload).status()).toBe(200);
    await expect(frame.locator('img')).toHaveCount(1);
    const src = (await frame.locator('img').getAttribute('src'))!;
    expect(src).toMatch(/^\/uploads\/brume\/brume\.category-entries\/editor\/[0-9a-f-]{36}\.png$/);
    expect((await page.request.get(src)).status()).toBe(200);

    // Map: the search asks Brume's geocode route (the fake geocoder), a result sets the point.
    const place = page.getByRole('group', { name: '代表位置', exact: true });
    await expect(place.getByRole('region', { name: '地圖：代表位置' }).locator('.leaflet-tile-loaded').first()).toBeAttached();
    await place.getByRole('combobox', { name: '搜尋地點' }).fill('西門');
    await place.getByRole('combobox', { name: '搜尋地點' }).press('Enter');
    await place.getByRole('option', { name: /西門町/ }).click();
    await expect(place.getByRole('textbox', { name: '緯度', exact: true })).toHaveValue('25.0421');
    await expect(place.getByRole('textbox', { name: '經度', exact: true })).toHaveValue('121.5081');

    const saved = page.waitForResponse((r) => r.request().method() === 'POST' && new URL(r.url()).pathname === '/admin/category-entries');
    await page.getByRole('button', { name: '儲存', exact: true }).click();
    const response = await saved;
    expect(response.status(), await response.text()).toBe(200);
    const id = (await response.json()).id as number;
    try {
      // The page reloaded with the new category in its tree.
      await expect(page.getByText(NAME, { exact: true })).toBeVisible();
      await expect(page).toHaveURL(/\/admin\/category-board$/);

      const forPage = calls.filter((c) => c.path.startsWith('/admin/category-board/_brume') && c.method !== 'GET');
      expect(forPage, 'nothing of the form went to the host page').toEqual([]);
      expect(calls.some((c) => c.path === '/admin/category-entries/_brume/form-options' && c.status === 200)).toBe(true);
      expect(calls.filter((c) => c.path === '/admin/category-entries/_brume/upload' && c.status === 200)).toHaveLength(2);
      expect(calls.some((c) => c.path === '/admin/_brume/geocode' && c.status === 200)).toBe(true);
      // The saved row carries the cover, the sanitised rich text with the stored image, and the map point.
      const values = (await (await page.request.get(`/admin/category-entries/${id}/edit`, { headers: { 'X-Brume-Form': '1', Accept: 'application/json' } })).json()).page.values;
      expect(values.notes).toContain('頁面內的說明文字');
      expect(values.notes).toContain(`src="${src}"`);
      expect(values.cover).toBeTruthy();
      expect(JSON.stringify(values.place)).toMatch(/25\.0421/);
      expect(JSON.stringify(values.place)).toMatch(/121\.5081/);
      expect(calls.some((c) => c.path === '/admin/category-entries' && c.method === 'POST' && c.status === 200)).toBe(true);
      expect(calls.filter((c) => c.status !== undefined && c.status >= 400)).toEqual([]);
      // Review Focus 5: the tree's own endpoint answers on the page route (a move the new root category already has).
      const move = await page.request.post('/admin/category-board/_brume/reorder', { headers: await csrfHeaders(page), data: { id, parent: null } });
      expect(move.status(), await move.text()).toBe(200);
    } finally {
      const removed = await page.request.post('/admin/category-entries/_brume/actions/delete', {
        headers: await csrfHeaders(page),
        data: { target: 'row', ids: [id] },
      });
      expect(removed.status()).toBe(200);
    }
    await page.reload();
    await expect(page.getByText(NAME, { exact: true })).toHaveCount(0);
  });

  test('an invalid save shows the error in the form and leaves the page and the typed value alone', async ({ page }) => {
    await page.goto('/admin/category-board');
    await page.evaluate(() => ((window as unknown as { __marker?: number }).__marker = 1));
    await page.getByLabel('分類名稱').fill('服飾');
    const saved = page.waitForResponse((r) => r.request().method() === 'POST' && new URL(r.url()).pathname === '/admin/category-entries');
    await page.getByRole('button', { name: '儲存', exact: true }).click();
    expect((await saved).status()).toBe(422);
    await expect(page.getByLabel('分類名稱')).toHaveValue('服飾');
    expect(await page.evaluate(() => (window as unknown as { __marker?: number }).__marker)).toBe(1);
    expect(rel(page)).toBe('/admin/category-board');
  });

  test('an unknown _brume endpoint on the page route is a 404 (Review Focus 5)', async ({ page }) => {
    await page.goto('/admin/category-board');
    const headers = await csrfHeaders(page);
    expect((await page.request.get('/admin/category-board/_brume/nothing', { headers })).status()).toBe(404);
  });

  test('390 px: the tree and the form stack and nothing scrolls sideways', async ({ page }) => {
    await page.setViewportSize({ width: 390, height: 900 });
    await page.goto('/admin/category-board');
    await expect(page.getByLabel('分類名稱')).toBeVisible();
    expect(await noPageScroll(page)).toBe(true);
    const form = await page.getByLabel('分類名稱').boundingBox();
    const tree = await page.getByText('家居', { exact: true }).first().boundingBox();
    expect(form!.y).toBeGreaterThan(tree!.y);
  });
});
