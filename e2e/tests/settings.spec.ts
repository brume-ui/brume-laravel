import { expect, test, type Page } from '@playwright/test';
import { axeViolations, login, SUPPORT, useScheme } from './support';

// 系統管理 → 設定 (/admin/auth/settings): the built-in 後台 section (name, logo, accent, menu position) and the workbench's 商店
// section. Every test starts from nothing stored, so every value comes from config, and the demo roles as seeded
// (/admin/_demo/settings/reset); the same reset runs afterwards. Runs after `step-form`, before `precompiled`.

const SETTINGS = '/admin/auth/settings';
const NAME = '霧港後台';
const ACCENT = '#7c3aed';

/** A 48×48 solid png. */
const png = Buffer.from(
  'iVBORw0KGgoAAAANSUhEUgAAADAAAAAwCAIAAADYYG7QAAAAOklEQVR42u3OQQ0AAAgEoEtgWoMY2RbOBxsBSPW8EiEhISEhISEhISEhISEhISEhISEhISEhISGhOwtli6KITlQt1wAAAABJRU5ErkJggg==',
  'base64',
);

async function headers(page: Page): Promise<Record<string, string>> {
  const token = decodeURIComponent((await page.context().cookies()).find((c) => c.name === 'XSRF-TOKEN')?.value ?? '');
  return { 'X-XSRF-TOKEN': token, Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' };
}

async function reset(page: Page): Promise<void> {
  const response = await page.request.post('/admin/_demo/settings/reset', { headers: await headers(page) });
  expect(response.status()).toBe(200);
}

test.beforeEach(async ({ page }) => {
  await login(page);
  await reset(page);
});

test.afterAll(async ({ browser }) => {
  const context = await browser.newContext({ baseURL: test.info().project.use.baseURL });
  const page = await context.newPage();
  await login(page);
  await reset(page);
  await context.close();
});

const textbox = (page: Page, name: string) => page.getByRole('main').getByRole('textbox', { name, exact: true });
const sidebar = (page: Page) => page.getByRole('complementary');

async function openSettings(page: Page): Promise<void> {
  await page.goto(SETTINGS);
  await expect(page.getByRole('heading', { name: '設定', level: 1 })).toBeVisible();
}

async function save(page: Page): Promise<void> {
  const response = page.waitForResponse((r) => r.url().endsWith(SETTINGS) && r.request().method() === 'PUT');
  await page.getByRole('button', { name: '儲存', exact: true }).click();
  expect((await response).status()).toBe(200);
  await expect(page.getByText('設定已儲存').first()).toBeVisible();
}

async function logout(page: Page): Promise<void> {
  await page.getByRole('button', { name: /使用者選單/ }).click();
  await page.getByRole('menuitem', { name: '登出' }).click();
  await expect(page).toHaveURL(/\/admin\/login$/);
}

test('the name and accent change the sidebar, the accent variable and the login page', async ({ page }) => {
  await openSettings(page);
  await expect(sidebar(page)).toContainText('Brume');
  expect(await page.evaluate(() => document.documentElement.style.getPropertyValue('--br-accent-custom').trim())).toBe('#0e7490');

  await textbox(page, '後台名稱').fill(NAME);
  await textbox(page, '主色').fill(ACCENT);
  await save(page);

  await page.reload();
  await expect(sidebar(page)).toContainText(NAME);
  expect(await page.evaluate(() => document.documentElement.style.getPropertyValue('--br-accent-custom').trim())).toBe(ACCENT);
  await expect(textbox(page, '後台名稱')).toHaveValue(NAME);

  await logout(page);
  await expect(page.getByRole('heading', { name: NAME, level: 1 })).toBeVisible();
});

test('nothing stored shows the config values; 依設定檔 returns the menu to the config after 上方', async ({ page }) => {
  await openSettings(page);
  await expect(textbox(page, '後台名稱')).toHaveValue('');
  await expect(textbox(page, '後台名稱')).toHaveAttribute('placeholder', 'Brume');
  await expect(textbox(page, '主色')).toHaveAttribute('placeholder', '#0e7490');
  const follow = page.getByRole('radio', { name: '依設定檔（側邊）', exact: true });
  await expect(follow).toBeChecked();

  await page.getByRole('radio', { name: '上方', exact: true }).check();
  await save(page);
  await page.reload();
  await expect(sidebar(page)).toHaveCount(0);

  await follow.check();
  await save(page);
  await page.reload();
  await expect(sidebar(page)).toBeVisible();
  await expect(follow).toBeChecked();
});

test('an uploaded png logo shows in the sidebar and on the login page', async ({ page }) => {
  await openSettings(page);
  await expect(sidebar(page).getByRole('img')).toHaveCount(0);

  await page.getByRole('group', { name: 'Logo', exact: true }).locator('input[type=file]').setInputFiles({ name: 'logo.png', mimeType: 'image/png', buffer: png });
  await expect(page.getByText('上傳中…', { exact: true })).toHaveCount(0);
  await save(page);

  await page.reload();
  const logo = sidebar(page).locator('img');
  await expect(logo).toBeVisible();
  expect(await logo.evaluate((img: HTMLImageElement) => img.complete && img.naturalWidth)).toBe(48);

  await logout(page);
  const loginLogo = page.getByRole('main').locator('img');
  await expect(loginLogo).toBeVisible();
  expect(await loginLogo.evaluate((img: HTMLImageElement) => img.complete && img.naturalWidth)).toBe(48);
});

test('a role holding only 檢視 on 設定 sees the form read only and cannot save', async ({ page, browser }) => {
  // Grant 客服 brume.settings.view in the role matrix (reset puts the seeded matrix back).
  await page.goto('/admin/auth/roles');
  await page.getByRole('row').filter({ hasText: '客服' }).getByRole('link', { name: '客服', exact: true }).click();
  const group = page.getByRole('group', { name: '設定', exact: true });
  await expect(group).toBeVisible();
  await group.getByRole('checkbox', { name: '檢視', exact: true }).check();
  await expect(group.getByRole('checkbox', { name: '修改', exact: true })).not.toBeChecked();
  await page.getByRole('button', { name: /^儲存/ }).click();
  await expect(page.getByRole('status').filter({ hasText: /儲存/ }).first()).toBeVisible();

  const context = await browser.newContext({ baseURL: test.info().project.use.baseURL });
  const support = await context.newPage();
  try {
    await login(support, { account: SUPPORT });
    await sidebar(support).getByRole('button', { name: '系統管理', exact: true }).click();
    await expect(sidebar(support).getByRole('link', { name: '設定', exact: true })).toBeVisible();
    await openSettings(support);
    // Read only: each field shows its value (— when empty) instead of an input.
    const main = support.getByRole('main');
    for (const label of ['後台名稱', 'Logo', '主色', '選單位置', '客服電話', '接受訂單']) {
      await expect(main.getByText(label, { exact: true })).toBeVisible();
    }
    await expect(main.getByRole('textbox')).toHaveCount(0);
    await expect(main.getByRole('radio')).toHaveCount(0);
    await expect(main.getByRole('switch')).toHaveCount(0);
    await expect(main.locator('input[type=file]')).toHaveCount(0);
    // No save at all: neither 儲存 nor the 儲存後 picker.
    await expect(support.getByRole('button', { name: '儲存', exact: true })).toHaveCount(0);
    await expect(support.getByText('儲存後', { exact: true })).toHaveCount(0);
    await expect(support.getByRole('combobox', { name: '儲存後' })).toHaveCount(0);

    const response = await support.request.put(SETTINGS, {
      headers: await headers(support),
      data: { values: { 'brume.name': '偷改', 'shop.phone': '0800' } },
    });
    expect(response.status()).toBe(403);

    await support.reload();
    await expect(sidebar(support)).toContainText('Brume');
    await expect(sidebar(support)).not.toContainText('偷改');
  } finally {
    await context.close();
  }
});

for (const scheme of ['light', 'dark'] as const) {
  for (const width of [1440, 390]) {
    test(`the settings page, ${scheme}, ${width}px: axe and screenshot`, async ({ page }) => {
      const errors: string[] = [];
      page.on('pageerror', (error) => errors.push(error.message));
      await useScheme(page, scheme);
      await page.setViewportSize({ width, height: 900 });
      await openSettings(page);
      await page.evaluate(() => document.fonts.ready);

      expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(width);
      expect(await axeViolations(page)).toEqual([]);
      await expect(page).toHaveScreenshot(`settings-${scheme}-${width}.png`, { animations: 'disabled' });
      expect(errors).toEqual([]);
    });
  }
}
