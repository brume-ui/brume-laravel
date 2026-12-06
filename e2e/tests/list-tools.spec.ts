import { inflateRawSync } from 'node:zlib';
import { readFileSync } from 'node:fs';
import AxeBuilder from '@axe-core/playwright';
import { expect, test as base, type Locator, type Page } from '@playwright/test';
import { axeViolations, login, useScheme } from './support';

// 列表工具 against the real Laravel + Inertia stack.
// - Grid 示範 (/admin/grid-showcase): fixed columns (品名 left, 上市日 right), the header groups 銷售 and 人氣, the toolbar
//   (常用檢視 dropdown with two links and an action, the 商品分類 link button, the 匯入庫存 DialogForm, the 匯入紀錄
//   DialogTable, then 匯出 Excel) and the exposed 調整庫存 row DialogForm. The tests page through 41 `LT-` items of their
//   own, which the workbench-only /admin/_demo/list-tools/reset route puts back (ListToolsSeeder); nothing else is written.
// - 商品分類 (/admin/product-categories): row tools 分類商品 (lazy Modal, absent on an empty category), 查看商品 and
//   上層分類 (links, 上層分類 absent on a top-level category) and 分類資料 (DialogForm). Read only.
// - 訂單摘要 (/admin/order-summary): the embedded Grid's 交接 dropdown (two links and an action with a confirm and a form).
// Nothing may leave the origin and no page may raise an unhandled error. Linux baselines are generated in CI.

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

const LT = '/admin/grid-showcase?q=LT-';
const rel = (page: Page) => page.url().replace(/^https?:\/\/[^/]+/, '');
const query = (page: Page) => Object.fromEntries(new URL(page.url()).searchParams);
/** The rows of the page's list (Grid 示範's cells hold small tables of their own). */
const rows = (page: Page) => page.locator('table:not(table table)').first().locator(':scope > tbody > tr');
const row = (page: Page, sku: string) => rows(page).filter({ hasText: sku });
const toast = (page: Page, text: string | RegExp) => page.locator('[data-brume-toaster]').getByText(text);
const noPageScroll = (page: Page) => page.evaluate(() => document.documentElement.scrollWidth <= innerWidth);

