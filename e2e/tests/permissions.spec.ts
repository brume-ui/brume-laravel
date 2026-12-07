import { expect, type Page, test } from '@playwright/test';
import { axeViolations, login, SUPPORT, WAREHOUSE } from './support';

// The permission demo: PermissionSeeder's two roles (客服: orders view + refund, Grid 示範 view; 倉管: products view,
// update + ship) and the super admin. Read-only except the role matrix round-trip, which puts 客服 back.

const FORBIDDEN = '你沒有權限使用這個功能';

/** A menu link by its visible name, wherever the sidebar keeps it (groups are collapsed buttons). */
async function menuHas(page: Page, name: string): Promise<boolean> {
  return (await page.getByRole('link', { name, exact: true }).count()) > 0;
}

test.describe('客服', () => {
  test.beforeEach(async ({ page }) => {
    await login(page, { account: SUPPORT });
  });

  test('sees orders, not products; may refund, may not delete', async ({ page }) => {
    await expect(page.getByRole('link', { name: '訂單', exact: true })).toBeVisible();
    await expect(page.getByRole('link', { name: 'Grid 示範', exact: true })).toBeVisible();
    // Not merely collapsed: the whole 商品管理 group is gone, and so is the link.
    await expect(page.getByRole('button', { name: '商品管理', exact: true })).toHaveCount(0);
    expect(await menuHas(page, '商品')).toBe(false);
    await expect(page.getByRole('button', { name: '系統管理', exact: true })).toHaveCount(0);

    await page.goto('/admin/orders?filter[status]=paid');
    await expect(page.getByRole('heading', { name: '訂單', exact: true })).toBeVisible();
    const row = page.getByRole('row').filter({ has: page.getByRole('button', { name: '退款' }) }).first();
    await expect(row).toBeVisible();
    // 標記出貨 needs orders.update, which 客服 does not have.
    await expect(page.getByRole('button', { name: '標記出貨' })).toHaveCount(0);
    // Nothing to select (every batch action needs update or delete), no delete and no edit anywhere.
    await expect(page.getByRole('checkbox', { name: /^選取 BR-/ })).toHaveCount(0);
    await row.getByRole('button', { name: /的更多操作$/ }).click();
    await expect(page.getByRole('menuitem', { name: /^(刪除|編輯)/ })).toHaveCount(0);
    await page.keyboard.press('Escape');
    await expect(page.getByRole('button', { name: '新增' })).toHaveCount(0);
  });

  test('a direct visit to products is a 403 page', async ({ page }) => {
    const response = await page.goto('/admin/products');
    expect(response?.status()).toBe(403);
    await expect(page.getByText(FORBIDDEN).first()).toBeVisible();
    await expect(page.locator('[data-shell-mount]')).toBeVisible();
  });

  test('endpoints refuse with JSON 403', async ({ page }) => {
    const response = await page.request.get('/admin/products', { headers: { Accept: 'application/json', 'X-Brume-Form': '1' } });
    expect(response.status()).toBe(403);
    expect((await response.json()).message).toBe(FORBIDDEN);
  });
});

test.describe('倉管', () => {
  test.beforeEach(async ({ page }) => {
    await login(page, { account: WAREHOUSE });
  });

  test('sees products, not orders; may ship', async ({ page }) => {
    await page.getByRole('button', { name: '商品管理', exact: true }).click();
    await expect(page.getByRole('link', { name: '商品', exact: true })).toBeVisible();
    // 訂單 is a top-level link, so it cannot be hidden by a collapsed group.
    await expect(page.getByRole('link', { name: '訂單', exact: true })).toHaveCount(0);
    await expect(page.getByRole('button', { name: '系統管理', exact: true })).toHaveCount(0);

    await page.goto('/admin/products');
    await expect(page.getByRole('heading', { name: '商品', exact: true })).toBeVisible();
    await page.getByRole('checkbox', { name: /^選取 / }).first().check();
    const bar = page.getByRole('region', { name: '批次操作' });
    await expect(bar.getByRole('button', { name: '出貨' })).toBeVisible();
    await expect(bar.getByRole('button', { name: '刪除' })).toHaveCount(0);
  });

  test('a direct visit to orders is a 403 page', async ({ page }) => {
    const response = await page.goto('/admin/orders');
    expect(response?.status()).toBe(403);
    await expect(page.getByText(FORBIDDEN).first()).toBeVisible();
  });
});

