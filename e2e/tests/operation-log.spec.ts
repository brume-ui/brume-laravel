import { expect, test, type Page } from '@playwright/test';
import { axeViolations, login, SUPPORT, useScheme } from './support';

// 系統管理 → 操作紀錄 (/admin/auth/logs): the rows Brume writes for sign-ins and saves, read only. The tests edit an order's
// status and 倉管's password (set to the same admin1234, so nothing needs putting back), and the seeded orders are restored
// afterwards (/admin/_demo/orders/reset). Runs after `menu` and before `precompiled`.

const LOGS = '/admin/auth/logs';

/** The order statuses as the edit form labels them; the log stores the codes. */
const STATUS = { 待付款: 'pending', 已付款: 'paid', 已出貨: 'shipped', 已完成: 'completed', 已取消: 'cancelled' } as const;
type StatusLabel = keyof typeof STATUS;

async function post(page: Page, path: string): Promise<void> {
  const token = decodeURIComponent((await page.context().cookies()).find((c) => c.name === 'XSRF-TOKEN')?.value ?? '');
  const response = await page.request.post(path, {
    headers: { 'X-XSRF-TOKEN': token, Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
  });
  expect(response.status()).toBe(200);
}

test.beforeEach(async ({ page }) => {
  await login(page);
});

test.afterAll(async ({ browser }) => {
  const context = await browser.newContext({ baseURL: test.info().project.use.baseURL });
  const page = await context.newPage();
  await login(page);
  await post(page, '/admin/_demo/orders/reset');
  await context.close();
});

const rows = (page: Page) => page.locator('main tbody tr');
const openChanges = async (page: Page, row = rows(page).first()) => {
  await row.getByRole('button', { name: '查看「修改內容」', exact: true }).click();
  const dialog = page.getByRole('dialog', { name: '修改內容', exact: true });
  await expect(dialog).toBeVisible();
  return dialog;
};

/** Edits the newest order's status in its 編輯訂單 dialog; returns its id and the status codes before and after. */
async function editOrderStatus(page: Page): Promise<{ id: string; from: string; to: string }> {
  await page.goto('/admin/orders');
  const link = rows(page).first().getByRole('link', { name: /^BR-/ });
  const id = (await link.getAttribute('href'))!.match(/\/orders\/(\d+)\/edit$/)![1];
  await link.click();
  const dialog = page.getByRole('dialog', { name: '編輯訂單', exact: true });
  await expect(dialog).toBeVisible();
  const status = dialog.getByRole('combobox', { name: '狀態', exact: true });
  const current = (await status.textContent())!.trim() as StatusLabel;
  expect(Object.keys(STATUS)).toContain(current);
  const next: StatusLabel = current === '已取消' ? '已完成' : '已取消';
  await status.click();
  await page.getByRole('option', { name: next, exact: true }).click();
  await dialog.getByRole('button', { name: /^儲存/ }).click();
  await expect(dialog).toHaveCount(0);
  return { id, from: STATUS[current], to: STATUS[next] };
}

test('editing an order shows 修改 · 訂單 · its id on top, and the dialog shows the old and new status', async ({ page }) => {
  const { id, from, to } = await editOrderStatus(page);

  await page.goto('/admin');
  await page.getByRole('button', { name: '系統管理', exact: true }).click();
  await page.getByRole('link', { name: '操作紀錄', exact: true }).click();
  await expect(page).toHaveURL(new RegExp(`${LOGS}$`));
  await expect(page.getByRole('heading', { name: '操作紀錄', exact: true })).toBeVisible();

  const top = rows(page).first();
  await expect(top.getByRole('cell', { name: '修改', exact: true })).toBeVisible();
  await expect(top.getByRole('cell', { name: '訂單', exact: true })).toBeVisible();
  await expect(top.getByRole('cell', { name: id, exact: true })).toBeVisible();
  await expect(top.getByRole('cell', { name: 'orders.update', exact: true })).toBeVisible();
  await expect(top).toContainText('admin');

  const dialog = await openChanges(page);
  for (const head of ['欄位', '修改前', '修改後']) await expect(dialog.getByRole('columnheader', { name: head, exact: true })).toBeVisible();
  await expect(dialog.getByRole('row')).toHaveCount(2);
  const change = dialog.getByRole('row').filter({ has: page.getByRole('cell', { name: 'status', exact: true }) });
  await expect(change.getByRole('cell')).toHaveText(['status', from, to]);

  // A row with a resource now exists, so the 資源 filter is offered.
  await page.keyboard.press('Escape');
  await expect(dialog).toHaveCount(0);
  await page.getByRole('button', { name: '篩選', exact: true }).click();
  await page.getByRole('combobox', { name: '資源', exact: true }).click();
  await expect(page.getByRole('option', { name: '訂單', exact: true })).toBeVisible();
});

test('changing a user\'s password shows *** in the dialog', async ({ page }) => {
  await page.goto('/admin/auth/users');
  await page.getByRole('searchbox', { name: '搜尋' }).fill('warehouse');
  await page.keyboard.press('Enter');
  await page.getByRole('main').getByRole('link', { name: 'warehouse', exact: true }).click();
  const password = page.getByLabel('密碼', { exact: true });
  await expect(password).toBeVisible();
  // The same password it had: the field was filled in, so the save is logged, and 倉管 still signs in with admin1234.
  await password.fill('admin1234');
  const saved = page.waitForResponse((r) => /\/admin\/auth\/users\/\d+$/.test(new URL(r.url()).pathname) && r.request().method() === 'PUT');
  await page.getByRole('button', { name: /^儲存/ }).click();
  expect((await saved).status()).toBeLessThan(400);

  await page.goto(LOGS);
  const top = rows(page).first();
  await expect(top.getByRole('cell', { name: '管理員', exact: true })).toBeVisible();
  await expect(top.getByRole('cell', { name: 'brume.users.update', exact: true })).toBeVisible();
  const dialog = await openChanges(page);
  const change = dialog.getByRole('row').filter({ has: page.getByRole('cell', { name: 'password', exact: true }) });
  await expect(change.getByRole('cell')).toHaveText(['password', '***', '***']);
  await expect(dialog).not.toContainText('admin1234');
});

test('filtering by 事件 = 登入 shows the sign-in rows', async ({ page }) => {
  await page.goto(LOGS);
  await page.getByRole('button', { name: '篩選', exact: true }).click();
  await page.getByRole('combobox', { name: '事件', exact: true }).click();
  await page.getByRole('option', { name: '登入', exact: true }).click();
  await page.getByRole('button', { name: '套用篩選' }).click();

  await expect(page).toHaveURL(/filter%5Bevent%5D=login|filter\[event\]=login/);
  await expect(page.getByRole('group', { name: '已套用的篩選' })).toContainText('登入');
  // The sign-in of this test is the newest.
  const top = rows(page).first();
  await expect(top.getByRole('cell', { name: '登入', exact: true })).toBeVisible();
  await expect(top.getByRole('cell', { name: 'admin', exact: true })).toBeVisible();
  const events = await rows(page).evaluateAll((trs) => trs.map((tr) => tr.textContent ?? ''));
  expect(events.length).toBeGreaterThan(0);
  for (const text of events) expect(text).toContain('登入');
  for (const text of events) expect(text).not.toContain('登入失敗');
});

test('support gets 403 on the page and has no menu item', async ({ browser }) => {
  const context = await browser.newContext({ baseURL: test.info().project.use.baseURL });
  const page = await context.newPage();
  try {
    await login(page, { account: SUPPORT });
    await expect(page.getByRole('link', { name: '儀表板', exact: true })).toBeVisible();
    const system = page.getByRole('button', { name: '系統管理', exact: true });
    if ((await system.count()) > 0 && (await system.getAttribute('aria-expanded')) !== 'true') await system.click();
    await expect(page.getByRole('link', { name: '操作紀錄', exact: true })).toHaveCount(0);

    const response = await page.goto(LOGS);
    expect(response?.status()).toBe(403);
  } finally {
    await context.close();
  }
});

for (const scheme of ['light', 'dark'] as const) {
  for (const width of [1440, 390]) {
    test(`axe: the list and the 修改內容 dialog, ${scheme}, ${width}px`, async ({ page }) => {
      await useScheme(page, scheme);
      await page.setViewportSize({ width, height: 900 });
      await page.goto(LOGS);
      await expect(page.getByRole('heading', { name: '操作紀錄', exact: true })).toBeVisible();
      await expect(page.getByRole('button', { name: '查看「修改內容」', exact: true }).first()).toBeVisible();
      expect(await axeViolations(page)).toEqual([]);

      await page.getByRole('button', { name: '查看「修改內容」', exact: true }).first().click();
      await expect(page.getByRole('dialog', { name: '修改內容', exact: true })).toBeVisible();
      expect(await axeViolations(page)).toEqual([]);
    });
  }
}