/** Puts the 41 `LT-` items back as ListToolsSeeder writes them and forgets the stock imports. */
async function reset(page: Page) {
  const token = decodeURIComponent((await page.context().cookies()).find((c) => c.name === 'XSRF-TOKEN')?.value ?? '');
  const response = await page.request.post('/admin/_demo/list-tools/reset', {
    headers: { 'X-XSRF-TOKEN': token, Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
  });
  expect(response.status()).toBe(200);
}

/**
 * The page after its last visit finished: document loaded, web fonts ready, Inertia's progress bar gone and two frames
 * painted. Not `networkidle`: the CJK web font is ~23 unicode-range files that load lazily as text renders, which on a
 * slow single-process server keeps the network busy past any timeout. A caller that triggers a visit awaits its
 * `listVisit(...)` response first.
 */
async function settle(page: Page) {
  await page.waitForLoadState('load');
  await page.evaluate(() => document.fonts.ready);
  await expect(page.locator('#nprogress')).toHaveCount(0);
  await page.evaluate(() => new Promise<void>((done) => requestAnimationFrame(() => requestAnimationFrame(() => done()))));
}

/** Resolves with the next Inertia visit of the list (a reload or a page change) once its answer arrived. */
const listVisit = (page: Page, path: string) =>
  page.waitForResponse((r) => new URL(r.url()).pathname === path && r.request().method() === 'GET' && r.request().headers()['x-inertia'] === 'true');

/** axe on one open layer (a menu or a dialog) only. */
async function layerViolations(page: Page, selector: string): Promise<unknown[]> {
  const { violations } = await new AxeBuilder({ page }).include(selector).analyze();
  return violations.map((v) => ({ id: v.id, help: v.help, nodes: v.nodes.map((n) => `${n.target.join(' ')} — ${n.failureSummary}`) }));
}

/** Every running animation of `locator` has finished (an opening menu or dialog ignores input before that). */
const animationsDone = (locator: Locator) =>
  locator.evaluate((el) => Promise.all(el.getAnimations({ subtree: true }).map((a) => a.finished.catch(() => undefined))));

/** The text of every cell in row 1 of the first sheet of an .xlsx (shared or inline strings). */
function xlsxHeader(file: string): string[] {
  const zip = readFileSync(file);
  const entry = (name: string): string | null => {
    // End of central directory → central directory entries → local header → data.
    let eocd = zip.length - 22;
    while (eocd >= 0 && zip.readUInt32LE(eocd) !== 0x06054b50) eocd--;
    let at = zip.readUInt32LE(eocd + 16);
    for (let i = 0; i < zip.readUInt16LE(eocd + 10); i++) {
      const method = zip.readUInt16LE(at + 10);
      const size = zip.readUInt32LE(at + 20);
      const nameLength = zip.readUInt16LE(at + 28);
      const skip = nameLength + zip.readUInt16LE(at + 30) + zip.readUInt16LE(at + 32);
      const local = zip.readUInt32LE(at + 42);
      if (zip.toString('utf8', at + 46, at + 46 + nameLength) === name) {
        const start = local + 30 + zip.readUInt16LE(local + 26) + zip.readUInt16LE(local + 28);
        const data = zip.subarray(start, start + size);
        return (method === 8 ? inflateRawSync(data) : data).toString('utf8');
      }
      at += 46 + skip;
    }
    return null;
  };
  const decode = (text: string) => text.replace(/&lt;/g, '<').replace(/&gt;/g, '>').replace(/&quot;/g, '"').replace(/&amp;/g, '&');
  const strings = [...(entry('xl/sharedStrings.xml') ?? '').matchAll(/<si>([\s\S]*?)<\/si>/g)].map((m) =>
    [...m[1]!.matchAll(/<t[^>]*>([\s\S]*?)<\/t>/g)].map((t) => decode(t[1]!)).join(''),
  );
  const sheet = entry('xl/worksheets/sheet1.xml') ?? '';
  const first = /<row[^>]*r="1"[^>]*>([\s\S]*?)<\/row>/.exec(sheet)?.[1] ?? '';
  return [...first.matchAll(/<c([^>]*?)(?:\/>|>([\s\S]*?)<\/c>)/g)].map(([, attributes, body = '']) => {
    const text = /<t[^>]*>([\s\S]*?)<\/t>/.exec(body)?.[1];
    if (/t="s"/.test(attributes!)) return strings[Number(/<v>(\d+)<\/v>/.exec(body)?.[1])] ?? '';
    return decode(text ?? /<v>([\s\S]*?)<\/v>/.exec(body)?.[1] ?? '');
  });
}

// ---------------------------------------------------------------------------------------------------
// Axe, geometry and screenshots (light 1440, dark 390): Grid 示範 with the LT rows sorted by price.
// ---------------------------------------------------------------------------------------------------

for (const scheme of ['light', 'dark'] as const) {
  for (const width of [1440, 390]) {
    test(`Grid 示範 list tools ${scheme} ${width}: axe, no page scroll${(scheme === 'light') === (width === 1440) ? ', screenshot' : ''}`, async ({ page }) => {
      await reset(page);
      await useScheme(page, scheme);
      await page.setViewportSize({ width, height: 900 });
      await page.goto(`${LT}&sort=price`);
      await expect(page.getByRole('heading', { name: 'Grid 示範', level: 1 })).toBeVisible();
      await expect(rows(page)).toHaveCount(20);
      await page.evaluate(() => document.fonts.ready);
      await settle(page);
      expect(await noPageScroll(page), 'horizontal page scroll').toBe(true);
      expect(await axeViolations(page)).toEqual([]);
      if ((scheme === 'light') === (width === 1440)) {
        await expect(page).toHaveScreenshot(`list-tools-showcase-${scheme}-${width}.png`, { animations: 'disabled' });
      }
      // The toolbar dropdown and a row's menu, open: axe on the open layer (Radix hides the rest of the page from
      // assistive technology while it is open, so a whole-page audit would only report that).
      await page.getByRole('button', { name: '常用檢視', exact: true }).click();
      const menu = page.getByRole('menu', { name: '常用檢視' });
      await expect(menu).toBeVisible();
      await animationsDone(menu);
      expect(await layerViolations(page, '[role="menu"]')).toEqual([]);
      await page.keyboard.press('Escape');
      await expect(menu).toHaveCount(0);
      await row(page, 'LT-001').getByRole('button', { name: '列表工具 01 的更多操作' }).click();
      const rowMenu = page.getByRole('menu', { name: '列表工具 01 的更多操作' });
      await expect(rowMenu.getByRole('menuitem', { name: '調整庫存' })).toBeVisible();
      await animationsDone(rowMenu);
      expect(await layerViolations(page, '[role="menu"]')).toEqual([]);
      await page.keyboard.press('Escape');
    });
  }
}

for (const scheme of ['light', 'dark'] as const) {
  test(`商品分類 and 訂單摘要 ${scheme} 390: axe on the lists, the row menu, the lazy dialog and the dropdown`, async ({ page }) => {
    await useScheme(page, scheme);
    await page.setViewportSize({ width: 390, height: 900 });
    await page.goto('/admin/product-categories');
    await expect(page.getByRole('heading', { name: '商品分類', level: 1 })).toBeVisible();
    expect(await axeViolations(page)).toEqual([]);
    await page.getByRole('button', { name: '外套 的更多操作' }).click();
    const menu = page.getByRole('menu', { name: '外套 的更多操作' });
    await animationsDone(menu);
    expect(await layerViolations(page, '[role="menu"]')).toEqual([]);
    await menu.getByRole('menuitem', { name: '分類商品' }).click();
    const dialog = page.getByRole('dialog', { name: '分類商品' });
    await expect(dialog.getByText(/「外套」共有 \d+ 件商品/)).toBeVisible();
    await animationsDone(dialog);
    expect(await layerViolations(page, '[role="dialog"]')).toEqual([]);
    expect(await noPageScroll(page)).toBe(true);
    await page.keyboard.press('Escape');

    await page.goto('/admin/order-summary#summary=recent');
    await expect(page.getByRole('tab', { selected: true })).toHaveText('最近訂單');
    await settle(page);
    expect(await axeViolations(page)).toEqual([]);
    await page.getByRole('button', { name: '交接', exact: true }).click();
    const dropdown = page.getByRole('menu', { name: '交接' });
    await animationsDone(dropdown);
    expect(await layerViolations(page, '[role="menu"]')).toEqual([]);
    expect(await noPageScroll(page)).toBe(true);
  });
}

// ---------------------------------------------------------------------------------------------------
// Grid 示範: toolbar
// ---------------------------------------------------------------------------------------------------

test.describe('Grid 示範 toolbar', () => {
  test.beforeEach(async ({ page }) => {
    await reset(page);
  });

  test('the declared tools sit in declaration order, before 匯出 Excel', async ({ page }) => {
    await page.goto(LT);
    await expect(page.getByRole('button', { name: '匯出 Excel', exact: true })).toBeVisible();
    // 調整順序 (an orderable Grid's button) comes first when the Grid has it; Grid 示範 is not orderable.
    const expected = ['調整順序', '常用檢視', '商品分類', '匯入庫存', '匯入紀錄', '匯出 Excel'];
    // One read of the DOM order (the Tab order) of the toolbar's focusable elements, by accessible name: -1 = absent.
    const index = await page.evaluate((names) => {
      const exportButton = [...document.querySelectorAll('button')].find((b) => b.textContent?.trim() === '匯出 Excel');
      let toolbar: Element | null | undefined = exportButton;
      while (toolbar && !toolbar.querySelector('input[type="search"], [role="searchbox"]')) toolbar = toolbar.parentElement;
      if (!toolbar) return null;
      const focusable = [...toolbar.querySelectorAll<HTMLElement>('a[href], button, input, select, textarea, [tabindex]')].filter(
        (el) => el.tabIndex >= 0 && !(el as HTMLButtonElement).disabled,
      );
      const nameOf = (el: HTMLElement) => (el.getAttribute('aria-label') ?? el.textContent ?? '').replace(/\s+/g, ' ').trim();
      return Object.fromEntries(names.map((name) => [name, focusable.findIndex((el) => nameOf(el) === name)]));
    }, expected);
    expect(index, 'the toolbar holding 匯出 Excel and the search box').not.toBeNull();
    const present = expected.filter((name) => name !== '調整順序' || index![name] !== -1);
    for (const name of present.filter((n) => n !== '調整順序')) expect(index![name], `${name} in the toolbar`).not.toBe(-1);
    const positions = present.map((name) => index![name]!);
    expect(positions, present.join(' → ')).toEqual([...positions].sort((a, b) => a - b));
    expect(new Set(positions).size).toBe(positions.length);
    await expect(page.getByRole('link', { name: '商品分類', exact: true })).toHaveAttribute('href', '/admin/product-categories');
  });

  test('a dropdown link is a real link and navigates with its query', async ({ page }) => {
    await page.goto(LT);
    await page.getByRole('button', { name: '常用檢視', exact: true }).click();
    const kitchen = page.getByRole('menu', { name: '常用檢視' }).getByRole('menuitem', { name: '廚房用品' });
    await expect(kitchen).toHaveAttribute('href', '/admin/grid-showcase?filter%5Bcategory%5D=kitchen');
    const visit = listVisit(page, '/admin/grid-showcase');
    await kitchen.click();
    await visit;
    await expect(page).toHaveURL(/\/admin\/grid-showcase\?filter%5Bcategory%5D=kitchen$/);
    expect(query(page)).toEqual({ 'filter[category]': 'kitchen' });
    await settle(page);
    const categories = await rows(page).locator('td').filter({ hasText: /^(文具|廚房|布品|燈具)$/ }).allTextContents();
    expect(categories.length).toBeGreaterThan(0);
    expect(new Set(categories)).toEqual(new Set(['廚房']));
  });

  test('the dropdown action runs, toasts and reloads the list on the same page and query', async ({ page }) => {
    await page.goto(`${LT}&sort=price&page=2`);
    await expect(rows(page).first()).toContainText('LT-021');
    const reload = listVisit(page, '/admin/grid-showcase');
    await page.getByRole('button', { name: '常用檢視', exact: true }).click();
    await page.getByRole('menuitem', { name: '檢查缺貨' }).click();
    await expect(toast(page, /缺貨/)).toBeVisible();
    await reload;
    await settle(page);
    expect(query(page)).toEqual({ q: 'LT-', sort: 'price', page: '2' });
    await expect(rows(page).first()).toContainText('LT-021');
  });

  test('a toolbar DialogForm opens without errors; leaving its empty required field then shows the error', async ({ page }) => {
    await page.goto(LT);
    await page.getByRole('button', { name: '匯入庫存', exact: true }).click();
    const dialog = page.getByRole('dialog', { name: '新增庫存匯入' });
    await expect(dialog.getByRole('textbox', { name: '備註' })).toBeVisible();
    await animationsDone(dialog);
    await expect(dialog.locator('[aria-invalid="true"]')).toHaveCount(0);
    await expect(dialog.getByText('需要修正')).toHaveCount(0);
    // The first field (the required CSV) is focused; leaving it empty is what raises its error.
    const file = dialog.locator('input[type=file]');
    await file.focus();
    await page.keyboard.press('Tab');
    await expect(dialog.locator('[aria-invalid="true"]').first()).toBeVisible();
    await expect(dialog.getByRole('textbox', { name: '備註' })).not.toHaveAttribute('aria-invalid', 'true');
  });

  test('the toolbar DialogForm uploads a CSV, the list reloads on the same page, sort and hash; 匯入紀錄 lists it', async ({ page }) => {
    await page.goto(`${LT}&sort=price&page=2#imports`);
    await expect(rows(page).first()).toContainText('LT-021');
    await page.getByRole('button', { name: '匯入庫存', exact: true }).click();
    const dialog = page.getByRole('dialog', { name: '新增庫存匯入' });
    await expect(dialog.getByRole('textbox', { name: '備註' })).toBeVisible();
    const upload = page.waitForResponse((r) => new URL(r.url()).pathname === '/admin/stock-imports/_brume/upload');
    await dialog.locator('input[type=file]').setInputFiles({
      name: 'stock.csv',
      mimeType: 'text/csv',
      buffer: Buffer.from('貨號,庫存\nLT-025,777\nLT-026,abc\n'),
    });
    expect((await upload).status()).toBe(200);
    await expect(dialog.getByRole('progressbar')).toHaveCount(0);
    await dialog.getByRole('textbox', { name: '備註' }).fill('e2e 盤點');
    const reload = listVisit(page, '/admin/grid-showcase');
    await dialog.getByRole('button', { name: '儲存', exact: true }).click();
    await expect(toast(page, '已更新 1 項商品的庫存，略過 1 行')).toBeVisible();
    await expect(dialog).toHaveCount(0);
    await reload;
    await settle(page);
    // Laravel may answer with the query in another order; the values and the hash are what must stay.
    expect(query(page)).toEqual({ q: 'LT-', sort: 'price', page: '2' });
    expect(new URL(page.url()).hash).toBe('#imports');
    await expect(rows(page).first()).toContainText('LT-021');
    await expect(row(page, 'LT-025')).toContainText('777');

    await page.getByRole('button', { name: '匯入紀錄', exact: true }).click();
    const log = page.getByRole('dialog', { name: '匯入紀錄' });
    await expect(log.getByRole('cell', { name: 'e2e 盤點' })).toBeVisible();
    await expect(log.getByRole('row').filter({ hasText: 'e2e 盤點' })).toContainText('1');
  });
});

// ---------------------------------------------------------------------------------------------------
// Grid 示範: fixed columns and header groups
// ---------------------------------------------------------------------------------------------------

test.describe('Grid 示範 columns', () => {
  test.beforeEach(async ({ page }) => {
    await reset(page);
  });

  /** The table's scroll box. */
  const scroller = (page: Page) => page.getByRole('table', { name: 'Grid 示範' }).locator('xpath=..');
  const x = async (locator: Locator) => (await locator.boundingBox())!.x;

  test('1440: 品名 and 上市日 stay put while the table scrolls sideways; 標語 moves', async ({ page }) => {
    await page.setViewportSize({ width: 1440, height: 900 });
    await page.goto(`${LT}&sort=price`);
    await settle(page);
    const first = row(page, 'LT-001');
    const name = first.getByRole('cell').nth(1);
    const released = first.getByRole('cell', { name: /2026-06-01/ });
    const slogan = first.getByRole('cell', { name: /放在桌上剛剛好/ });
    const before = { name: await x(name), released: await x(released), slogan: await x(slogan) };
    const box = scroller(page);
    expect(await box.evaluate((el) => el.scrollWidth - el.clientWidth)).toBeGreaterThan(200);
    await box.evaluate((el) => el.scrollBy({ left: 400 }));
    await expect.poll(() => box.evaluate((el) => el.scrollLeft)).toBeGreaterThan(300);
    expect(await x(name)).toBeCloseTo(before.name, 0);
    expect(await x(released)).toBeCloseTo(before.released, 0);
    expect(await x(slogan)).toBeLessThan(before.slogan - 300);
    // The fixed cells are opaque: the 品名 cell has a background colour of its own.
    expect(await name.evaluate((el) => getComputedStyle(el).backgroundColor)).not.toBe('rgba(0, 0, 0, 0)');
    // The right fixed column ends where the actions column starts; they never overlap.
    const actions = first.getByRole('cell').last();
    const releasedBox = (await released.boundingBox())!;
    expect(releasedBox.x + releasedBox.width).toBeLessThanOrEqual((await actions.boundingBox())!.x + 1);
  });

  test('390: fixed columns are off, 品名 scrolls away with the rest', async ({ page }) => {
    await page.setViewportSize({ width: 390, height: 844 });
    await page.goto(`${LT}&sort=price`);
    await settle(page);
    const name = row(page, 'LT-001').getByRole('cell').nth(1);
    const before = await x(name);
    await scroller(page).evaluate((el) => el.scrollBy({ left: 300 }));
    await expect.poll(() => x(name)).toBeLessThan(before - 200);
    expect(await noPageScroll(page)).toBe(true);
  });

  test('the groups head their columns; sorting through the grouped 售價 header works', async ({ page }) => {
    await page.goto(LT);
    const table = page.getByRole('table', { name: 'Grid 示範' });
    for (const [label, span] of [['銷售', '2'], ['人氣', '2']] as const) {
      const group = table.getByRole('columnheader', { name: label, exact: true });
      await expect(group).toHaveAttribute('scope', 'colgroup');
      await expect(group).toHaveAttribute('colspan', span);
    }
    const price = table.getByRole('columnheader', { name: /^售價（NT\$）/ });
    await expect(price).toHaveAttribute('aria-sort', 'none');
    const visit = listVisit(page, '/admin/grid-showcase');
    await price.getByRole('button', { name: '售價（NT$）', exact: true }).click();
    await visit;
    await expect(page).toHaveURL(/[?&]sort=price(&|$)/);
    await expect(price).toHaveAttribute('aria-sort', 'ascending');
    await expect(rows(page).first()).toContainText('LT-001');
    await price.getByRole('button', { name: '售價（NT$）', exact: true }).click();
    await expect(page).toHaveURL(/[?&]sort=-price(&|$)/);
    await expect(price).toHaveAttribute('aria-sort', 'descending');
    await expect(rows(page).first()).toContainText('LT-041');
  });

  test('匯出 Excel of the grouped Grid writes 「群組／欄名」 on the grouped columns only', async ({ page }, info) => {
    await page.goto(`${LT}001`);
    await expect(rows(page)).toHaveCount(1);
    await page.getByRole('button', { name: '匯出 Excel', exact: true }).click();
    const download = page.waitForEvent('download');
    await page.getByRole('menuitem', { name: '符合條件的全部資料' }).click();
    const file = info.outputPath('grid-showcase.xlsx');
    await (await download).saveAs(file);
    const header = xlsxHeader(file);
    expect(header.slice(0, 2)).toEqual(['品名', '貨號']);
    expect(header.filter((cell) => cell.includes('／'))).toEqual(['銷售／售價（NT$）', '銷售／庫存', '人氣／評分', '人氣／瀏覽數']);
    expect(header.at(-1)).toBe('上市日');
  });
});

// ---------------------------------------------------------------------------------------------------
// Grid 示範: the 調整庫存 row DialogForm
// ---------------------------------------------------------------------------------------------------

test.describe('Grid 示範 row form', () => {
  test.beforeEach(async ({ page }) => {
    await reset(page);
  });

  async function adjustStock(page: Page, sku: string, stock: string) {
    const target = row(page, sku);
    await target.getByRole('button', { name: '調整庫存', exact: true }).click();
    const dialog = page.getByRole('dialog', { name: '編輯庫存' });
    await expect(dialog.getByText(sku, { exact: true })).toBeVisible();
    await dialog.getByRole('textbox', { name: '庫存' }).fill(stock);
    await dialog.getByRole('button', { name: '儲存', exact: true }).click();
    await expect(toast(page, '已儲存變更')).toBeVisible();
    await expect(dialog).toHaveCount(0);
  }

  test('saved on page 2, the list reloads page 2 with the same query and shows the new stock', async ({ page }) => {
    await page.goto(`${LT}&sort=price&page=2`);
    const reload = listVisit(page, '/admin/grid-showcase');
    await adjustStock(page, 'LT-030', '12');
    await reload;
    await settle(page);
    expect(query(page)).toEqual({ q: 'LT-', sort: 'price', page: '2' });
    await expect(row(page, 'LT-030')).toContainText('12');
  });

  test('Review Focus 4: saved on page 3 of a filtered, sorted list, the row leaves the filter and page 3 no longer exists → redirected to page 2, same filter, sort and hash, focus on the table', async ({ page }) => {
    // 庫存 > 50 matches all 41 LT items; sorted by price, page 3 holds only LT-041.
    await page.goto(`${LT}&filter%5Bstock%5D=50&sort=price&page=3#adjust`);
    await expect(rows(page)).toHaveCount(1);
    await expect(rows(page).first()).toContainText('LT-041');
    const reload = listVisit(page, '/admin/grid-showcase');
    await adjustStock(page, 'LT-041', '5');
    await reload;
    await settle(page);

    // The reload asked for page=3, which no longer exists; the server redirected it to page=2.
    const pager = page.getByRole('navigation', { name: '分頁' });
    await expect(page).toHaveURL(/[?&]page=2(&|#|$)/);
    expect(query(page)).toEqual({ q: 'LT-', 'filter[stock]': '50', sort: 'price', page: '2' });
    expect(new URL(page.url()).hash).toBe('#adjust');
    await expect(pager.locator('[aria-current="page"]')).toHaveText(/^\s*2\s*$/);
    // Page 2 of the same filter and sort: LT-021 … LT-040 by price; LT-041 left the filter.
    await expect(rows(page)).toHaveCount(20);
    await expect(rows(page).first()).toContainText('LT-021');
    await expect(rows(page).last()).toContainText('LT-040');
    await expect(rows(page).filter({ hasText: 'LT-041' })).toHaveCount(0);
    // Focus is on the Grid (or inside it), not on body.
    expect(await page.evaluate(() => !!document.activeElement && document.activeElement !== document.body && !!document.activeElement.closest('[role="region"], table'))).toBe(true);
  });

  test('Review Focus 2: after an inline cell edit the row still carries its tool, and the tool opens that row', async ({ page }) => {
    await page.goto(`${LT}&sort=price`);
    const target = row(page, 'LT-003');
    const cell = page.waitForResponse((r) => /\/admin\/grid-showcase\/_brume\/cells\/\d+$/.test(new URL(r.url()).pathname));
    await target.getByRole('button', { name: /^編輯標語：/ }).click();
    const input = target.getByRole('textbox', { name: '標語' });
    await input.fill('改過的標語');
    await input.press('Enter');
    expect((await cell).status()).toBe(200);
    await expect(target.getByRole('button', { name: '編輯標語：改過的標語' })).toBeVisible();
    await expect(target.getByRole('button', { name: '調整庫存', exact: true })).toBeVisible();
    await target.getByRole('button', { name: '列表工具 03 的更多操作' }).click();
    await expect(page.getByRole('menu', { name: '列表工具 03 的更多操作' }).getByRole('menuitem', { name: '調整庫存' })).toBeVisible();
    await page.keyboard.press('Escape');
    await target.getByRole('button', { name: '調整庫存', exact: true }).click();
    const dialog = page.getByRole('dialog', { name: '編輯庫存' });
    await expect(dialog.getByText('LT-003', { exact: true })).toBeVisible();
    await page.keyboard.press('Escape');
    await expect(dialog).toHaveCount(0);
    await expect(target.getByRole('button', { name: '調整庫存', exact: true })).toBeFocused();
  });
});

// ---------------------------------------------------------------------------------------------------
// 商品分類: row tools
// ---------------------------------------------------------------------------------------------------

test.describe('商品分類 row tools', () => {
  const menuOf = async (page: Page, name: string) => {
    await page.getByRole('button', { name: `${name} 的更多操作`, exact: true }).click();
    const menu = page.getByRole('menu', { name: `${name} 的更多操作` });
    await expect(menu).toBeVisible();
    return menu;
  };

  test('the lazy 分類商品 dialog shows that row\'s products, fetched when it opens; focus returns to the row menu button', async ({ page }) => {
    await page.goto('/admin/product-categories');
    const fragments: string[] = [];
    page.on('request', (r) => r.headers()['x-brume-fragment'] === '1' && fragments.push(new URL(r.url()).pathname));
    expect(fragments).toEqual([]);
    const menu = await menuOf(page, '外套');
    await menu.getByRole('menuitem', { name: '分類商品' }).click();
    const dialog = page.getByRole('dialog', { name: '分類商品' });
    await expect(dialog.getByText(/「外套」共有 \d+ 件商品/)).toBeVisible();
    await expect(dialog.getByRole('cell', { name: /^DEMO-/ }).first()).toBeVisible();
    expect(fragments).toEqual(['/admin/fragments/category-products/3']);
    await page.keyboard.press('Escape');
    await expect(dialog).toHaveCount(0);
    await expect(page.getByRole('button', { name: '外套 的更多操作', exact: true })).toBeFocused();

    // Another row, another fetch with that row's URL.
    const other = await menuOf(page, '家居');
    await other.getByRole('menuitem', { name: '分類商品' }).click();
    await expect(page.getByRole('dialog', { name: '分類商品' }).getByText(/「家居」共有/)).toBeVisible();
    expect(fragments).toEqual(['/admin/fragments/category-products/3', '/admin/fragments/category-products/2']);
  });

  test('Review Focus 2: 上層分類 is absent on a top-level row (its Closure returns null) and a real link on a child row', async ({ page }) => {
    await page.goto('/admin/product-categories');
    const top = await menuOf(page, '服飾');
    // 編輯 shows its shortcut key next to the label.
    await expect(top.getByRole('menuitem')).toHaveText([/^編輯/, '分類商品', '查看商品', '分類資料', '刪除']);
    await expect(top.getByRole('menuitem', { name: '上層分類' })).toHaveCount(0);
    await expect(top.getByRole('menuitem', { name: '查看商品' })).toHaveAttribute('href', '/admin/products?filter%5Bcategory_id%5D=1');
    await page.keyboard.press('Escape');

    const child = await menuOf(page, '外套');
    const parent = child.getByRole('menuitem', { name: '上層分類' });
    await expect(parent).toHaveAttribute('href', '/admin/product-categories/1/edit');
    await parent.click();
    await expect(page).toHaveURL(/\/admin\/product-categories\/1\/edit$/);
    await expect(page.getByRole('heading', { name: '編輯商品分類', exact: true })).toBeVisible();
  });

  test('a row link keeps its query: 查看商品 opens the products of that category', async ({ page }) => {
    await page.goto('/admin/product-categories');
    const menu = await menuOf(page, '家居');
    await menu.getByRole('menuitem', { name: '查看商品' }).click();
    await expect(page).toHaveURL(/\/admin\/products\?filter%5Bcategory_id%5D=2$/);
    await expect(page.getByRole('group', { name: '已套用的篩選' })).toContainText('家居');
  });

  test('the 分類資料 row DialogForm loads that row\'s form and cancels back to the row', async ({ page }) => {
    await page.goto('/admin/product-categories');
    const forms: string[] = [];
    page.on('request', (r) => r.headers()['x-brume-form'] === '1' && forms.push(new URL(r.url()).pathname));
    const menu = await menuOf(page, '家居');
    await menu.getByRole('menuitem', { name: '分類資料' }).click();
    const dialog = page.getByRole('dialog', { name: /家居|編輯分類/ });
    await expect(dialog.getByRole('textbox', { name: '分類名稱' })).toHaveValue('家居');
    expect(forms).toEqual(['/admin/category-entries/2/edit']);
    await dialog.getByRole('button', { name: '取消', exact: true }).click();
    await expect(dialog).toHaveCount(0);
    await expect(page.getByRole('button', { name: '家居 的更多操作', exact: true })).toBeFocused();
    expect(rel(page)).toBe('/admin/product-categories');
  });
});

// ---------------------------------------------------------------------------------------------------
// 訂單摘要: the dropdown on the embedded Grid (Review Focus 3)
// ---------------------------------------------------------------------------------------------------

test.describe('訂單摘要 dropdown', () => {
  const selected = (page: Page) => page.getByRole('tab', { selected: true });
  const panel = (page: Page) => page.locator('[role="tabpanel"]').filter({ has: page.getByRole('searchbox') });

  test('Review Focus 3: the dropdown action\'s form, run, toast; the Grid reloads with filter, page and hash intact', async ({ page }) => {
    await page.goto('/admin/order-summary?filter%5Bstatus%5D=paid&page=2#summary=recent');
    await expect(selected(page)).toHaveText('最近訂單');
    const gridRows = panel(page).locator('tbody tr');
    await expect(page.getByRole('navigation', { name: '分頁' }).locator('[aria-current="page"]')).toHaveText(/2/);
    const before = await gridRows.allTextContents();
    expect(before.length).toBeGreaterThan(0);

    await page.getByRole('button', { name: '交接', exact: true }).click();
    await page.getByRole('menu', { name: '交接' }).getByRole('menuitem', { name: '寫交接備註' }).click();
    await page.getByRole('alertdialog', { name: '要寫一則交接備註嗎？' }).getByRole('button', { name: '開始寫', exact: true }).click();
    const form = page.getByRole('dialog', { name: '交接備註' });
    // An empty required field is refused before anything is sent.
    await form.getByRole('button', { name: '送出', exact: true }).click();
    await expect(form.getByRole('textbox', { name: '備註' })).toHaveAttribute('aria-invalid', 'true');
    await form.getByRole('textbox', { name: '備註' }).fill('三號倉盤點');
    const reload = listVisit(page, '/admin/order-summary');
    const run = page.waitForResponse((r) => new URL(r.url()).pathname === '/admin/order-summary/_brume/actions/handover');
    await form.getByRole('button', { name: '送出', exact: true }).click();
    expect((await run).status()).toBe(200);
    await expect(toast(page, '已記下交接備註：三號倉盤點')).toBeVisible();
    await expect(form).toHaveCount(0);
    await reload;
    await settle(page);
    // Laravel may answer with the query in another order; the values and the hash are what must stay.
    expect(query(page)).toEqual({ 'filter[status]': 'paid', page: '2' });
    expect(new URL(page.url()).hash).toBe('#summary=recent');
    await expect(selected(page)).toHaveText('最近訂單');
    await expect(page.getByRole('navigation', { name: '分頁' }).locator('[aria-current="page"]')).toHaveText(/2/);
    expect(await gridRows.allTextContents()).toEqual(before);
  });

  test('Review Focus 3: a dropdown action with confirm() and form() asks the confirm first; cancelling sends nothing and shows no form', async ({ page }) => {
    await page.goto('/admin/order-summary#summary=recent');
    const sent: string[] = [];
    page.on('request', (r) => new URL(r.url()).pathname.endsWith('/_brume/actions/handover') && sent.push(r.method()));
    const open = async () => {
      await page.getByRole('button', { name: '交接', exact: true }).click();
      await page.getByRole('menu', { name: '交接' }).getByRole('menuitem', { name: '寫交接備註' }).click();
    };
    const ask = page.getByRole('alertdialog', { name: '要寫一則交接備註嗎？' });
    const form = page.getByRole('dialog', { name: '交接備註' });

    await open();
    await expect(ask).toBeVisible();
    await expect(form).toHaveCount(0);
    await ask.getByRole('button', { name: '取消', exact: true }).click();
    await expect(ask).toHaveCount(0);
    await expect(form).toHaveCount(0);
    expect(sent).toEqual([]);

    await open();
    await expect(ask).toBeVisible();
    await ask.getByRole('button', { name: '開始寫', exact: true }).click();
    await expect(form).toBeVisible();
    await expect(form.getByRole('textbox', { name: '備註' })).toBeVisible();
    await animationsDone(form);
    await expect(form.locator('[aria-invalid="true"]')).toHaveCount(0);
    expect(sent).toEqual([]);
  });

  test('a dropdown link on the embedded Grid keeps the tab in its hash', async ({ page }) => {
    await page.goto('/admin/order-summary#summary=recent');
    await page.getByRole('button', { name: '交接', exact: true }).click();
    const visit = listVisit(page, '/admin/order-summary');
    await page.getByRole('menu', { name: '交接' }).getByRole('menuitem', { name: '只看待付款' }).click();
    await visit;
    await expect(page).toHaveURL(/\/admin\/order-summary\?filter%5Bstatus%5D=pending#summary=recent$/);
    await expect(selected(page)).toHaveText('最近訂單');
    await settle(page);
    const gridRows = panel(page).locator('tbody tr');
    await expect(gridRows.first()).toBeVisible();
    // The rows shown are the filtered ones. This Grid has no status column, so each order number shown is looked up on
    // the 訂單 list (which has one) through an Inertia request: every one must be pending.
    // Read by column, not by the text's shape: orders other specs create carry a ULID in their number.
    const headers = (await panel(page).locator('thead th').allTextContents()).map((h) => h.trim());
    const column = headers.findIndex((h) => h.startsWith('訂單編號'));
    expect(column, `headers: ${headers.join(' | ')}`).toBeGreaterThanOrEqual(0);
    const numbers = (await gridRows.locator(`td:nth-child(${column + 1})`).allTextContents()).map((n) => n.trim());
    expect(numbers.length).toBe(await gridRows.count());
    expect(numbers.every((n) => n !== '')).toBe(true);
    const version = await page.evaluate(() => JSON.parse(document.querySelector('[data-page]')?.getAttribute('data-page') ?? '{}').version ?? '');
    for (const number of numbers) {
      const answer = await page.request.get(`/admin/orders?q=${encodeURIComponent(number)}`, {
        headers: { 'X-Inertia': 'true', 'X-Inertia-Version': version, 'X-Requested-With': 'XMLHttpRequest' },
      });
      expect(answer.status()).toBe(200);
      const found = ((await answer.json()).props.envelope.page.rows as { number: string; status: string }[]).filter((r) => r.number === number);
      expect(found.map((r) => r.status), number).toEqual(['pending']);
    }
  });
});

// ---------------------------------------------------------------------------------------------------
// 訂單: the Grid's own create modal
// ---------------------------------------------------------------------------------------------------

test('the 訂單 Grid\'s 新增訂單 modal opens without errors; leaving its empty required 客戶 then shows the error', async ({ page }) => {
  await page.goto('/admin/orders');
  await page.getByRole('button', { name: '新增訂單', exact: true }).click();
  const dialog = page.getByRole('dialog', { name: '新增訂單', exact: true });
  const customer = dialog.getByRole('textbox', { name: '客戶', exact: true });
  await expect(customer).toBeVisible();
  await animationsDone(dialog);
  await expect(dialog.locator('[aria-invalid="true"]')).toHaveCount(0);
  await expect(dialog.getByText('需要修正')).toHaveCount(0);
  await customer.focus();
  await page.keyboard.press('Tab');
  await expect(customer).toHaveAttribute('aria-invalid', 'true');
  await dialog.getByRole('button', { name: '取消', exact: true }).click();
  await expect(dialog).toHaveCount(0);
});