test.describe('super admin', () => {
  test.beforeEach(async ({ page }) => {
    await login(page);
  });

  test('sees every page and every action', async ({ page }) => {
    await expect(page.getByRole('link', { name: '訂單', exact: true })).toBeVisible();
    await page.getByRole('button', { name: '商品管理', exact: true }).click();
    await expect(page.getByRole('link', { name: '商品', exact: true })).toBeVisible();
    await page.getByRole('button', { name: '系統管理', exact: true }).click();
    await expect(page.getByRole('link', { name: '管理員', exact: true })).toBeVisible();
    await expect(page.getByRole('link', { name: '角色', exact: true })).toBeVisible();

    await page.goto('/admin/orders?filter[status]=paid');
    await expect(page.getByRole('button', { name: '退款' }).first()).toBeVisible();
    await expect(page.getByRole('button', { name: '標記出貨' }).first()).toBeVisible();
    await page.getByRole('checkbox', { name: /^選取 BR-/ }).first().check();
    await expect(page.getByRole('region', { name: '批次操作' }).getByRole('button', { name: '刪除' })).toBeVisible();

    const response = await page.goto('/admin/products');
    expect(response?.status()).toBe(200);
  });

  test('the role matrix saves and comes back as saved', async ({ page }) => {
    // The role form is a dialog over the list: open it, change a box, save, open it again.
    const open = async () => {
      await page.goto('/admin/auth/roles');
      await expect(page.getByRole('heading', { name: '角色', exact: true })).toBeVisible();
      await page.getByRole('row').filter({ hasText: '客服' }).getByRole('link', { name: '客服', exact: true }).click();
      const orders = page.getByRole('group', { name: '訂單', exact: true });
      await expect(orders).toBeVisible();
      return orders;
    };
    const save = async () => {
      await page.getByRole('button', { name: /^儲存/ }).click();
      await expect(page.getByRole('status').filter({ hasText: /已儲存|儲存/ }).first()).toBeVisible();
    };

    let orders = await open();
    await expect(orders.getByRole('checkbox', { name: '檢視' })).toBeChecked();
    await expect(orders.getByRole('checkbox', { name: '退款' })).toBeChecked();
    await expect(orders.getByRole('checkbox', { name: '匯出' })).not.toBeChecked();

    // Whatever happens below, 客服 goes back to the seeded matrix (no export).
    try {
      await orders.getByRole('checkbox', { name: '匯出' }).check();
      await save();
      orders = await open();
      await expect(orders.getByRole('checkbox', { name: '匯出' })).toBeChecked();
    } finally {
      orders = await open();
      if (await orders.getByRole('checkbox', { name: '匯出' }).isChecked()) {
        await orders.getByRole('checkbox', { name: '匯出' }).uncheck();
        await save();
      }
    }
    orders = await open();
    await expect(orders.getByRole('checkbox', { name: '匯出' })).not.toBeChecked();
    await expect(orders.getByRole('checkbox', { name: '退款' })).toBeChecked();
  });
});

for (const width of [1440, 390]) {
  test(`axe finds nothing on 管理員, 角色 and the matrix at ${width}`, async ({ page }) => {
    await page.setViewportSize({ width, height: 900 });
    await login(page);
    const violations: unknown[] = [];

    await page.goto('/admin/auth/users');
    await page.getByRole('searchbox', { name: '搜尋' }).fill('support');
    await page.keyboard.press('Enter');
    await expect(page.getByRole('cell', { name: 'support', exact: true })).toBeVisible();
    violations.push(...(await axeViolations(page)));

    await page.goto('/admin/auth/roles');
    await expect(page.getByRole('cell', { name: '客服', exact: true })).toBeVisible();
    violations.push(...(await axeViolations(page)));

    await page.getByRole('row').filter({ hasText: '客服' }).getByRole('link', { name: '客服', exact: true }).click();
    await expect(page.getByRole('group', { name: '訂單', exact: true })).toBeVisible();
    violations.push(...(await axeViolations(page)));

    expect(violations).toEqual([]);
  });
}
