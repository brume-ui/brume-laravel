import { expect, test as base, type Locator, type Page } from '@playwright/test';
import AxeBuilder from '@axe-core/playwright';
import { login, useScheme } from './support';

// Markdown and map in the Markdown 與地圖 section of Grid 示範. Items 1-3 keep their seed (screenshots
// and axe read item 1, the empty point is item 3); items 44, 45 and 46 are written here, and every test
// first puts the columns it checks into a known state through the API, so reruns are idempotent.
// Nothing leaves the origin: the workbench serves the map tiles itself in e2e mode (a fixed PNG, see
// WorkbenchServiceProvider::useFakeMapServices); the tile route here records them and can block them; and
// the workbench geocoder is the fake one (BRUME_FAKE_GEOCODER=1 in serve.sh). Linux baselines are
// generated in CI. Real Google Maps is not covered (it needs a key).

const SECTION = 'Markdown 與地圖';
const TILE_PATH = '**/admin/_demo/tile/**';
const TILE_PNG = Buffer.from(
  'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==',
  'base64',
);
const COORDINATE = /^-?\d+(\.\d{1,7})?$/;

const test = base.extend<{ net: { tiles: string[]; mode: { current: 'png' | 'abort' } } }>({
  net: [
    async ({ page, baseURL }, use) => {
      const tiles: string[] = [];
      const external: string[] = [];
      const mode: { current: 'png' | 'abort' } = { current: 'png' };
      // Any other origin is recorded and aborted, never contacted (no external host is allowed at all).
      const origin = new URL(baseURL ?? '').origin;
      await page.route(
        (url) => url.origin !== origin && !/^(data|blob|about):/.test(url.protocol),
        (route) => {
          external.push(route.request().url());
          return route.abort('blockedbyclient');
        },
      );
      await page.route(TILE_PATH, (route) => {
        tiles.push(route.request().url());
        return mode.current === 'abort'
          ? route.abort('failed')
          : route.fulfill({ status: 200, contentType: 'image/png', headers: { 'cache-control': 'no-store' }, body: TILE_PNG });
      });
      await use({ tiles, mode });
      expect(external, 'requests left the origin').toEqual([]);
    },
    { auto: true },
  ],
});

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
const noPageScroll = (page: Page) => page.evaluate(() => document.documentElement.scrollWidth <= innerWidth);
const EMPTY = { description_md: null, store: { lat: '', lng: '' } };

/** The markdown editor of the section: text area and preview (located by path, as the textarea hides on narrow screens). */
function editor(page: Page) {
  const root = page.locator('[data-field-path="description_md"] .br-markdown-editor');
  return { root, text: root.locator('textarea'), preview: root.locator('.br-markdown') };
}
/** Narrow layouts show 編輯 and 預覽 as tabs; wide ones show both side by side (no tabs). */
async function showTab(page: Page, name: '編輯' | '預覽') {
  const tab = editor(page).root.getByRole('tab', { name, exact: true });
  if ((await tab.count()) > 0) await tab.click();
}
function mapField(page: Page) {
  const group = page.getByRole('group', { name: '門市位置', exact: true });
  const region = group.getByRole('region', { name: '地圖：門市位置' });
  return {
    group,
    region,
    marker: region.locator('.leaflet-marker-icon'),
    lat: group.getByRole('textbox', { name: '緯度', exact: true }),
    lng: group.getByRole('textbox', { name: '經度', exact: true }),
    search: group.getByRole('combobox', { name: '搜尋地點' }),
    searchButton: group.getByRole('button', { name: '搜尋', exact: true }),
    status: group.getByRole('status'),
  };
}
const mapReady = (region: Locator) => expect(region.locator('.leaflet-tile-loaded').first()).toBeAttached();

const HOSTILE = [
  '<script>window.__xss = 1</script>',
  '',
  '<img src=x onerror="window.__xss = 1">',
  '',
  '[惡意連結](javascript:alert(1))',
  '',
  '![惡意圖片](data:text/html,<script>window.__xss=1</script>)',
  '',
  '<vbscript:msgbox(1)>',
  '',
  '[實體編碼連結](&#106;avascript&#58;alert(1))',
  '',
  '[正常連結](https://example.test/ok)',
  '',
  '結尾',
].join('\n');

