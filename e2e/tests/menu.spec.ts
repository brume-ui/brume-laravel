import { expect, test, type Browser, type Locator, type Page } from '@playwright/test';
import { axeViolations, login, SUPPORT, useScheme, WAREHOUSE } from './support';

// 系統管理 → 選單 (/admin/auth/menu): the menu lives in the brume_menu table and the sidebar follows it. Every test edits the
// stored menu and starts, and ends, with the one imported from the workbench config (the workbench-only
// /admin/_demo/menu/reset route, the same as `php artisan brume:menu-import --force`). Runs after everything that reads the sidebar.

const MENU = '/admin/auth/menu';
const TOAST = '已更新順序';

async function resetMenu(page: Page): Promise<void> {
  const token = decodeURIComponent((await page.context().cookies()).find((c) => c.name === 'XSRF-TOKEN')?.value ?? '');
  const response = await page.request.post('/admin/_demo/menu/reset', {
    headers: { 'X-XSRF-TOKEN': token, Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
  });
  expect(response.status()).toBe(200);
}

test.beforeEach(async ({ page }) => {
  await login(page);
  await resetMenu(page);
});

test.afterEach(async ({ browser }) => {
  const context = await browser.newContext({ baseURL: test.info().project.use.baseURL });
  const page = await context.newPage();
  await login(page);
  await resetMenu(page);
  await context.close();
});

const handle = (scope: Page | Locator, name: string) => scope.getByRole('button', { name: `拖曳排序：${name}`, exact: true });
const reorderResponse = (page: Page) =>
  page.waitForResponse((r) => r.url().endsWith(`${MENU}/_brume/reorder`) && r.request().method() === 'POST');

/** Real pointer drag in small steps, so dnd-kit passes its activation distance. */
async function pointerDrag(page: Page, from: Locator, to: Locator) {
  const a = (await from.boundingBox())!;
  const b = (await to.boundingBox())!;
  const sx = a.x + a.width / 2;
  const sy = a.y + a.height / 2;
  const tx = b.x + b.width / 2;
  const ty = b.y + b.height / 2;
  await page.mouse.move(sx, sy);
  await page.waitForTimeout(100);
  await page.mouse.down();
  for (let i = 1; i <= 15; i++) {
    await page.mouse.move(sx + ((tx - sx) * i) / 15, sy + ((ty - sy) * i) / 15);
    await page.waitForTimeout(25);
  }
  await page.waitForTimeout(150);
  await page.mouse.up();
}

type Node = { level: number; name: string };
async function tree(page: Page): Promise<Node[]> {
  return page.locator('main li[aria-level]').evaluateAll((els) =>
    els.map((el) => ({ level: Number(el.getAttribute('aria-level')), name: el.querySelector('a')?.textContent ?? '' })),
  );
}
const parentOf = (nodes: Node[], name: string): string | null => {
  const index = nodes.findIndex((n) => n.name === name);
  for (let i = index - 1; i >= 0; i--) if (nodes[i].level < nodes[index].level) return nodes[i].name;
  return null;
};

/** The sidebar of the current page. */
const sidebar = (page: Page): Locator => page.getByRole('navigation').filter({ has: page.getByRole('link', { name: '儀表板', exact: true }) }).first();
/** A group button opened (they start collapsed), then its links. */
async function expandGroup(page: Page, name: string): Promise<void> {
  const button = page.getByRole('button', { name, exact: true });
  if ((await button.getAttribute('aria-expanded')) !== 'true') await button.click();
}
const link = (page: Page, name: string): Locator => page.getByRole('link', { name, exact: true });

/** What another user sees on the home page, in a context of their own. */
async function linkVisibleFor(browser: Browser, account: { username: string; password: string }, name: string): Promise<boolean> {
  const context = await browser.newContext({ baseURL: test.info().project.use.baseURL });
  const page = await context.newPage();
  try {
    await login(page, { account });
    await page.reload();
    return (await link(page, name).count()) > 0;
  } finally {
    await context.close();
  }
}

async function openRow(page: Page, title: string): Promise<void> {
  await page.getByRole('main').getByRole('link', { name: title, exact: true }).click();
}
async function save(page: Page): Promise<void> {
  await page.getByRole('button', { name: /^儲存/ }).click();
}

test('the tree lists the imported menu with 選單 under 系統管理', async ({ page }) => {
  await page.goto(MENU);
  await expect(page.getByRole('heading', { name: '選單', exact: true })).toBeVisible();
  await expect(handle(page, '指標卡')).toBeVisible();
  const nodes = await tree(page);
  expect(parentOf(nodes, '選單')).toBe('系統管理');
  expect(parentOf(nodes, '商品')).toBe('商品管理');
  expect(nodes.find((n) => n.name === '指標卡')!.level).toBe(1);
  // Pages only used from a dialog are not offered to a new 頁面 item.
  await page.getByRole('main').getByRole('button', { name: /^新增/ }).or(page.getByRole('main').getByRole('link', { name: /^新增/ })).first().click();
  await page.getByRole('combobox', { name: '頁面', exact: true }).click();
  await expect(page.getByRole('option', { name: '訂單', exact: true })).toBeVisible();
  await expect(page.getByRole('option', { name: /驗證碼示範|分類名稱|庫存調整|分類項目/ })).toHaveCount(0);
});

test('dragging 指標卡 into 商品管理 moves it in the sidebar after a reload', async ({ page }) => {
  await page.goto(MENU);
  await expect(handle(page, '指標卡')).toBeVisible();
  expect(parentOf(await tree(page), '指標卡')).toBeNull();

  const saved = reorderResponse(page);
  await pointerDrag(page, handle(page, '指標卡'), handle(page, '商品'));
  expect((await saved).status()).toBe(200);
  await expect(page.getByText(TOAST)).toBeVisible();
  expect(parentOf(await tree(page), '指標卡')).toBe('商品管理');

  await page.goto('/admin');
  await expect(link(page, '儀表板')).toBeVisible();
  await expect(link(page, '指標卡')).toHaveCount(0);
  await expandGroup(page, '商品管理');
  await expect(link(page, '指標卡')).toBeVisible();
  await link(page, '指標卡').click();
  await expect(page).toHaveURL(/\/admin\/metrics$/);
});

test('renaming an item changes the sidebar and the breadcrumb', async ({ page }) => {
  await page.goto(MENU);
  await openRow(page, '訂單摘要');
  const name = page.getByRole('textbox', { name: '名稱', exact: true });
  await expect(name).toHaveValue('訂單摘要');
  await name.fill('訂單彙總');
  await save(page);

  await page.goto('/admin/order-summary');
  await expandGroup(page, '自訂頁面');
  await expect(link(page, '訂單彙總')).toBeVisible();
  await expect(link(page, '訂單摘要')).toHaveCount(0);
  await expect(page.getByRole('navigation', { name: /breadcrumb|麵包屑/i }).getByText('訂單彙總')).toBeVisible();
});

test('disabling an item takes it out of the sidebar; enabling brings it back', async ({ page }) => {
  await page.goto(MENU);
  await expect(handle(page, '滿額贈')).toBeVisible();
  await page.getByRole('button', { name: '滿額贈 的更多操作', exact: true }).click();
  await page.getByRole('menuitem', { name: '停用', exact: true }).click();
  await page.getByRole('alertdialog').getByRole('button', { name: '停用', exact: true }).click();
  await expect(page.getByText('已停用「滿額贈」')).toBeVisible();
  await expect(page.getByRole('row').or(page.locator('main li[aria-level]')).filter({ hasText: '滿額贈' }).getByText('已停用')).toBeVisible();

  await page.goto('/admin');
  await expect(link(page, '儀表板')).toBeVisible();
  await expect(link(page, '滿額贈')).toHaveCount(0);

  await page.goto(MENU);
  await page.getByRole('button', { name: '滿額贈 的更多操作', exact: true }).click();
  await page.getByRole('menuitem', { name: '啟用', exact: true }).click();
  await page.getByRole('alertdialog').getByRole('button', { name: '啟用', exact: true }).click();
  await expect(page.getByText('已啟用「滿額贈」')).toBeVisible();
  await page.goto('/admin');
  await expect(link(page, '滿額贈')).toBeVisible();
});

test('a link that needs orders.refund is seen by 客服 and not by 倉管', async ({ page, browser }) => {
  await page.goto(MENU);
  await page.getByRole('main').getByRole('button', { name: /^新增/ }).or(page.getByRole('main').getByRole('link', { name: /^新增/ })).first().click();
  await page.getByRole('radio', { name: '連結', exact: true }).check();
  await page.getByRole('textbox', { name: '名稱', exact: true }).fill('退款作業說明');
  await page.getByRole('textbox', { name: '網址', exact: true }).fill('https://example.com/refund-guide');
  await page.getByRole('combobox', { name: '需要的權限', exact: true }).click();
  await page.getByRole('option', { name: '訂單 · 退款', exact: true }).click();
  await save(page);
  await expect(page.getByRole('main').getByRole('link', { name: '退款作業說明', exact: true })).toBeVisible();

  await page.goto('/admin');
  await expect(link(page, '退款作業說明')).toBeVisible();
  expect(await linkVisibleFor(browser, SUPPORT, '退款作業說明')).toBe(true);
  expect(await linkVisibleFor(browser, WAREHOUSE, '退款作業說明')).toBe(false);
});

test('a javascript: url is refused with a field error', async ({ page }) => {
  await page.goto(`${MENU}/create`);
  await page.getByRole('radio', { name: '連結', exact: true }).check();
  await page.getByRole('textbox', { name: '名稱', exact: true }).fill('不安全的連結');
  const url = page.getByRole('textbox', { name: '網址', exact: true });
  await url.fill('javascript:alert(1)');
  await save(page);
  await expect(page.getByText('網址只能以 http://、https:// 或單一個 / 開頭。').first()).toBeVisible();
  await expect(url).toHaveAttribute('aria-invalid', 'true');

  await page.goto(MENU);
  await expect(page.getByRole('main').getByRole('link', { name: '不安全的連結', exact: true })).toHaveCount(0);
});

for (const scheme of ['light', 'dark'] as const) {
  for (const width of [1440, 390]) {
    test(`axe: the editor and its form, ${scheme}, ${width}px`, async ({ page }) => {
      await useScheme(page, scheme);
      await page.setViewportSize({ width, height: 900 });
      await page.goto(MENU);
      await expect(page.getByRole('heading', { name: '選單', exact: true })).toBeVisible();
      await expect(handle(page, '指標卡')).toBeVisible();
      expect(await axeViolations(page)).toEqual([]);

      await page.goto(`${MENU}/create`);
      await expect(page.getByRole('radio', { name: '連結', exact: true })).toBeVisible();
      await page.getByRole('radio', { name: '連結', exact: true }).check();
      await expect(page.getByRole('textbox', { name: '網址', exact: true })).toBeVisible();
      expect(await axeViolations(page)).toEqual([]);
    });
  }
}
