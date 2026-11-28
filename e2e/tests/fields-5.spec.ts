import { expect, test, type Locator, type Page } from '@playwright/test';
import AxeBuilder from '@axe-core/playwright';
import { login, useScheme } from './support';

// Structural fields (keyValue, list, table, when(), tree, listbox, autocomplete, fieldset) in the
// 結構型欄位 section of Grid 示範. Items 1-3 keep their seed (screenshots and axe read item 1); items
// 34, 37 and 38 are written here, and every test first puts the columns it checks into a known state
// through the API, so reruns are idempotent. Linux baselines are generated in CI.

const SECTION = '結構型欄位';
const section = (page: Page) => page.getByRole('region', { name: SECTION, exact: true });

test.beforeEach(async ({ page }) => {
  await login(page);
  page.on('dialog', (dialog) => dialog.accept());
});

async function openItem(page: Page, id: number) {
  await page.goto(`/admin/grid-showcase/${id}/edit`);
  await expect(page.getByRole('heading', { name: '編輯商品', exact: true })).toBeVisible();
  await expect(section(page)).toBeVisible();
}
function save(page: Page, id: number) {
  const path = `/admin/grid-showcase/${id}`;
  const response = page.waitForResponse((r) => new URL(r.url()).pathname === path && r.request().method() === 'PUT');
  return page.getByRole('button', { name: '儲存', exact: true }).click().then(() => response);
}
async function csrfHeaders(page: Page) {
  const cookies = await page.context().cookies();
  const token = decodeURIComponent(cookies.find((c) => c.name === 'XSRF-TOKEN')?.value ?? '');
  return { 'X-XSRF-TOKEN': token, Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' };
}
/** The record's form values as the edit page serves them: a complete, valid payload for a PUT. */
async function formValues(page: Page, id: number): Promise<Record<string, unknown>> {
  const response = await page.request.get(`/admin/grid-showcase/${id}/edit`, { headers: { 'X-Brume-Form': '1', Accept: 'application/json' } });
  expect(response.status()).toBe(200);
  return (await response.json()).page.values;
}
async function putValues(page: Page, id: number, overrides: Record<string, unknown>) {
  const values = { ...(await formValues(page, id)), ...overrides };
  return page.request.put(`/admin/grid-showcase/${id}`, { headers: await csrfHeaders(page), data: { values } });
}
async function putOk(page: Page, id: number, overrides: Record<string, unknown>) {
  const response = await putValues(page, id, overrides);
  expect(response.status(), await response.text()).toBe(200);
}
const row = (key: string, values: Record<string, unknown>) => ({ _brume: { key }, ...values });
const box = (page: Page, name: string) => page.getByRole('textbox', { name, exact: true });
const combo = (page: Page, name: string) => page.getByRole('combobox', { name, exact: true });
const tree = (page: Page) => page.getByRole('tree', { name: '相關分類', exact: true });
const node = (page: Page, label: string) => tree(page).getByRole('treeitem', { name: label, exact: true });
/** The suggestion options of the 品牌 combobox itself (not the always-visible 商品標章 listbox). */
async function brandOptions(page: Page) {
  const input = combo(page, '品牌');
  await expect(input).toHaveAttribute('aria-expanded', 'true');
  const id = await input.getAttribute('aria-controls');
  expect(id).toBeTruthy();
  return page.locator(`[id="${id}"]`).getByRole('option');
}
const noPageScroll = (page: Page) => page.evaluate(() => document.documentElement.scrollWidth <= innerWidth);

const EMPTY = {
  specs: [], selling_points: [], size_chart: [], shipping_method: null, delivery_slot: null, store_chain: null,
  pickup_note: null, related_categories: [], badges: [], brand: null, internal_code: null, warranty_months: null,
};

async function pickOption(page: Page, name: string, option: string) {
  await combo(page, name).click();
  await page.getByRole('option', { name: option, exact: true }).click();
}

test('every structural field is saved on an item and reloaded', async ({ page }) => {
  await putOk(page, 34, EMPTY);
  await openItem(page, 34);

  // keyValue: keys are trimmed, an empty value is kept, a blank trailing row is dropped.
  const specs = page.getByRole('group', { name: '商品規格', exact: true });
  await specs.getByRole('button', { name: '新增 商品規格', exact: true }).click();
  await box(page, '項目 1').fill('  顏色  ');
  await box(page, '內容 1').fill('米白');
  await specs.getByRole('button', { name: '新增 商品規格', exact: true }).click();
  await box(page, '項目 2').fill('備註');
  await specs.getByRole('button', { name: '新增 商品規格', exact: true }).click();
  await expect(box(page, '項目 3')).toBeVisible();

  // list: a whitespace-only item is dropped, order is kept.
  const points = page.getByRole('button', { name: '新增 賣點', exact: true });
  await points.click();
  await box(page, '賣點 1').fill('手作');
  await points.click();
  await box(page, '賣點 2').fill('   ');
  await points.click();
  await box(page, '賣點 3').fill('耐用');

  // table: one row; choosing 寬鬆 reveals the cell that only that branch has.
  await page.getByRole('button', { name: '新增 尺寸表', exact: true }).click();
  await box(page, '尺寸').fill('L');
  await box(page, '胸圍').fill('104');
  await box(page, '衣長').fill('70');
  await box(page, '肩寬').fill('44');
  await expect(box(page, '寬鬆說明')).toHaveCount(0);
  await pickOption(page, '版型', '寬鬆');
  await box(page, '寬鬆說明').fill('袖口略寬');

  // when(): 超商取貨 shows only its own branch.
  await expect(combo(page, '配送時段')).toHaveCount(0);
  await pickOption(page, '運送方式', '超商取貨');
  await pickOption(page, '取貨超商', '全家');
  await expect(combo(page, '配送時段')).toHaveCount(0);
  await expect(box(page, '自取備註')).toHaveCount(0);

  // tree (leaves): checking both children of 餐具 stores the two leaves.
  await page.getByRole('button', { name: '全部展開' }).click();
  await node(page, '杯盤').click();
  await node(page, '桌巾與餐墊').click();
  await expect(node(page, '居家布品')).toHaveAttribute('aria-checked', 'mixed');

  // listbox: pick 新品, move it across.
  await page.getByRole('listbox', { name: '商品標章 可選', exact: true }).getByRole('option', { name: '新品', exact: true }).click();
  await page.getByRole('button', { name: '加入選取項目', exact: true }).click();
  await expect(page.getByRole('listbox', { name: '商品標章 已選', exact: true }).getByRole('option', { name: '新品', exact: true })).toBeVisible();

  // autocomplete: free text that matches no suggestion.
  await combo(page, '品牌').fill('不在清單的品牌');

  // fieldset: starts closed, holds its values once opened.
  await expect(page.getByRole('button', { name: '進階設定', exact: true })).toHaveAttribute('aria-expanded', 'false');
  await page.getByRole('button', { name: '進階設定', exact: true }).click();
  await box(page, '內部代碼').fill('A-1');
  await box(page, '保固月數').fill('24');

  expect((await save(page, 34)).ok()).toBe(true);

  const stored = await formValues(page, 34);
  expect(stored.specs).toEqual([{ key: '顏色', value: '米白' }, { key: '備註', value: '' }]);
  expect(stored.selling_points).toEqual(['手作', '耐用']);
  expect((stored.size_chart as Record<string, unknown>[]).map((r) => Object.fromEntries(Object.entries(r).filter(([k]) => k !== '_brume')))).toEqual([
    { size: 'L', chest: 104, length: 70, shoulder: 44, fit: 'loose', ease: '袖口略寬' },
  ]);
  expect(stored).toMatchObject({
    shipping_method: 'store', store_chain: 'family', delivery_slot: null, pickup_note: null,
    related_categories: ['3', '7'], badges: ['new'], brand: '不在清單的品牌', internal_code: 'A-1', warranty_months: 24,
  });

  await openItem(page, 34);
  await expect(box(page, '項目 1')).toHaveValue('顏色');
  await expect(box(page, '內容 1')).toHaveValue('米白');
  await expect(box(page, '項目 2')).toHaveValue('備註');
  await expect(box(page, '內容 2')).toHaveValue('');
  await expect(box(page, '項目 3')).toHaveCount(0);
  await expect(box(page, '賣點 1')).toHaveValue('手作');
  await expect(box(page, '賣點 2')).toHaveValue('耐用');
  await expect(box(page, '賣點 3')).toHaveCount(0);
  await expect(box(page, '尺寸')).toHaveValue('L');
  await expect(box(page, '寬鬆說明')).toHaveValue('袖口略寬');
  await expect(combo(page, '運送方式')).toContainText('超商取貨');
  await expect(combo(page, '取貨超商')).toContainText('全家');
  await page.getByRole('button', { name: '全部展開' }).click();
  await expect(node(page, '杯盤')).toHaveAttribute('aria-checked', 'true');
  await expect(node(page, '桌巾與餐墊')).toHaveAttribute('aria-checked', 'true');
  await expect(node(page, '刀叉匙')).toHaveAttribute('aria-checked', 'false');
  await expect(page.getByRole('listbox', { name: '商品標章 已選', exact: true }).getByRole('option', { name: '新品', exact: true })).toBeVisible();
  await expect(combo(page, '品牌')).toHaveValue('不在清單的品牌');
  await page.getByRole('button', { name: '進階設定', exact: true }).click();
  await expect(box(page, '內部代碼')).toHaveValue('A-1');
  await expect(box(page, '保固月數')).toHaveValue('24');
});

// The raw column is asserted in Pest (StructuralFieldsTest: stRaw(...) is '{"1":"a","0":"",...}', always a JSON
// object); here the wire value round trips with the same keys in the same order.
test('Review Focus 1: keyValue keys "1", "0", "__proto__", "a.b" stay keys, in order, never merged', async ({ page }) => {
  const pairs = [
    { key: '1', value: 'a' }, { key: '0', value: 'b' }, { key: '__proto__', value: 'c' },
    { key: 'a.b', value: 'd' }, { key: 'empty', value: '' },
  ];
  await putOk(page, 37, { ...EMPTY, specs: pairs.map((p) => (p.key === '1' ? { ...p, key: '  1  ' } : p)) });
  expect((await formValues(page, 37)).specs).toEqual(pairs);

  // A duplicate (also after trimming) is a 422 on the second row's key and writes nothing.
  for (const dup of ['1', '  1  ', 'a.b']) {
    const response = await putValues(page, 37, { specs: [...pairs, { key: dup, value: 'again' }] });
    expect(response.status(), dup).toBe(422);
    expect(Object.keys((await response.json()).errors), dup).toEqual(['specs.5.key']);
  }
  const keyOnly = await putValues(page, 37, { specs: [{ key: '', value: 'no key' }] });
  expect(keyOnly.status()).toBe(422);
  expect(Object.keys((await keyOnly.json()).errors)).toEqual(['specs.0.key']);
  expect((await formValues(page, 37)).specs).toEqual(pairs);

  // The same through the form: the duplicate is flagged on the second key and nothing is sent.
  await openItem(page, 37);
  await expect(box(page, '項目 3')).toHaveValue('__proto__');
  await box(page, '項目 2').fill('1');
  await page.getByRole('button', { name: '儲存', exact: true }).click();
  await expect(box(page, '項目 2')).toHaveAttribute('aria-invalid', 'true');
  await expect(box(page, '項目 1')).not.toHaveAttribute('aria-invalid', 'true');
});

test.describe('Review Focus 2: a hidden when() branch', () => {
  test('root form: hidden required does not block, its stored value is kept, a forged value is ignored', async ({ page }) => {
    await putOk(page, 38, { ...EMPTY, shipping_method: 'store', store_chain: 'seven' });
    expect((await formValues(page, 38)).store_chain).toBe('seven');

    // Switching to 宅配 and leaving the required 配送時段 empty is refused; the hidden branch's stored value stays.
    const visible = await putValues(page, 38, { shipping_method: 'home', delivery_slot: null });
    expect(visible.status()).toBe(422);
    expect(Object.keys((await visible.json()).errors)).toEqual(['delivery_slot']);

    // Hidden branches: no required error, forged values for them are ignored, the stored one is untouched.
    await putOk(page, 38, { shipping_method: 'pickup', delivery_slot: 'bogus', store_chain: 'forged', pickup_note: '到店' });
    const after = await formValues(page, 38);
    expect(after).toMatchObject({ shipping_method: 'pickup', store_chain: 'seven', delivery_slot: null, pickup_note: '到店' });

    // In the browser the hidden branch's required field does not stop a save either.
    await openItem(page, 38);
    await expect(combo(page, '配送時段')).toHaveCount(0);
    await expect(combo(page, '取貨超商')).toHaveCount(0);
    expect((await save(page, 38)).ok()).toBe(true);
    expect((await formValues(page, 38)).store_chain).toBe('seven');
  });

  test('a draft typed into a branch and then hidden is discarded on save', async ({ page }) => {
    await putOk(page, 38, { ...EMPTY });
    await openItem(page, 38);
    await pickOption(page, '運送方式', '宅配到府');
    await pickOption(page, '配送時段', '下午（12–17 時）');
    await pickOption(page, '運送方式', '超商取貨');
    await pickOption(page, '取貨超商', '全家');
    await expect(combo(page, '配送時段')).toHaveCount(0);
    expect((await save(page, 38)).ok()).toBe(true);
    expect(await formValues(page, 38)).toMatchObject({ shipping_method: 'store', store_chain: 'family', delivery_slot: null });
  });

  test('table rows: two rows on different branches, forged hidden cell ignored, stored one kept', async ({ page }) => {
    await putOk(page, 38, {
      ...EMPTY,
      size_chart: [row('a', { size: 'S', fit: 'loose', ease: '下擺寬' }), row('b', { size: 'M', fit: 'loose', ease: '舊說明' })],
    });
    // Row b switches to 標準 and a forged 寬鬆說明 comes with it.
    await putOk(page, 38, {
      size_chart: [row('a', { size: 'S', fit: 'loose', ease: '下擺寬' }), row('b', { size: 'M', fit: 'regular', ease: 'forged' })],
    });
    const rows = (await formValues(page, 38)).size_chart as Record<string, unknown>[];
    expect(rows.map((r) => [r.size, r.fit, r.ease])).toEqual([['S', 'loose', '下擺寬'], ['M', 'regular', '舊說明']]);

    await openItem(page, 38);
    await expect(box(page, '寬鬆說明')).toHaveCount(1);
    await expect(box(page, '寬鬆說明')).toHaveValue('下擺寬');

    // 寬鬆說明 is required only where it is visible: a regular row with it empty saves, a loose one does not.
    await putOk(page, 38, {
      size_chart: [row('a', { size: 'S', fit: 'loose', ease: '下擺寬' }), row('b', { size: 'M', fit: 'regular', ease: null })],
    });
    const refused = await putValues(page, 38, {
      size_chart: [row('a', { size: 'S', fit: 'loose', ease: '' }), row('b', { size: 'M', fit: 'regular', ease: null })],
    });
    expect(refused.status()).toBe(422);
    expect(Object.keys((await refused.json()).errors)).toEqual(['size_chart.0.ease']);
    const refusedSecond = await putValues(page, 38, {
      size_chart: [row('a', { size: 'S', fit: 'regular', ease: null }), row('b', { size: 'M', fit: 'loose', ease: null })],
    });
    expect(refusedSecond.status()).toBe(422);
    expect(Object.keys((await refusedSecond.json()).errors)).toEqual(['size_chart.1.ease']);
  });
});

test('Review Focus 3: tree canonical value, a parent id expands to its leaves and an unknown id is refused', async ({ page }) => {
  await putOk(page, 37, { ...EMPTY, related_categories: ['2'] });
  expect((await formValues(page, 37)).related_categories).toEqual(['3', '4']);
  await putOk(page, 37, { related_categories: ['10', '3', '1', '6'] });
  // Depth-first order, parents expanded to leaves.
  expect((await formValues(page, 37)).related_categories).toEqual(['3', '4', '5', '7', '8', '10']);
  const unknown = await putValues(page, 37, { related_categories: ['3', '99'] });
  expect(unknown.status()).toBe(422);
  expect(Object.keys((await unknown.json()).errors)).toEqual(['related_categories']);
  expect((await formValues(page, 37)).related_categories).toEqual(['3', '4', '5', '7', '8', '10']);

  await putOk(page, 37, { related_categories: ['3'] });
  await openItem(page, 37);
  await page.getByRole('button', { name: '全部展開' }).click();
  // Mixed parents are announced as "mixed"; a full parent as checked.
  await expect(node(page, '餐具')).toHaveAttribute('aria-checked', 'mixed');
  await expect(node(page, '廚房用品')).toHaveAttribute('aria-checked', 'mixed');
  await expect(node(page, '居家布品')).toHaveAttribute('aria-checked', 'false');
  await node(page, '刀叉匙').click();
  await expect(node(page, '餐具')).toHaveAttribute('aria-checked', 'true');
});

test.describe('Review Focus 6: list limits', () => {
  test('501 items, a 300-character item, blanks and non-strings by direct POST', async ({ page }) => {
    await putOk(page, 37, { ...EMPTY, selling_points: ['a'] });
    const many = await putValues(page, 37, { selling_points: Array.from({ length: 501 }, (_, i) => `x${i}`) });
    expect(many.status()).toBe(422);
    expect(Object.keys((await many.json()).errors)).toEqual(['selling_points']);

    // The field's own max (6) is the stricter limit in this form.
    const seven = await putValues(page, 37, { selling_points: ['1', '2', '3', '4', '5', '6', '7'] });
    expect(seven.status()).toBe(422);

    const long = await putValues(page, 37, { selling_points: ['ok', 'x'.repeat(300)] });
    expect(long.status()).toBe(422);
    expect(Object.keys((await long.json()).errors)).toEqual(['selling_points.1']);

    for (const bad of [[1], [{}], 'text', { 0: 'a' }, [['a']]]) {
      const response = await putValues(page, 37, { selling_points: bad });
      expect(response.status(), JSON.stringify(bad)).toBe(422);
    }

    await putOk(page, 37, { selling_points: ['', '  ', 'a'] });
    expect((await formValues(page, 37)).selling_points).toEqual(['a']);
    expect((await formValues(page, 37)).selling_points).not.toContain('');
  });

  test('the form drops a blank item before saving', async ({ page }) => {
    await putOk(page, 37, { ...EMPTY, selling_points: ['保留'] });
    await openItem(page, 37);
    await page.getByRole('button', { name: '新增 賣點', exact: true }).click();
    await box(page, '賣點 2').fill('    ');
    expect((await save(page, 37)).ok()).toBe(true);
    expect((await formValues(page, 37)).selling_points).toEqual(['保留']);
  });
});

test('Review Focus 5: a collapsed fieldset with an invalid field opens on submit and focuses it', async ({ page }) => {
  await putOk(page, 38, { ...EMPTY, internal_code: 'OK-1', warranty_months: 6 });
  await openItem(page, 38);
  const toggle = page.getByRole('button', { name: '進階設定', exact: true });
  await expect(toggle).toHaveAttribute('aria-expanded', 'false');
  await expect(box(page, '保固月數')).toBeHidden();

  // Collapsing again after an edit keeps the value; the invalid value is checked while collapsed.
  await toggle.click();
  await box(page, '保固月數').fill('99');
  await toggle.click();
  await expect(toggle).toHaveAttribute('aria-expanded', 'false');
  const writes: string[] = [];
  page.on('request', (r) => {
    if (r.method() === 'PUT') writes.push(r.url());
  });
  await page.getByRole('button', { name: '儲存', exact: true }).click();
  await expect(toggle).toHaveAttribute('aria-expanded', 'true');
  await expect(box(page, '保固月數')).toBeFocused();
  await expect(box(page, '保固月數')).toHaveAttribute('aria-invalid', 'true');
  await expect(box(page, '保固月數')).toHaveValue('99');
  expect(writes).toEqual([]);

  // Fixed and collapsed again, the value is still saved.
  await box(page, '保固月數').fill('36');
  await toggle.click();
  await expect(toggle).toHaveAttribute('aria-expanded', 'false');
  expect((await save(page, 38)).ok()).toBe(true);
  expect((await formValues(page, 38)).warranty_months).toBe(36);

  // The same rule from the server for a direct request (the browser check above blocks it before any request).
  await putOk(page, 38, { warranty_months: 6 });
  const refused = await putValues(page, 38, { warranty_months: 99 });
  expect(refused.status()).toBe(422);
  expect(Object.keys((await refused.json()).errors)).toEqual(['warranty_months']);
});

test.describe('Review Focus 4: table layout at 390 px', () => {
  test('six columns become stacked cards without page scroll; errors stay next to the cell; focus follows add and remove', async ({ page }) => {
    await page.setViewportSize({ width: 390, height: 900 });
    await putOk(page, 34, { ...EMPTY, size_chart: [row('a', { size: 'S', chest: 90, length: 60, shoulder: 38, fit: 'regular' }), row('b', { size: 'M', chest: 96, length: 64, shoulder: 40, fit: 'loose', ease: '寬' })] });
    await openItem(page, 34);
    expect(await noPageScroll(page)).toBe(true);
    // A card per row: every cell is fully inside the viewport, one under the other.
    const sizes = page.locator('input[id$="size_chart.0.size"], input[id$="size_chart.1.size"]');
    await expect(sizes).toHaveCount(2);
    const first = await box(page, '尺寸').first().boundingBox();
    const chest = await box(page, '胸圍').first().boundingBox();
    expect(first && chest && chest.y > first.y).toBe(true);
    for (const control of await page.locator('[id*="size_chart.0."]').all()) {
      const b = await control.boundingBox();
      expect(b).not.toBeNull();
      expect((b?.x ?? 0) + (b?.width ?? 0)).toBeLessThanOrEqual(390);
    }

    // An empty required cell reports next to that cell, not in a far-away summary only.
    await box(page, '尺寸').first().fill('');
    await page.getByRole('button', { name: '儲存', exact: true }).click();
    const cell = box(page, '尺寸').first();
    await expect(cell).toHaveAttribute('aria-invalid', 'true');
    const described = await cell.getAttribute('aria-describedby');
    expect(described).toBeTruthy();
    await expect(page.locator(`[id="${described}"]`)).toBeVisible();
    // The cell's own aria-describedby resolves to the error element, inside the same row card.
    const errorEl = page.locator(`[id="${described}"]`);
    await expect(errorEl).not.toHaveText('');
    expect(await errorEl.evaluate((el, id) => el.closest('[data-field-layout]') === document.getElementById(id)?.closest('[data-field-layout]'), (await cell.getAttribute('id')) ?? '')).toBe(true);
    await cell.fill('S');

    // Add: focus stays on the add button (a new row is appended below the cards); remove: it stays on a sensible control in the card list.
    await page.getByRole('button', { name: '新增 尺寸表', exact: true }).click();
    await expect(page.locator('input[id$="size_chart.2.size"]')).toHaveCount(1);
    await expect(page.getByRole('button', { name: '新增 尺寸表', exact: true })).toBeFocused();
    // Moving row 1 (尺寸 S) down keeps focus on that moved row (the client focuses the row element itself).
    await page.getByRole('button', { name: '下移 尺寸表 1', exact: true }).click();
    const focusedRowSize = () => page.evaluate(() => {
      const el = document.activeElement;
      return el?.tagName === 'TR' ? (el.querySelector('input[id$=".size"]') as HTMLInputElement | null)?.value ?? '' : `not a row: ${el?.tagName}`;
    });
    await expect.poll(focusedRowSize).toBe('S');
    // Removing the new blank third row leaves focus on a row of the list, not on the page body.
    await page.getByRole('button', { name: '移除 尺寸表 3', exact: true }).click();
    await expect(page.locator('input[id$="size_chart.2.size"]')).toHaveCount(0);
    await expect.poll(() => page.evaluate(() => document.activeElement?.closest('[data-field-path="size_chart"]') !== null)).toBe(true);
    expect(await noPageScroll(page)).toBe(true);
  });
});

test.describe('Review Focus 7: autocomplete', () => {
  test('free text is saved as typed, blank is null, suggestions are offered', async ({ page }) => {
    await putOk(page, 37, { ...EMPTY, brand: '舊品牌' });
    await openItem(page, 37);
    const input = combo(page, '品牌');
    await input.fill('森');
    await expect((await brandOptions(page)).filter({ hasText: '森野工房' })).toBeVisible();
    await input.fill('完全沒有的品牌');
    await expect(input).toHaveAttribute('aria-expanded', 'false');
    expect((await save(page, 37)).ok()).toBe(true);
    expect((await formValues(page, 37)).brand).toBe('完全沒有的品牌');
    await openItem(page, 37);
    await combo(page, '品牌').fill('');
    expect((await save(page, 37)).ok()).toBe(true);
    expect((await formValues(page, 37)).brand).toBeNull();
  });

  test('Enter during an IME composition neither picks a suggestion nor submits', async ({ page }) => {
    await putOk(page, 37, { ...EMPTY });
    await openItem(page, 37);
    const input = combo(page, '品牌');
    await input.click();
    await input.pressSequentially('工');
    await expect((await brandOptions(page)).first()).toBeVisible();
    await page.keyboard.press('ArrowDown');
    const writes: string[] = [];
    page.on('request', (r) => {
      if (['PUT', 'POST'].includes(r.method())) writes.push(r.url());
    });
    const typed = await input.inputValue();
    const cdp = await page.context().newCDPSession(page);
    await cdp.send('Input.imeSetComposition', { text: 'ㄍㄨㄥ', selectionStart: 3, selectionEnd: 3 });
    await page.keyboard.press('Enter');
    await expect(input).toHaveValue(`${typed}ㄍㄨㄥ`);
    await cdp.send('Input.insertText', { text: '房' });
    await expect(input).toHaveValue(`${typed}房`);
    // Nothing was written by the composing Enter (a Brume form never submits on Enter, so this is also the
    // case for a plain Enter). The positive control is the same key outside a composition: it picks the suggestion.
    expect(writes).toEqual([]);
    await input.fill('森');
    await expect((await brandOptions(page)).filter({ hasText: '森野工房' })).toBeVisible();
    await page.keyboard.press('ArrowDown');
    await page.keyboard.press('Enter');
    await expect(input).toHaveValue('森野工房');
    expect(writes).toEqual([]);
  });
});

test('direct POST of a wrong-shape or oversized value is refused on its own key only', async ({ page }) => {
  await putOk(page, 37, { ...EMPTY });
  const before = await formValues(page, 37);
  const cases: { label: string; values: Record<string, unknown>; keys: string[] }[] = [
    { label: 'keyValue as object', values: { specs: { a: 'b' } }, keys: ['specs'] },
    { label: 'keyValue over 20 pairs', values: { specs: Array.from({ length: 21 }, (_, i) => ({ key: `k${i}`, value: 'v' })) }, keys: ['specs'] },
    { label: 'tree as string', values: { related_categories: 'x' }, keys: ['related_categories'] },
    { label: 'badges unknown option', values: { badges: ['nope'] }, keys: ['badges.0'] },
    // An invalid source keeps its branches conservatively active, so their required fields report too.
    { label: 'shipping unknown option', values: { shipping_method: 'drone' }, keys: ['delivery_slot', 'shipping_method', 'store_chain'] },
    { label: 'table cell too long', values: { size_chart: [row('a', { size: 'x'.repeat(11), fit: 'regular' })] }, keys: ['size_chart.0.size'] },
    { label: 'table row missing its required cell', values: { size_chart: [row('a', { size: '', fit: 'regular' })] }, keys: ['size_chart.0.size'] },
    { label: 'brand over 100', values: { brand: 'b'.repeat(101) }, keys: ['brand'] },
  ];
  for (const c of cases) {
    const response = await putValues(page, 37, c.values);
    expect(response.status(), c.label).toBe(422);
    expect(Object.keys((await response.json()).errors).sort(), c.label).toEqual(c.keys);
  }
  expect(await formValues(page, 37)).toEqual(before);
});

test('the structural section passes axe, with the autocomplete and a select open', async ({ page }) => {
  await openItem(page, 1);
  await expect(page.locator('#nprogress')).toHaveCount(0);
  await page.getByRole('button', { name: '全部展開' }).click();
  await page.getByRole('button', { name: '進階設定', exact: true }).click();
  const audit = async () => {
    // Marked through the DOM, not by role: an open select popup hides the rest of the page from the accessibility tree.
    await page.evaluate((title) => {
      const heading = [...document.querySelectorAll('h2')].find((h) => h.textContent === title);
      heading?.closest('section')?.setAttribute('data-axe-target', '');
    }, SECTION);
    const { violations } = await new AxeBuilder({ page }).include('[data-axe-target]').include('[role="listbox"]:not([data-pane])').analyze();
    expect(violations.map((v) => ({ id: v.id, nodes: v.nodes.map((n) => n.target.join(' ')) }))).toEqual([]);
  };
  await audit();
  await combo(page, '品牌').click();
  await combo(page, '品牌').fill('工');
  await expect((await brandOptions(page)).first()).toBeVisible();
  await audit();
  await page.keyboard.press('Escape');
  await combo(page, '運送方式').click();
  await expect(page.getByRole('option', { name: '超商取貨', exact: true })).toBeVisible();
  await audit();
});

for (const scheme of ['light', 'dark'] as const) {
  for (const width of scheme === 'light' ? [1440] : [390]) {
    test(`structural section ${scheme} ${width}: screenshot`, async ({ page }) => {
      await useScheme(page, scheme);
      await page.setViewportSize({ width, height: 900 });
      await openItem(page, 1);
      await page.getByRole('button', { name: '全部展開' }).click();
      await page.evaluate(() => document.fonts.ready);
      expect(await noPageScroll(page)).toBe(true);
      await section(page).scrollIntoViewIfNeeded();
      await expect(section(page)).toHaveScreenshot(`fields-5-structural-${scheme}-${width}.png`, { animations: 'disabled' });
    });
  }
}