/** The rendered DOM below `root` carries no executable markup and no unsafe URL. */
async function expectInert(root: Locator) {
  const found = await root.evaluate((el) => ({
    executable: el.querySelectorAll('script, iframe, object, embed, style, form').length,
    handlers: [...el.querySelectorAll('*')].flatMap((node) => node.getAttributeNames().filter((name) => /^on/i.test(name))),
    urls: [...el.querySelectorAll('[href], [src], [action], [formaction]')].map((node) => node.getAttribute('href') ?? node.getAttribute('src') ?? ''),
    anchors: [...el.querySelectorAll('a[href]')].map((a) => ({ rel: a.getAttribute('rel'), target: a.getAttribute('target') })),
    xss: (window as unknown as { __xss?: number }).__xss ?? null,
  }));
  expect(found.executable).toBe(0);
  expect(found.handlers).toEqual([]);
  for (const url of found.urls) expect(url, 'unsafe URL kept').not.toMatch(/^[\s\p{Cc}]*(javascript|vbscript|data):/iu);
  for (const a of found.anchors) expect(a).toEqual({ rel: 'noopener noreferrer', target: '_blank' });
  expect(found.xss).toBeNull();
}

test('the seeded document and points are shown: GFM table and task list, trailing zeros dropped', async ({ page }) => {
  await openItem(page, 1);
  const { preview } = editor(page);
  await showTab(page, '預覽');
  await expect(preview.locator('h2')).toHaveText('霧島手作馬克杯');
  await expect(preview.locator('table')).toHaveCount(1);
  await expect(preview.locator('input[type="checkbox"]')).toHaveCount(3);
  await expect(preview.locator('del')).toHaveText('舊款釉色已停產');
  const store = mapField(page);
  await mapReady(store.region);
  await expect(store.lat).toHaveValue('25.0339');
  await expect(store.lng).toHaveValue('121.5645');
  await expect(store.marker).toHaveCount(1);

  await openItem(page, 3);
  await showTab(page, '編輯');
  await expect(editor(page).text).toHaveValue('');
  await expect(mapField(page).lat).toHaveValue('');
  await expect(mapField(page).marker).toHaveCount(0);
});

test('both fields are saved on an item and reloaded', async ({ page }) => {
  await putOk(page, 44, EMPTY);
  await openItem(page, 44);
  const { text, preview } = editor(page);
  await text.fill('## 新品\r\n\r\n| 名稱 | 價格 |\r\n| --- | --- |\r\n| 杯 | 300 |\r\n\r\n- [ ] 待辦');
  await showTab(page, '預覽');
  await expect(preview.locator('h2')).toHaveText('新品');
  await expect(preview.locator('table')).toHaveCount(1);
  const store = mapField(page);
  await mapReady(store.region);
  await store.lat.fill('25.060');
  await store.lng.fill('121.50');
  await expect.poll(() => store.marker.count()).toBe(1);
  expect((await save(page, 44)).ok()).toBe(true);

  // Stored normalised (LF) and as plain numbers: the text is untouched, the point has no trailing zero.
  const stored = await formValues(page, 44);
  expect(stored.description_md).toBe('## 新品\n\n| 名稱 | 價格 |\n| --- | --- |\n| 杯 | 300 |\n\n- [ ] 待辦');
  expect(stored.store).toEqual({ lat: '25.06', lng: '121.5' });

  await openItem(page, 44);
  await showTab(page, '預覽');
  await expect(editor(page).preview.locator('table')).toHaveCount(1);
  await expect(mapField(page).lat).toHaveValue('25.06');
  await expect(mapField(page).lng).toHaveValue('121.5');

  // Clearing both stores null; the editor text cleared to whitespace stores null too.
  await showTab(page, '編輯');
  await editor(page).text.fill('  \n ');
  await mapField(page).lat.fill('');
  await mapField(page).lng.fill('');
  expect((await save(page, 44)).ok()).toBe(true);
  expect(await formValues(page, 44)).toMatchObject({ description_md: null, store: null });
});

test('hostile Markdown renders as inert text in the preview, after a reload, and is stored unchanged', async ({ page }) => {
  await putOk(page, 45, EMPTY);
  await openItem(page, 45);
  const { text, preview } = editor(page);
  await text.fill(HOSTILE);
  await showTab(page, '預覽');
  await expect(preview.locator('a[href="https://example.test/ok"]')).toBeVisible();
  await expectInert(preview);
  await expect(preview).toContainText('<script>window.__xss = 1</script>');
  await expect(preview).toContainText('<img src=x onerror=');
  expect((await save(page, 45)).ok()).toBe(true);
  expect((await formValues(page, 45)).description_md).toBe(HOSTILE);

  await openItem(page, 45);
  await showTab(page, '編輯');
  await expect(editor(page).text).toHaveValue(HOSTILE);
  await showTab(page, '預覽');
  await expectInert(editor(page).preview);
});

