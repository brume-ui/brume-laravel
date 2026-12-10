import { expect, test, type Locator, type Page } from '@playwright/test';
import { axeViolations, login, useScheme } from './support';

// 合作申請 (/admin/partner-applications): the step form demo. Four steps, 公司資料 only for 企業, drafts on. Every test
// starts from the three seeded applications and no drafts (/admin/_demo/partner-applications/reset); the stored rows and
// the draft count are read back through /admin/_demo/partner-applications/raw. Runs after `operation-log`, before
// `precompiled`.

const LIST = '/admin/partner-applications';
const CREATE = `${LIST}/create`;
/** The seeded 企業 application (PartnerApplicationSeeder) and its taken 統一編號. */
const SEEDED = { email: 'rain@example.test', company: '晨曦文創有限公司', taxId: '24681357' };

const txt = (name: string, text: string) => ({ name, mimeType: 'text/plain', buffer: Buffer.from(text) });

async function xsrf(page: Page): Promise<Record<string, string>> {
  const token = decodeURIComponent((await page.context().cookies()).find((c) => c.name === 'XSRF-TOKEN')?.value ?? '');
  return { 'X-XSRF-TOKEN': token, Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' };
}

async function demo(page: Page, path: string, data?: Record<string, string>): Promise<void> {
  const response = await page.request.post(`/admin/_demo/partner-applications/${path}`, { headers: await xsrf(page), data });
  expect(response.status()).toBe(200);
}

type Stored = { record: Record<string, unknown> | null; drafts: number };
async function stored(page: Page, email: string): Promise<Stored> {
  const response = await page.request.get(`/admin/_demo/partner-applications/raw?email=${encodeURIComponent(email)}`, {
    headers: { Accept: 'application/json' },
  });
  expect(response.status()).toBe(200);
  return (await response.json()) as Stored;
}

test.beforeEach(async ({ page }) => {
  await login(page);
  await demo(page, 'reset');
});

test.afterAll(async ({ browser }) => {
  const context = await browser.newContext({ baseURL: test.info().project.use.baseURL });
  const page = await context.newPage();
  await login(page);
  await demo(page, 'reset');
  await context.close();
});

const textbox = (page: Page, name: string) => page.getByRole('textbox', { name, exact: true });
const button = (page: Page, name: string | RegExp) =>
  page.getByRole('button', typeof name === 'string' ? { name, exact: true } : { name });
/** The current step in the stepper (the wide row; the compact line is hidden from `sm` up). */
const currentStep = (page: Page) => page.locator('ol [aria-current="step"]:visible');
const stepper = (page: Page) => page.locator('ol:has([aria-current="step"]):visible');
const focusedHeading = (page: Page) => page.locator('[data-form-section]:focus');
const fieldError = (page: Page, text: string) => page.getByRole('main').getByText(text, { exact: true }).first();

async function expectStep(page: Page, title: string): Promise<void> {
  await expect(currentStep(page)).toHaveText(new RegExp(`^\\d?${title}`));
  await expect(focusedHeading(page)).toContainText(title);
}

async function next(page: Page): Promise<void> {
  await button(page, '下一步').click();
}

async function openCreate(page: Page): Promise<void> {
  await page.goto(CREATE);
  await expect(page.getByRole('heading', { name: '新增合作申請', exact: true })).toBeVisible();
}

async function fillApplicant(page: Page, type: '個人' | '企業', name: string, email: string): Promise<void> {
  await page.getByRole('radio', { name: type, exact: true }).check();
  await textbox(page, '名稱').fill(name);
  await textbox(page, 'Email').fill(email);
}

async function addContact(page: Page, name: string, phone: string): Promise<void> {
  await button(page, '新增 聯絡人').click();
  await textbox(page, '姓名').last().fill(name);
  await page.getByRole('textbox', { name: '電話', exact: true }).last().fill(phone);
}

/** The password inputs (their labels carry the required mark, so they are matched by prefix). */
const passwordField = (page: Page, name: '登入密碼' | '確認密碼') => page.getByLabel(new RegExp(`^${name}`));

async function fillPasswords(page: Page, password = 'partner5678', confirmation = password): Promise<void> {
  await passwordField(page, '登入密碼').fill(password);
  await passwordField(page, '確認密碼').fill(confirmation);
}

/** The edit page of the seeded 企業 application (ids move on with every reset). */
async function openSeededEdit(page: Page): Promise<void> {
  const id = (await stored(page, SEEDED.email)).record!.id;
  await page.goto(`${LIST}/${id}/edit`);
  await expect(page.getByRole('heading', { name: '編輯合作申請', exact: true })).toBeVisible();
}

function saved(page: Page, method: 'POST' | 'PUT') {
  return page.waitForResponse(
    (r) => /\/admin\/partner-applications(\/\d+)?$/.test(new URL(r.url()).pathname) && r.request().method() === method,
  );
}

async function submit(page: Page, method: 'POST' | 'PUT' = 'POST'): Promise<number> {
  const response = saved(page, method);
  await button(page, /^儲存/).click();
  return (await response).status();
}

test('the list\'s 新增 opens the create page, not a modal', async ({ page }) => {
  await page.goto(LIST);
  await expect(page.getByRole('heading', { name: '合作申請', exact: true })).toBeVisible();
  await page.getByRole('main').getByRole('link', { name: /^新增/ }).or(page.getByRole('main').getByRole('button', { name: /^新增/ })).first().click();
  await expect(page).toHaveURL(new RegExp(`${CREATE}$`));
  await expect(page.getByRole('dialog')).toHaveCount(0);
  await expect(page.getByRole('heading', { name: '新增合作申請', exact: true })).toBeVisible();
  await expect(currentStep(page)).toContainText('申請類型');
  // Create mode: no submit button before the last step.
  await expect(button(page, /^儲存/)).toHaveCount(0);
  await expect(button(page, '上一步')).toHaveCount(0);
  await expect(button(page, '存草稿')).toBeVisible();
});

test('企業 goes through every step; a taken 統一編號 is stopped on 公司資料', async ({ page }) => {
  await openCreate(page);
  await expect(stepper(page).getByRole('listitem')).toHaveText([/申請類型/, /聯絡人與附件/, /帳號設定/]);
  await fillApplicant(page, '企業', '黃曉風', 'wind@example.test');
  await expect(stepper(page).getByRole('listitem')).toHaveText([/申請類型/, /公司資料/, /聯絡人與附件/, /帳號設定/]);
  await next(page);
  await expectStep(page, '公司資料');

  await textbox(page, '公司名稱').fill('微風工作室有限公司');
  await textbox(page, '統一編號').fill('1234');
  await next(page);
  await expect(fieldError(page, '統一編號必須是 8 位數字。')).toBeVisible();
  await expect(currentStep(page)).toContainText('公司資料');
  await expect(textbox(page, '統一編號')).toBeFocused();

  // The server's check: the seeded application already has this 統一編號.
  await textbox(page, '統一編號').fill(SEEDED.taxId);
  const check = page.waitForResponse((r) => new URL(r.url()).pathname === `${LIST}/_brume/step`);
  await next(page);
  expect((await check).status()).toBe(422);
  await expect(fieldError(page, '統一編號已經有人使用。')).toBeVisible();
  await expect(currentStep(page)).toContainText('公司資料');
  await expect(stepper(page).locator('li[data-error="true"]')).toHaveText([/公司資料/]);

  await textbox(page, '統一編號').fill('11223344');
  await next(page);
  await expectStep(page, '聯絡人與附件');
  await addContact(page, '黃曉風', '02-2765-4321');
  await next(page);
  await expectStep(page, '帳號設定');
  await expect(button(page, '下一步')).toHaveCount(0);

  await fillPasswords(page, 'partner5678', 'partner0000');
  expect(await submit(page)).toBe(422);
  await expect(fieldError(page, '兩次輸入的密碼不一致。')).toBeVisible();
  await expect(passwordField(page, '確認密碼')).toBeFocused();
  await passwordField(page, '確認密碼').fill('partner5678');
  expect(await submit(page)).toBeLessThan(400);
  await expect(page).toHaveURL(new RegExp(`${LIST}$`));

  const { record, drafts } = await stored(page, 'wind@example.test');
  expect(record).toMatchObject({ type: 'company', name: '黃曉風', company_name: '微風工作室有限公司', tax_id: '11223344' });
  expect(record!.contacts).toEqual([expect.objectContaining({ name: '黃曉風', phone: '02-2765-4321' })]);
  expect(String(record!.password)).toMatch(/^\$2y\$/);
  expect(drafts).toBe(0);
});

// KNOWN UI BUG (@brume-ui 0.1.0-alpha.42, renderer use-steps.ts): after the server's step check answers 422, focus is
// moved to the first errored field while the step controls are still disabled for the check (FormControls is a
// disabled, inert fieldset while `checking`), so the browser ignores it and focus stays on 下一步. A client-rule failure
// and a final-submit 422 do move focus (asserted above and below). test.fail keeps the suite green until the fix; once
// the renderer focuses after `checking` ends this test fails, and the annotation must go.
test('after the server\'s step 422 the errored field has focus', async ({ page }) => {
  test.fail(true, 'brume-ui alpha.42: focusFirstError runs while the step fieldset is disabled/inert');
  await openCreate(page);
  await fillApplicant(page, '企業', '黃曉風', 'wind@example.test');
  await next(page);
  await expectStep(page, '公司資料');
  await textbox(page, '公司名稱').fill('微風工作室有限公司');
  await textbox(page, '統一編號').fill(SEEDED.taxId);
  const check = page.waitForResponse((r) => new URL(r.url()).pathname === `${LIST}/_brume/step`);
  await next(page);
  expect((await check).status()).toBe(422);
  await expect(fieldError(page, '統一編號已經有人使用。')).toBeVisible();
  await expect(textbox(page, '統一編號')).toBeFocused({ timeout: 2000 });
});

test('個人 skips 公司資料 and is saved without company values', async ({ page }) => {
  await openCreate(page);
  await fillApplicant(page, '個人', '鄭小山', 'hill@example.test');
  await next(page);
  await expectStep(page, '聯絡人與附件');
  await expect(stepper(page).getByRole('listitem')).toHaveCount(3);
  await next(page);
  await expectStep(page, '帳號設定');
  await fillPasswords(page);
  expect(await submit(page)).toBeLessThan(400);

  const { record } = await stored(page, 'hill@example.test');
  expect(record).toMatchObject({ type: 'person', name: '鄭小山', company_name: null, tax_id: null });
});

test('a draft saved on step 3 with a file resumes on step 3 with the file; submitting archives it and drops the draft', async ({ page }) => {
  await openCreate(page);
  await fillApplicant(page, '個人', '許晴', 'sunny@example.test');
  await next(page);
  await expectStep(page, '聯絡人與附件');
  await addContact(page, '許晴', '0922-123-456');
  await page.getByRole('group', { name: '附件', exact: true }).locator('input[type=file]').setInputFiles(txt('partner-note.txt', '合作提案說明（示範）'));
  await expect(page.getByText('上傳中…', { exact: true })).toHaveCount(0);
  await expect(page.locator('li[data-upload-key]')).toContainText('partner-note.txt');

  const draftSave = page.waitForResponse((r) => new URL(r.url()).pathname === `${LIST}/_brume/draft` && r.request().method() === 'PUT');
  await button(page, '存草稿').click();
  expect((await draftSave).status()).toBe(200);
  await expect(page.getByText('草稿已儲存', { exact: true })).toBeVisible();
  expect((await stored(page, 'sunny@example.test')).drafts).toBe(1);

  // The saved values are the dirty guard's baseline: the reload is not held up.
  await page.reload();
  await expect(page.getByText(/^你在 .+ 存了一份草稿$/)).toBeVisible();
  await expect(page.getByText('密碼欄位不會存進草稿，請重新輸入。', { exact: true })).toBeVisible();
  await expect(currentStep(page)).toContainText('申請類型');
  await button(page, '繼續填寫').click();
  await expectStep(page, '聯絡人與附件');
  await expect(page.locator('li[data-upload-key]')).toContainText('partner-note.txt');
  await expect(textbox(page, '姓名')).toHaveValue('許晴');
  await expect(page.getByText(/^你在 .+ 存了一份草稿$/)).toHaveCount(0);

  await next(page);
  await expectStep(page, '帳號設定');
  await fillPasswords(page);
  expect(await submit(page)).toBeLessThan(400);

  const { record, drafts } = await stored(page, 'sunny@example.test');
  expect(record).toMatchObject({ name: '許晴', type: 'person' });
  expect(String(record!.attachment)).toMatch(/^partner-applications\/.+/);
  expect(drafts).toBe(0);
  await openCreate(page);
  await expect(page.getByText(/^你在 .+ 存了一份草稿$/)).toHaveCount(0);
});

test('捨棄草稿 forgets the draft', async ({ page }) => {
  await openCreate(page);
  await fillApplicant(page, '企業', '葉知秋', 'autumn@example.test');
  // 下一步 saves the draft by itself.
  const autosave = page.waitForResponse((r) => new URL(r.url()).pathname === `${LIST}/_brume/draft` && r.request().method() === 'PUT');
  await next(page);
  expect((await autosave).status()).toBe(200);
  await expectStep(page, '公司資料');
  expect((await stored(page, 'autumn@example.test')).drafts).toBe(1);

  await page.reload();
  await expect(page.getByText(/^你在 .+ 存了一份草稿$/)).toBeVisible();
  const discard = page.waitForResponse((r) => new URL(r.url()).pathname === `${LIST}/_brume/draft` && r.request().method() === 'DELETE');
  await button(page, '捨棄草稿').click();
  expect((await discard).status()).toBe(204);
  await expect(page.getByText(/^你在 .+ 存了一份草稿$/)).toHaveCount(0);
  await expect(textbox(page, '名稱')).toHaveValue('');
  expect((await stored(page, 'autumn@example.test')).drafts).toBe(0);
  await page.reload();
  await expect(page.getByRole('heading', { name: '新增合作申請', exact: true })).toBeVisible();
  await expect(page.getByText(/^你在 .+ 存了一份草稿$/)).toHaveCount(0);
});

test('editing a 企業 application as 個人 keeps the stored company values', async ({ page }) => {
  await openSeededEdit(page);
  // Edit mode: every step is reachable and the submit button is on every step.
  await expect(stepper(page).getByRole('button')).toHaveCount(4);
  await expect(button(page, /^儲存/)).toBeVisible();
  await expect(page.getByRole('radio', { name: '企業', exact: true })).toBeChecked();

  await stepper(page).getByRole('button', { name: /公司資料/ }).click();
  await expectStep(page, '公司資料');
  await textbox(page, '公司名稱').fill('不該寫入的公司');
  await stepper(page).getByRole('button', { name: /申請類型/ }).click();
  await page.getByRole('radio', { name: '個人', exact: true }).check();
  await expect(stepper(page).getByRole('listitem')).toHaveCount(3);
  expect(await submit(page, 'PUT')).toBeLessThan(400);

  const { record } = await stored(page, SEEDED.email);
  expect(record).toMatchObject({ type: 'person', company_name: SEEDED.company, tax_id: SEEDED.taxId });
});

test('the edit page jumps straight to 帳號設定 and saves', async ({ page }) => {
  await openSeededEdit(page);
  await stepper(page).getByRole('button', { name: /帳號設定/ }).click();
  await expectStep(page, '帳號設定');
  // Passwords are optional on edit: empty keeps the stored hash.
  const before = (await stored(page, SEEDED.email)).record!.password;
  expect(await submit(page, 'PUT')).toBeLessThan(400);
  const { record } = await stored(page, SEEDED.email);
  expect(record).toMatchObject({ type: 'company', company_name: SEEDED.company, tax_id: SEEDED.taxId });
  expect(record!.password).toBe(before);
});

test('a final 422 on an earlier step jumps back to it and marks it (Review Focus 5)', async ({ page }) => {
  await openCreate(page);
  await fillApplicant(page, '企業', '馮一帆', 'sail@example.test');
  await next(page);
  await textbox(page, '公司名稱').fill('一帆風順有限公司');
  await textbox(page, '統一編號').fill('55667788');
  await next(page);
  await expectStep(page, '聯絡人與附件');
  await next(page);
  await expectStep(page, '帳號設定');
  await fillPasswords(page);

  // Someone else takes the 統一編號 after the step check passed.
  await demo(page, 'claim-tax-id', { tax_id: '55667788' });
  expect(await submit(page)).toBe(422);
  await expect(currentStep(page)).toContainText('公司資料');
  await expect(stepper(page).locator('li[data-error="true"]')).toHaveText([/公司資料/]);
  await expect(textbox(page, '統一編號')).toBeFocused();
  await expect(fieldError(page, '統一編號已經有人使用。')).toBeVisible();
  // The values stay.
  await expect(textbox(page, '公司名稱')).toHaveValue('一帆風順有限公司');
  expect((await stored(page, 'sail@example.test')).record).toBeNull();
});

test('the whole flow with the keyboard only', async ({ page }) => {
  await openCreate(page);
  const tab = () => page.keyboard.press('Tab');
  /** Tabs forward until `target` has focus (a step's description or a field's help may come first). */
  const tabTo = async (target: Locator) => {
    for (let i = 0; i < 8 && !(await target.evaluate((el) => el === document.activeElement)); i++) await tab();
    await expect(target).toBeFocused();
  };
  // Start on the first radio (the only use of a locator to place focus), then keyboard only.
  await page.getByRole('radio', { name: '個人', exact: true }).focus();
  await page.keyboard.press('ArrowRight');
  await expect(page.getByRole('radio', { name: '企業', exact: true })).toBeChecked();
  await tabTo(textbox(page, '名稱'));
  await page.keyboard.type('鍵盤測試');
  await tabTo(textbox(page, 'Email'));
  await page.keyboard.type('keys@example.test');
  await page.keyboard.press('Control+Enter');
  await expectStep(page, '公司資料');

  await tabTo(textbox(page, '公司名稱'));
  await page.keyboard.type('按鍵有限公司');
  await tabTo(textbox(page, '統一編號'));
  await page.keyboard.type('87654321');
  await page.keyboard.press('Control+Enter');
  await expectStep(page, '聯絡人與附件');

  await tabTo(button(page, '新增 聯絡人'));
  await page.keyboard.press('Enter');
  // The new row sits above the add button, which keeps focus: go back to its first field.
  for (let i = 0; i < 8 && !(await textbox(page, '姓名').evaluate((el) => el === document.activeElement)); i++) {
    await page.keyboard.press('Shift+Tab');
  }
  await expect(textbox(page, '姓名')).toBeFocused();
  await page.keyboard.type('按鍵先生');
  await tabTo(page.getByRole('textbox', { name: '電話', exact: true }));
  await page.keyboard.type('02-2222-3333');
  await page.keyboard.press('Control+Enter');
  await expectStep(page, '帳號設定');

  await tabTo(passwordField(page, '登入密碼'));
  await page.keyboard.type('keyboard123');
  await tabTo(passwordField(page, '確認密碼'));
  await page.keyboard.type('keyboard123');
  const response = saved(page, 'POST');
  await page.keyboard.press('Control+Enter');
  expect((await response).status()).toBeLessThan(400);
  await expect(page).toHaveURL(new RegExp(`${LIST}$`));

  const { record } = await stored(page, 'keys@example.test');
  expect(record).toMatchObject({ type: 'company', name: '鍵盤測試', company_name: '按鍵有限公司', tax_id: '87654321' });
  expect(record!.contacts).toEqual([expect.objectContaining({ name: '按鍵先生', phone: '02-2222-3333' })]);
});

for (const scheme of ['light', 'dark'] as const) {
  for (const width of [1440, 390]) {
    // Screenshots at 1440 light and 390 dark; axe on every combination.
    const shot = (scheme === 'light' && width === 1440) || (scheme === 'dark' && width === 390);
    test(`steps 1 and 3 and the resume banner, ${scheme}, ${width}px: axe${shot ? ', screenshots' : ''}`, async ({ page }) => {
      const errors: string[] = [];
      page.on('pageerror', (error) => errors.push(error.message));
      await useScheme(page, scheme);
      await page.setViewportSize({ width, height: 900 });
      await openCreate(page);
      await page.evaluate(() => document.fonts.ready);
      const compact = width < 640;
      const check = async (name: string, mask: Locator[] = []) => {
        expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(width);
        expect(await axeViolations(page)).toEqual([]);
        if (shot) await expect(page).toHaveScreenshot(`step-form-${name}-${scheme}-${width}.png`, { animations: 'disabled', mask });
      };
      if (compact) await expect(button(page, '第 1／3 步：申請類型')).toBeVisible();
      await check('step-1');

      await fillApplicant(page, '個人', '畫面檢查', 'shot@example.test');
      await next(page);
      if (compact) await expect(button(page, '第 2／3 步：聯絡人與附件')).toBeVisible();
      else await expectStep(page, '聯絡人與附件');
      await addContact(page, '畫面檢查', '02-2000-1000');
      // 下一步 saved a draft; its toast covers the footer on a phone and leaves on a timer.
      await expect(page.getByText('草稿已儲存', { exact: true })).toHaveCount(0, { timeout: 15_000 });
      await check('step-3');

      await page.reload();
      await expect(page.getByText(/^你在 .+ 存了一份草稿$/)).toBeVisible();
      // The saved time changes on every run: masked in the screenshot.
      await check('resume-banner', [page.getByText(/^你在 .+ 存了一份草稿$/)]);
      expect(errors).toEqual([]);
    });
  }
}
