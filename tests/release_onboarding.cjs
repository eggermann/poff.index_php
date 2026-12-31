const fs = require('node:fs');
const path = require('node:path');
const assert = require('node:assert/strict');
const { chromium } = require('playwright');
const { url, root, password, mother } = JSON.parse(fs.readFileSync(0, 'utf8'));

async function firstWork(page) {
  const editor = url + '?edit=true';
  await page.goto(editor, { waitUntil: 'networkidle' });
  const el = selector => page.locator(selector);
  async function checkLocked() {
    await el('#editAuthPassword').waitFor();
    assert.equal(await el('#editSessionStatus').textContent(), 'Editor login');
    assert.equal(await el('#navList [data-layout-path], #navList [data-nav-action], #navList [data-hidden="true"], #inlineEditForm').count(), 0);
    assert(!await el('#editAddWork').isVisible());
    assert(!await el('#editJumpToSection').isVisible());
    const nav = await page.request.get(url + '?ajax=nav&path=&edit=true');
    assert.equal(nav.status(), 200);
    assert.doesNotMatch(await nav.text(), /data-layout-path|data-nav-action|data-hidden="true"/);
  }
  await checkLocked();
  await el('#editAuthPassword').fill('incorrect disposable password');
  const refused = page.waitForResponse(r => new URL(r.url()).searchParams.get('edit') === 'auth' && r.request().method() === 'POST');
  await el('#editAuthSubmit').click();
  assert.equal((await refused).status(), 403);
  await checkLocked();
  await el('#editAuthPassword').fill(password);
  await el('#editAuthSubmit').click();
  await el('#inlineEditForm').waitFor({ state: 'attached' });
  assert.equal(await el('#editSessionStatus').textContent(), 'Als Editor angemeldet');
  assert(await el('#editActionsMenu.is-authenticated').isVisible());
  await el('#navList [data-layout-path=".layout"]').waitFor();
  assert(await el('#editActionsMenuToggle').evaluate(el => getComputedStyle(el).backgroundImage.includes('rgb(6, 95, 70)')));
  if (!await el('#editAddWork').isVisible()) await el('#editActionsMenuToggle').click();
  await el('#editAddWork').click();
  await el('#edit-upload-files').setInputFiles({
    name: 'Hello.md', mimeType: 'text/markdown', buffer: Buffer.from('# Original\n'),
  });
  const upload = page.waitForResponse(r => r.request().method() === 'POST' &&
    new URL(r.url()).searchParams.get('edit') === 'upload');
  await el('#editUploadSubmit').click();
  const response = await upload;
  const saved = await response.json();
  if (!response.ok() || saved.error) throw new Error('Upload HTTP ' + response.status() + ' ' + (saved.error || ''));
  await el('#editUploadDialog').waitFor({ state: 'hidden' });
  const read = () => fs.readFileSync(path.join(root, 'Hello.md'), 'utf8').trim();
  assert.equal(read(), '# Original');
  const id = async () => {
    const exportData = await page.request.get(url + '?mcp=1&route=export-content');
    const data = await exportData.json();
    return data.items.find(item => item.name === 'Hello.md').workId;
  };
  const original = await id();
  assert(original);
  console.log('Fresh Node: editor bootstrap, login and Markdown upload passed.');
  async function converters() {
    await page.goto(editor, { waitUntil: 'networkidle' });
    await page.goto(editor + '#/Hello.md', { waitUntil: 'networkidle' });
    await el('#inlineEditForm select[name=work_type] option:checked').filter({ hasText: /markdown/i }).waitFor({ state: 'attached' });
    if (!await el('#editLoadLocalConverters').isVisible()) await page.getByText('Converter node', { exact: true }).click();
  }
  await converters();
  page.once('dialog', dialog => dialog.accept('convert-text-editor'));
  await el('#editCreateConverter').click();
  await page.waitForURL(u => u.hash.includes('convert-text-editor'));
  await converters();
  await el('#editLoadLocalConverters').click();
  await el('#edit-converter-id').selectOption({ label: 'Convert Text Editor' });
  await el('[data-poff-text-editor-fallback]').fill('# Published');
  await el('[data-markdown-body] h1').filter({ hasText: 'Published' }).waitFor();
  assert.equal(read(), '# Original');
  page.on('dialog', dialog => dialog.accept());
  const result = page.waitForResponse(r => new URL(r.url()).searchParams.get('route') === 'save-converted-work');
  await el('#editConvertWork').click();
  assert.equal((await result).status(), 200);
  assert.equal(read(), '# Published');
  assert.equal(await id(), original);
  if (!await el('#editToggle').isVisible()) await el('#editActionsMenuToggle').click();
  await Promise.all([page.waitForURL(u => !u.searchParams.has('edit')), el('#editToggle').click()]);
  assert.equal((await page.request.get(url + '?edit=config&path=')).status(), 403);
  await page.goto(editor, { waitUntil: 'networkidle' });
  await checkLocked();
  console.log('Guest, failed login, green authenticated menu and logout passed.');
  await page.goto(url + '?view=1&file=Hello.md', { waitUntil: 'networkidle' });
  await page.getByRole('heading', { name: 'Published' }).first().waitFor();
  console.log('Local Converter installed, preview, Save and stable Work ID passed.');
}

async function layouts(page) {
  for (const width of [390, 1280]) {
    await page.setViewportSize({ width, height: 850 });
    for (const [folder, layout] of [['', 'press'], ['file-system', 'files'], ['bubble-world', 'bubbles']]) {
      const res = await page.goto(url + '?view=1&path=' + folder, { waitUntil: 'networkidle' });
      assert.equal(res.status(), 200);
      const main = page.locator('main.mother-' + layout);
      await main.waitFor();
      assert(await main.locator('a:visible').count() >= 2);
      const overflow = await page.evaluate(() => document.documentElement.scrollWidth - innerWidth);
      assert(overflow <= 1, layout + ' overflow ' + overflow + 'px at ' + width);
      if (layout === 'press') {
        assert.equal(await main.locator('h1').innerText(), 'Mother');
        const download = main.locator('a[download="index.php"]:visible');
        assert.equal(await download.getAttribute('href'),
          'https://github.com/eggermann/poff.index_php/releases/download/v1.0.1/index.php');
      }
      if (layout === 'bubbles') {
        await main.locator('canvas').waitFor();
        await main.getByRole('button', { name: 'Dive in' }).click();
      }
      if (process.env.POFF_RELEASE_SCREENSHOTS) {
        await page.screenshot({ path: path.join(process.env.POFF_RELEASE_SCREENSHOTS, layout + '-' + width + '.png') });
      }
      const link = main.locator('a[href*="file="]:visible').first();
      await link.click();
      await page.locator('main.mother-' + layout).waitFor();
      assert(new URL(page.url()).searchParams.get('file'));
      console.log(layout + ' at ' + width + 'px: layout and file navigation passed.');
    }
  }
}

(async () => {
  const browser = await chromium.launch({ channel: process.env.POFF_BROWSER_CHANNEL });
  try {
    const page = await browser.newPage();
    page.setDefaultTimeout(8000);
    const errors = [];
    page.on('pageerror', e => errors.push(e.name));
    await page.route('**/*', route => new URL(route.request().url()).origin === new URL(url).origin
      ? route.continue() : route.abort());
    await (mother ? layouts(page) : firstWork(page));
    assert.deepEqual(errors, []);
  } finally {
    await browser.close();
  }
})().catch(error => {
  console.error(error.message.replaceAll(password || 'UNSET', '[redacted]').slice(0, 300));
  process.exitCode = 1;
});