test('an image uploaded into the Markdown editor is inserted at the caret and saved', async ({ page }) => {
  await putOk(page, 45, EMPTY);
  await openItem(page, 45);
  const { text, root } = editor(page);
  await text.fill('');
  await text.focus();
  await page.keyboard.type('前文後文');
  await page.keyboard.press('ArrowLeft');
  await page.keyboard.press('ArrowLeft');
  const upload = page.waitForResponse((r) => r.url().includes('/_brume/') && r.url().includes('upload') && r.request().method() === 'POST');
  const chooser = page.waitForEvent('filechooser');
  await root.getByRole('button', { name: '插入圖片' }).click();
  await (await chooser).setFiles({ name: 'tea shop.png', mimeType: 'image/png', buffer: TILE_PNG });
  expect((await upload).status(), 'upload status').toBe(200);
  await expect(text).toHaveValue(/^前文!\[tea shop\]\([^)\s]+\)後文$/);
  expect((await save(page, 45)).ok()).toBe(true);
  expect(String((await formValues(page, 45)).description_md)).toMatch(/^前文!\[tea shop\]\(\/[^)\s]+\)後文$/);
});

test('a search result sets the point; search runs only on Enter or the button', async ({ page }) => {
  await putOk(page, 44, EMPTY);
  await openItem(page, 44);
  const store = mapField(page);
  await mapReady(store.region);
  const searches: string[] = [];
  page.on('request', (r) => {
    if (new URL(r.url()).pathname.endsWith('/_brume/geocode')) searches.push(r.url());
  });
  await store.search.click();
  await store.search.pressSequentially('西門');
  await expect(store.group.getByRole('listbox')).toHaveCount(0);
  expect(searches).toHaveLength(0);
  await store.search.press('Enter');
  await expect(store.group.getByRole('option')).toHaveCount(3);
  expect(searches).toHaveLength(1);
  await store.group.getByRole('option', { name: /西門町/ }).click();
  await expect(store.lat).toHaveValue('25.0421');
  await expect(store.lng).toHaveValue('121.5081');
  await expect(store.marker).toHaveCount(1);
  expect((await save(page, 44)).ok()).toBe(true);
  expect((await formValues(page, 44)).store).toEqual({ lat: '25.0421', lng: '121.5081' });
});

test('geocoder answers (no result, 429, 502) show a notice and the inputs still work', async ({ page }) => {
  await putOk(page, 44, EMPTY);
  await openItem(page, 44);
  const store = mapField(page);
  await mapReady(store.region);
  const cases: [string, string][] = [
    ['查無此地', '找不到符合的地點。'],
    ['太頻繁', '搜尋太頻繁，請稍後再試。'],
    ['上游故障', '搜尋失敗，請稍後再試。'],
  ];
  for (const [query, message] of cases) {
    await store.search.fill(query);
    await store.search.press('Enter');
    await expect(store.status.filter({ hasText: message })).toBeVisible();
    await expect(store.group.getByRole('listbox')).toHaveCount(0);
  }
  await store.lat.fill('25.1');
  await store.lng.fill('121.6');
  expect((await save(page, 44)).ok()).toBe(true);
  expect((await formValues(page, 44)).store).toEqual({ lat: '25.1', lng: '121.6' });
});

test('blocked tiles show a notice and the inputs still accept and save a point', async ({ page, net }) => {
  net.mode.current = 'abort';
  await putOk(page, 44, EMPTY);
  await openItem(page, 44);
  const store = mapField(page);
  await expect(store.group.getByRole('status').filter({ hasText: '地圖圖磚載入失敗，仍可直接輸入座標。' })).toBeVisible();
  await store.lat.fill('25.2');
  await store.lng.fill('121.7');
  expect((await save(page, 44)).ok()).toBe(true);
  expect((await formValues(page, 44)).store).toEqual({ lat: '25.2', lng: '121.7' });
});

test('a direct POST of bad Markdown or map values is a 422 on the right path and writes nothing', async ({ page }) => {
  await putOk(page, 46, { description_md: 'before', store: { lat: '25.5', lng: '121.5' } });
  const before = await formValues(page, 46);
  const cases: { label: string; values: Record<string, unknown>; keys: string[] }[] = [
    { label: 'lat out of range, lng missing', values: { store: { lat: '91' } }, keys: ['store.lat', 'store.lng'] },
    { label: 'lat out of range', values: { store: { lat: '91', lng: '121' } }, keys: ['store.lat'] },
    { label: 'lng out of range', values: { store: { lat: '25', lng: '-180.0000001' } }, keys: ['store.lng'] },
    { label: 'lng blank', values: { store: { lat: '25.03', lng: '' } }, keys: ['store.lng'] },
    { label: 'exponent', values: { store: { lat: '1e2', lng: '121' } }, keys: ['store.lat'] },
    { label: 'eight fraction digits', values: { store: { lat: '25.12345678', lng: '121' } }, keys: ['store.lat'] },
    { label: 'number instead of string', values: { store: { lat: 25, lng: '121' } }, keys: ['store.lat'] },
    { label: 'array member', values: { store: { lat: ['25'], lng: '121' } }, keys: ['store.lat'] },
    { label: 'a string for the point', values: { store: '25,121' }, keys: ['store'] },
    { label: 'a list for the point', values: { store: [25, 121] }, keys: ['store'] },
    { label: 'a number for the point', values: { store: 25 }, keys: ['store'] },
    { label: 'Markdown over 65,535 code points', values: { description_md: '😀'.repeat(65536) }, keys: ['description_md'] },
    { label: 'Markdown that is not a string', values: { description_md: ['x'] }, keys: ['description_md'] },
  ];
  for (const c of cases) {
    const response = await putValues(page, 46, c.values);
    expect(response.status(), c.label).toBe(422);
    expect(Object.keys((await response.json()).errors).sort(), c.label).toEqual(c.keys);
  }
  expect(await formValues(page, 46)).toEqual(before);

  // 65,535 astral code points are accepted as they are.
  const exact = '😀'.repeat(65535);
  await putOk(page, 46, { description_md: exact });
  expect((await formValues(page, 46)).description_md).toBe(exact);

  // CRLF counts as one character once normalised: 32,768 astral characters joined by 32,767 CRLFs is exactly
  // 65,535 code points (accepted, stored with \n); one more character is 65,536 (422).
  const crlf = (count: number) => Array.from({ length: count }, () => '😀').join('\r\n');
  await putOk(page, 46, { description_md: crlf(32768) });
  const stored = String((await formValues(page, 46)).description_md);
  expect(stored).toBe(Array.from({ length: 32768 }, () => '😀').join('\n'));
  expect([...stored].length).toBe(65535);
  const over = await putValues(page, 46, { description_md: crlf(32769) });
  expect(over.status()).toBe(422);
  expect(Object.keys((await over.json()).errors)).toEqual(['description_md']);
  expect((await formValues(page, 46)).description_md).toBe(stored);
  await putOk(page, 46, { description_md: before.description_md, store: before.store });
});

test('picking a point and pressing 清除 leaves the form clean against its loaded baseline', async ({ page }) => {
  await openItem(page, 3);
  const store = mapField(page);
  await mapReady(store.region);
  const dirty = page.getByText('有未儲存的變更');
  await expect(dirty).toHaveCount(0);
  await store.lat.fill('25.1');
  await store.lng.fill('121.6');
  await expect(dirty).toBeVisible();
  await store.group.getByRole('button', { name: '清除', exact: true }).click();
  await expect(store.lat).toHaveValue('');
  await expect(store.lng).toHaveValue('');
  await expect(dirty).toHaveCount(0);
});

test('the Markdown and map section passes axe', async ({ page }) => {
  await openItem(page, 1);
  await mapReady(mapField(page).region);
  await expect(page.locator('#nprogress')).toHaveCount(0);
  await page.evaluate(() => document.getAnimations().length && Promise.all(document.getAnimations().map((a) => a.finished.catch(() => undefined))));
  await page.evaluate((title) => {
    const heading = [...document.querySelectorAll('h2')].find((h) => h.textContent === title);
    heading?.closest('section')?.setAttribute('data-axe-target', '');
  }, SECTION);
  const { violations } = await new AxeBuilder({ page }).include('[data-axe-target]').analyze();
  expect(violations.map((v) => ({ id: v.id, nodes: v.nodes.map((n) => n.target.join(' ')) }))).toEqual([]);
});

for (const scheme of ['light', 'dark'] as const) {
  for (const width of scheme === 'light' ? [1440] : [390]) {
    test(`markdown and map section ${scheme} ${width}: screenshot`, async ({ page }) => {
      await useScheme(page, scheme);
      await page.setViewportSize({ width, height: 900 });
      await openItem(page, 1);
      await mapReady(mapField(page).region);
      await page.evaluate(() => document.fonts.ready);
      expect(await noPageScroll(page)).toBe(true);
      await section(page).scrollIntoViewIfNeeded();
      await expect(section(page)).toHaveScreenshot(`fields-6-markdown-map-${scheme}-${width}.png`, { animations: 'disabled' });
    });
  }
}
