const fs = require('node:fs');
const path = require('node:path');
const assert = require('node:assert/strict');
const { chromium } = require('playwright');
const { password, nodes, sourceUI } = JSON.parse(fs.readFileSync(0, 'utf8'));
assert.equal(typeof sourceUI, 'boolean');
const { consumer, publisher, host } = nodes;
const errors = [];
const sourceRoot = path.join(__dirname, '../src/assets/js');
// Source-only journey. Evaluate sidebar styles in memory, never write assets.
const sidebarCss = sourceUI
  ? require('sass').compile(path.join(sourceRoot, '../scss/partials/_sidebar.scss')).css
  : '';

// Optional integration check for a PHP-only fixture with an older JS bundle.
// Serve reviewed ES modules directly, without writing or rebuilding assets.
async function serveLocal(route, url) {
  if (!sourceUI) return route.continue();
  if (url.pathname.startsWith('/__test_js/')) {
    const name = url.pathname.slice('/__test_js/'.length);
    if (name === 'edit/prompt/shared-work-prompt.json') {
      const data = JSON.parse(fs.readFileSync(path.join(sourceRoot, name), 'utf8'));
      return route.fulfill({ body: 'export default ' + JSON.stringify(data), contentType: 'text/javascript' });
    }
    if (!/^[a-z0-9_/-]+\.js$/i.test(name)) return route.abort();
    const file = fs.realpathSync(path.join(sourceRoot, name));
    if (!file.startsWith(sourceRoot + path.sep)) return route.abort();
    return route.fulfill({ path: file, contentType: 'text/javascript' });
  }
  if (route.request().isNavigationRequest() && url.searchParams.get('edit') === 'true') {
    const response = await route.fetch({ maxRedirects: 0 });
    const html = await response.text();
    const body = html.replace(/\/\* POFF_SCRIPT_START \*\/[\s\S]*?\/\* POFF_SCRIPT_END \*\//,
      '</script><script type="module" src="/__test_js/app.js"></script><script>');
    assert(body !== html, 'Editor script markers missing');
    assert(body.includes('</head>'));
    return route.fulfill({ response, body: body.replace('</head>', () => '<style>' + sidebarCss + '</style></head>') });
  }
  return route.continue();
}
const read = (node, file) => fs.readFileSync(path.join(node.root, file));
const config = node => JSON.parse(read(node, 'poff.config.json'));

async function open(browser, node, suffix = '') {
  const page = await browser.newPage({ serviceWorkers: 'block' });
  page.setDefaultTimeout(8000);
  page.on('pageerror', error => errors.push(error.name));
  await page.route('**/*', async route => {
    const url = new URL(route.request().url());
    if (Object.values(nodes).some(n => new URL(n.url).origin === url.origin)) {
      // No provider discovery or completion requests leave this browser fixture.
      if (url.searchParams.get('edit') === 'models') return route.fulfill({ json: { models: [fixtureModel] } });
      if (url.searchParams.get('edit') === 'prompt') return route.abort();
      return serveLocal(route, url);
    }
    if (url.href === 'http://publisher.example/painting.webp' && route.request().resourceType() === 'image') {
      const bytes = await page.request.get(new URL('painting.webp', publisher.url).href, { maxRedirects: 0 });
      assert.equal(bytes.status(), 200);
      return route.fulfill({ response: bytes });
    }
    if (url.href === address && route.request().isNavigationRequest()) {
      const headers = await route.request().allHeaders();
      assert(!Object.keys(headers).some(k => /^(authorization|cookie|x-poff-.*)$/.test(k)));
      return route.fulfill({ status: 302, headers: { location: publisher.url } });
    }
    return route.abort();
  });
  await page.goto(node.url + suffix, { waitUntil: 'networkidle' });
  return page;
}

async function login(browser, node) {
  const page = await open(browser, node, '?edit=true');
  if (!await page.locator('#editToggle').isVisible()) await page.locator('#editActionsMenuToggle').click();
  if (!await page.locator('#editAuthPassword').isVisible()) await page.locator('#editToggle').click();
  await page.locator('#editAuthPassword').fill(password);
  await page.locator('#editAuthSubmit').click();
  await page.locator('#editAuthPassword').waitFor({ state: 'hidden' });
  await page.locator('#inlineEditForm').waitFor({ state: 'attached' });
  return page;
}

async function action(page, selector, route) {
  const response = page.waitForResponse(r => new URL(r.url()).searchParams.get('route') === route);
  await (typeof selector === 'string' ? page.locator(selector) : selector).click();
  const result = await (await response).json();
  assert(!result.error && result.ok !== false, route + ' failed at ' + selector + ': ' + (result.error || result.status));
  return result;
}

async function add(page) {
  if (!await page.locator('#editAddWork').isVisible()) await page.locator('#editActionsMenuToggle').click();
  await page.locator('#editAddWork').click();
  await page.locator('#editUploadDialog').waitFor();
}

const fixtureModel = 'Test "edition" <sample> & notes';

async function promptScriptReview(browser) {
  const folder = 'script-review';
  const id = 'poff_runtime_script_review';
  const dir = path.join(consumer.root, folder);
  fs.mkdirSync(dir);
  fs.writeFileSync(path.join(dir, 'poff.config.json'), JSON.stringify({ id, title: 'Script review' }));
  const page = await login(browser, consumer);
  const proposed = '// Proposed script\ndocument.documentElement.dataset.review = "draft";';
  const reviewed = 'document.documentElement.dataset.review = "checked";';
  const storedLayout = () => JSON.parse(fs.readFileSync(path.join(dir, 'poff.config.json'))).work.layout;
  await page.route(url => url.searchParams.get('edit') === 'prompt', route => route.fulfill({ json: {
    template: '<main class="review-title">{{title}}</main>',
    css: '.review-title { color: teal; }',
    js: proposed,
  } }));
  await page.goto(consumer.url + '?edit=true#/script-review/.layout', { waitUntil: 'networkidle' });
  await page.locator('#editLayoutPanelForm').waitFor({ state: 'attached' });
  if (await page.locator('#promptLayerOpen').isVisible()) await page.locator('#promptLayerOpen').click();
  const save = async selector => {
    const [response] = await Promise.all([
      page.waitForResponse(r => new URL(r.url()).searchParams.get('edit') === 'save'),
      page.locator(selector).click(),
    ]);
    const result = await response.json();
    assert(result.saved && result.config?.id === id, 'Layout save failed: ' + (result.error || 'wrong Work'));
    const body = new URLSearchParams(response.request().postData());
    assert.equal(body.get('workId'), id);
    assert.equal(body.get('path'), folder + '/.layout');
    return body;
  };
  await page.locator('#prompt-insert-name').click();
  assert.equal((await page.locator('#prompt-input').inputValue()).trim(), folder);
  await page.locator('#prompt-input').fill('Propose a wrapper and a script for review');
  const initial = await save('#prompt-send');
  assert(!initial.has('layout[js]') && !initial.has('layout[originalJs]'));
  assert.equal(storedLayout().js || '', '');
  assert(!fs.existsSync(path.join(dir, '.layout/script.js')));
  const preview = await open(browser, consumer, '?view=1&path=' + folder);
  await preview.locator('main.review-title').waitFor();
  assert.equal(await preview.locator('html').getAttribute('data-review'), null);
  await preview.close();
  const field = page.locator('#edit-layout-primary-js');
  assert(await field.isVisible() && await field.isEditable(), 'Script review lost on ' + new URL(page.url()).hash);
  assert.equal(await field.inputValue(), proposed);
  await field.fill(reviewed);
  const confirmed = await save('#editLayoutPanelForm button[type=submit]');
  assert.equal(confirmed.get('layout[js]'), reviewed);
  assert.equal(storedLayout().js, reviewed);
  const published = await open(browser, consumer, '?view=1&path=' + folder);
  assert.equal(await published.locator('html').getAttribute('data-review'), 'checked');
  assert.equal(await published.locator('main.review-title').evaluate(el => getComputedStyle(el).color), 'rgb(0, 128, 128)');
  await published.close();
  await page.goto('about:blank');
  await page.goto(consumer.url + '?edit=true#/script-review/.layout', { waitUntil: 'networkidle' });
  if (await page.locator('#promptLayerOpen').isVisible()) await page.locator('#promptLayerOpen').click();
  await page.locator('.prompt-section-messages > summary').click();
  const restored = await save('[data-history-reset-index]');
  assert(!restored.has('layout[js]') && !restored.has('layout[originalJs]'));
  assert.equal(storedLayout().js, reviewed);
  await page.getByRole('button', { name: 'Save layout and JavaScript' }).waitFor();
  assert.equal(await field.inputValue(), proposed);
  assert(await field.isVisible() && await field.isEditable());
  await page.close();
  console.log('Prompt kept layout JavaScript in review until the edited version was saved.');
}

async function reviewImportDestination(browser) {
  const folder = 'import-box';
  const dir = path.join(consumer.root, folder);
  fs.mkdirSync(dir);
  fs.writeFileSync(path.join(dir, 'note.txt'), 'Local file');
  const metadata = path.join(dir, 'poff.config.json');
  const original = 'poff_runtime_import_box';
  fs.writeFileSync(metadata, JSON.stringify({ id: original, title: 'Import box' }));
  const page = await login(browser, consumer);
  await page.goto(consumer.url + '?edit=true#/' + folder + '/note.txt', { waitUntil: 'networkidle' });
  await add(page);
  await page.locator('#edit-upload-source').selectOption('poff');
  const label = page.locator('#editPoffDestinationFolder');
  await label.waitFor();
  assert.equal(await label.textContent(), 'Destination folder · /' + folder);
  await page.locator('#edit-poff-url').fill(address);
  await page.locator('input[name=poff_takeover_mode][value=mount-node]').check();
  const replacement = JSON.stringify({ id: 'poff_runtime_import_replacement', title: 'Replacement' });
  fs.writeFileSync(metadata, replacement);
  const pending = page.waitForResponse(r => new URL(r.url()).searchParams.get('route') === 'import-remote');
  await page.locator('#editUploadSubmit').click();
  const response = await pending;
  const payload = response.request().postDataJSON();
  assert.equal(payload.path, folder);
  assert.equal(payload.destinationWorkId, original);
  assert.match((await response.json()).error || '', /destination moved or changed/);
  await page.locator('#editUploadDialog #editUploadSummary').filter({ hasText: 'destination moved or changed' }).waitFor();
  assert.equal(fs.readFileSync(metadata, 'utf8'), replacement);
  await page.close();
  console.log('Add Work rejected the replaced parent of a selected file.');
}

async function promptReview(browser) {
  const folder = 'prompt-review';
  const id = 'poff_runtime_prompt_review';
  const file = folder + '/poff.config.json';
  const settings = { converter: { engine: 'text-copy', name: 'Original' } };
  fs.mkdirSync(path.join(consumer.root, folder, 'other'), { recursive: true });
  fs.writeFileSync(path.join(consumer.root, file), JSON.stringify({
    id, title: 'Prompt review', work: { type: 'folder', capabilities: settings },
  }));
  const stored = () => JSON.parse(read(consumer, file));
  const page = await login(browser, consumer);
  const saves = [];
  const approvals = [];
  let approve = false;
  page.on('dialog', async dialog => {
    approvals.push(dialog.message());
    if (approve) await dialog.accept();
    else await dialog.dismiss();
  });
  page.on('request', request => {
    if (new URL(request.url()).searchParams.get('edit') === 'save') {
      saves.push(new URLSearchParams(request.postData()));
    }
  });
  let trial = 0;
  const openTarget = async () => {
    const models = page.waitForRequest(r => new URL(r.url()).searchParams.get('edit') === 'models');
    await page.goto(consumer.url + '?edit=true&reviewTrial=' + (++trial) + '#/' + folder, { waitUntil: 'networkidle' });
    const selection = page.locator('#prompt-model-local option:checked').filter({ hasText: fixtureModel });
    await selection.waitFor({ state: 'attached' });
    const auth = !!(await models).headers()['x-poff-editor-auth'];
    const literal = await selection.textContent() === fixtureModel && await selection.getAttribute('value') === fixtureModel;
    assert(auth && literal, 'Model selection failed. Auth header ' + auth + ', literal option ' + literal);
    if (await page.locator('#promptLayerOpen').isVisible()) await page.locator('#promptLayerOpen').click();
  };
  await openTarget();
  const modelRequests = [];
  page.on('request', request => {
    if (new URL(request.url()).searchParams.get('edit') === 'models') {
      const { provider, apiKey } = request.postDataJSON();
      modelRequests.push([provider, apiKey]);
    }
  });
  await page.locator('#promptWindow summary').filter({ hasText: /^Connection$/ }).click();
  const provider = page.locator('#prompt-provider');
  const key = page.locator('#prompt-api-key');
  await provider.selectOption('openai');
  await key.fill('synthetic-first');
  await key.blur();
  await provider.selectOption('gemini');
  assert.equal(await key.inputValue(), '');
  await key.fill('synthetic-second');
  await key.blur();
  await provider.selectOption('openai');
  assert.equal(await key.inputValue(), 'synthetic-first');
  await provider.selectOption('local');
  await page.locator('#prompt-model-local option:checked').filter({ hasText: fixtureModel }).waitFor({ state: 'attached' });
  assert.deepEqual(modelRequests, [
    ['openai', 'synthetic-first'], ['gemini', 'synthetic-second'], ['openai', 'synthetic-first'], ['local', ''],
  ]);
  await page.locator('#prompt-settings-reset').click();
  const proposed = { converter: { engine: 'text-copy', name: 'Edited' } };
  let title = '';
  let hold = null;
  let relationships = [];
  await page.route(url => url.searchParams.get('edit') === 'prompt', async route => {
    const request = route.request();
    const payload = request.postDataJSON();
    if (!request.headers()['x-poff-editor-auth'] || payload.path !== folder || payload.model !== fixtureModel) {
      return route.fulfill({ status: 403, json: { error: 'Missing prompt context' } });
    }
    if (hold) await hold;
    return route.fulfill({ json: {
      template: '<article>{{title}}</article>', title, work: { capabilities: proposed }, relationships,
    } });
  });
  for (approve of [false, true]) {
    await openTarget();
    title = approve ? 'Reviewed settings' : 'Title only';
    await page.locator('#prompt-input').fill('Change title and settings');
    const saved = page.waitForResponse(r => new URL(r.url()).searchParams.get('edit') === 'save');
    await page.locator('#prompt-send').click();
    const result = await (await saved).json();
    assert(result.saved && result.config?.id === id, 'Prompt Save failed: ' + (result.error || 'incorrect Work'));
    assert.equal(saves.at(-1).get('workId'), id);
    assert.equal(stored().title, title);
    assert(stored().promptHistory.some(item => item.role === 'assistant' && item.content === '<article>{{title}}</article>'));
    assert.equal(stored().id, id);
    assert(approvals.at(-1)?.includes('"name": "Edited"'), 'Capability details missing');
    assert.deepEqual(stored().work.capabilities, approve ? proposed : settings);
  }
  assert.equal(approvals.length, 2);
  assert.equal(saves.length, 2);
  await openTarget();
  const cleared = page.waitForResponse(r => new URL(r.url()).searchParams.get('edit') === 'save');
  await page.locator('#prompt-clear').click();
  assert((await (await cleared).json()).saved);
  assert.deepEqual(stored().promptHistory, []);
  assert.equal(saves.at(-1).get('workId'), id);
  assert.deepEqual(stored().work.capabilities, proposed);
  await openTarget();
  title = 'Late reply';
  let release;
  hold = new Promise(resolve => { release = resolve; });
  const sent = page.waitForRequest(r => new URL(r.url()).searchParams.get('edit') === 'prompt');
  const summary = await page.locator('#promptSummary').elementHandle();
  await page.locator('#prompt-input').fill('Reply after I switch folders');
  await page.locator('#prompt-send').click();
  await sent;
  const switchFolder = async () => {
    const changed = page.waitForResponse(r => {
      const q = new URL(r.url()).searchParams;
      return q.get('edit') === 'config' && q.get('path') === 'prompt-review/other';
    });
    await page.evaluate(() => { window.location.hash = '#/prompt-review/other'; });
    await changed;
    await page.locator('#prompt-input:enabled').waitFor({ state: 'attached' });
  };
  await switchFolder();
  release();
  await page.waitForFunction(el => el.textContent.includes('result discarded'), summary);
  assert.equal(saves.length, 3);
  assert.equal(stored().title, 'Reviewed settings');
  assert.deepEqual(stored().promptHistory, []);

  // Even after a successful Save, a late response must not invite the editor
  // to approve a relationship while looking at a different destination.
  await openTarget();
  title = 'Before navigation';
  approve = false;
  relationships = [{ mode: 'mount-node', url: address }];
  const input = await page.locator('#prompt-input').elementHandle();
  let savedOnServer;
  const ready = new Promise(resolve => { savedOnServer = resolve; });
  const resume = new Promise(resolve => { release = resolve; });
  await page.route(url => url.searchParams.get('edit') === 'save', async route => {
    const response = await route.fetch({ maxRedirects: 0 });
    savedOnServer();
    await resume;
    await route.fulfill({ response });
  }, { times: 1 });
  await input.fill('Propose a new connection');
  await page.locator('#prompt-send').click();
  await ready;
  assert.equal(stored().title, title);
  await switchFolder();
  release();
  await page.waitForFunction(el => !el.disabled, input);
  assert.equal(approvals.length, 2, 'Stale relationship confirmation after Save');

  // A replacement at the same path must not receive an approved import.
  await openTarget();
  title = 'Reviewed connection';
  approve = true;
  let replacement;
  await page.route(url => url.searchParams.get('route') === 'import-remote', async route => {
    replacement = { ...stored(), id: 'poff_runtime_replacement', title: 'Different folder' };
    fs.writeFileSync(path.join(consumer.root, file), JSON.stringify(replacement));
    await route.continue();
  }, { times: 1 });
  const imported = page.waitForResponse(r => new URL(r.url()).searchParams.get('route') === 'import-remote');
  await page.locator('#prompt-input').fill('Connect this folder');
  await page.locator('#prompt-send').click();
  const response = await imported;
  const result = await response.json();
  assert(approvals.at(-1)?.includes(address));
  assert.match(result.error || '', /destination moved or changed/);
  assert.equal(response.request().postDataJSON().destinationWorkId, id);
  assert.deepEqual(stored(), replacement);
  await page.close();
  console.log('Prompt saved metadata and only approved capability changes on the selected Work.');
}

async function artist(browser) {
  const page = await login(browser, publisher);
  await add(page);
  const bytes = fs.readFileSync(path.join(__dirname, '../archive/scan-001.webp'));
  await page.locator('#edit-upload-files').setInputFiles({ name: 'painting.webp', mimeType: 'image/webp', buffer: bytes });
  await page.locator('#editUploadSubmit').click();
  await page.locator('#editUploadDialog').waitFor({ state: 'hidden' });
  assert.deepEqual(read(publisher, 'painting.webp'), bytes);
  const guest = await open(browser, publisher, '?view=1&file=painting.webp');
  assert.equal(await guest.locator('img[src$="painting.webp"]').evaluate(img => img.naturalWidth), 32);
  const icon = guest.locator('.poff-default-layout__profile');
  assert(await icon.evaluate(el => el.tagName === 'svg' || el.naturalWidth > 0));
  // Reproduce the reported folder header on a bare installation at phone width.
  await guest.setViewportSize({ width: 425, height: 907 });
  const profileRequests = [];
  guest.on('request', req => {
    if (new URL(req.url()).pathname.endsWith('/poff.profile.jpg')) profileRequests.push(req.url());
  });
  await guest.goto(publisher.url, { waitUntil: 'networkidle' });
  const mark = guest.locator('.poff-default-layout--folder .poff-default-layout__header svg.poff-default-layout__profile');
  await mark.waitFor({ state: 'visible' });
  const bounds = await mark.boundingBox();
  assert(bounds.width > 0 && bounds.height > 0 && bounds.x >= 0 && bounds.x + bounds.width <= 425);
  assert.deepEqual(profileRequests, []);
  await guest.close();
  console.log('Artist uploaded a public, decodable image.');
  return page;
}

async function operator(page) {
  await page.goto(publisher.url + '?edit=true#/story.md', { waitUntil: 'networkidle' });
  await page.getByText('Converter node', { exact: true }).click();
  // A partial local package must fail visibly instead of mixing two releases.
  const partial = path.join(publisher.root, 'worktypes/templates/converter/convert-pageoff-remote-text');
  fs.mkdirSync(partial, { recursive: true });
  page.once('dialog', d => d.accept('convert-pageoff-remote-text'));
  await page.locator('#editCreateConverter').click();
  await page.locator('#editInlineStatus').filter({ hasText: 'Default converter grain is missing' }).waitFor();
  assert(!fs.existsSync(path.join(publisher.root, 'converters/convert-pageoff-remote-text')));
  fs.rmdirSync(partial);
  page.once('dialog', d => d.accept('convert-text-editor'));
  const created = await action(page, '#editCreateConverter', 'create-converter');
  assert.equal(created.folder, 'converters/convert-text-editor');
  await page.waitForURL(url => url.hash.includes('convert-text-editor'));
  assert(fs.existsSync(path.join(publisher.root, created.folder, '.layout/script.js')));
  assert(!fs.existsSync(path.join(publisher.root, created.folder, 'converter.php')));
  assert.equal(created.definition.network.publish, false);
  console.log('Operator installed a local text Converter without publishing it.');
}

async function writer(browser) {
  const page = await login(browser, publisher);
  await page.goto(publisher.url + '?edit=true#/story.md', { waitUntil: 'networkidle' });
  await page.locator('#inlineEditForm select[name=work_type] option:checked').filter({ hasText: /markdown/i }).waitFor({ state: 'attached' });
  await page.getByText('Converter node', { exact: true }).click();
  await page.locator('#editLoadLocalConverters').click();
  await page.locator('#edit-converter-id').selectOption({ label: 'Convert Text Editor' });
  await page.locator('[data-poff-text-editor-fallback]').fill('# Revised story');
  await page.locator('[data-markdown-body] h1').filter({ hasText: 'Revised story' }).waitFor();
  assert.equal(String(read(publisher, 'story.md')).trim(), '# First draft');
  page.on('dialog', d => d.accept());
  await action(page, '#editConvertWork', 'save-converted-work');
  assert.equal(String(read(publisher, 'story.md')).trim(), '# Revised story');
  assert.equal(JSON.parse(read(publisher, '.works/story.md.config.json')).id, 'poff_runtime_story');
  const guest = await open(browser, publisher, '?view=1&file=story.md');
  await guest.getByRole('heading', { name: 'Revised story' }).first().waitFor();
  console.log('Writer previewed Markdown, saved and verified the public result.');
}

const address = 'https://publisher.example/index.php';
const outageFile = path.join(consumer.root, '../outage');
async function reviewLayout(browser) {
  const bytes = fs.readFileSync(path.join(__dirname, '../archive/scan-001.webp'));
  const name = 'layout-demo.webp';
  const meta = '.works/' + name + '.config.json';
  const layout = '.works/' + name + '.layout';
  for (const node of [publisher, consumer]) {
    fs.writeFileSync(path.join(node.root, name), bytes);
    fs.mkdirSync(path.join(node.root, '.works'), { recursive: true });
  }
  fs.writeFileSync(path.join(consumer.root, meta), JSON.stringify({ id: 'poff_local_demo' }));
  const publish = js => fs.writeFileSync(path.join(publisher.root, meta), JSON.stringify({
    id: 'poff_owner_demo', work: { type: 'image', layout: { js, sectionTemplate: '<article>{{title}}</article>' } },
  }));
  publish('/* edition one */');
  const page = await login(browser, consumer);
  await page.goto(consumer.url + '?edit=true#/' + name, { waitUntil: 'networkidle' });
  const input = page.locator('#edit-remote-presentation-url');
  const check = '#editCheckRemotePresentation';
  const approve = page.locator('#editRemotePresentationTrustScript');
  const apply = '#editApplyRemotePresentation';
  const route = 'remote-work-presentation';
  const source = address + '?view=1&file=' + name;
  await input.fill(source);
  await action(page, check, route);
  await approve.check();
  await input.fill(source + '2');
  assert(!await approve.isChecked() && await page.locator(apply).isDisabled());
  await input.fill(source);
  const offer = await action(page, check, route);
  assert.equal(offer.presentation.scriptJs, '/* edition one */');
  assert(await page.locator(apply).isDisabled());
  await approve.check();
  publish('/* edition two */');
  const pending = page.waitForResponse(r => new URL(r.url()).searchParams.get('route') === route);
  await page.locator(apply).click();
  const denied = await pending;
  assert.equal(denied.request().postDataJSON().reviewRevision, offer.reviewRevision);
  assert.equal((await denied.json()).requiresInspection, true);
  await page.locator('#editRemotePresentationOffer').waitFor({ state: 'hidden' });
  assert(!await approve.isChecked());
  assert(!fs.existsSync(path.join(consumer.root, layout)));
  const update = await action(page, check, route);
  assert.equal(update.presentation.scriptJs, '/* edition two */');
  await approve.check();
  assert.equal((await action(page, apply, route)).copied, true);
  assert.equal(String(read(consumer, layout + '/script.js')), update.presentation.scriptJs);
  assert(String(read(consumer, layout + '/template.hbs')).includes('poff-default-layout__header'));
  assert.equal(JSON.parse(read(consumer, meta)).id, 'poff_local_demo');
  assert.deepEqual(read(consumer, name), bytes);
  await page.close();
  console.log('Editor rejected an updated script and copied only the newly reviewed presentation.');
}

async function hostReview(browser) {
  const editor = await login(browser, host);
  const panel = editor.locator('#editHostPanel');
  await panel.locator('summary').first().click();
  await panel.locator('select:enabled').selectOption('CURATED');
  await panel.locator('[data-action=configure]').click();
  await panel.locator('[data-action=issue]:visible').waitFor();
  const submitter = await open(browser, host, '?view=1&path=');
  const form = submitter.locator('[data-host-panel]');
  await form.locator('summary').first().click();
  await form.locator('[data-field=title]').fill('Publisher studio');
  await form.locator('[data-field=url]').fill(address);
  await form.locator('[data-field=nodeId]').fill(publisher.id);
  await form.locator('[data-field=kind]').selectOption('node');
  await form.locator('[data-action=submit]').click();
  const receipt = form.locator('[data-proof] span');
  await receipt.waitFor();
  await form.getByText('Withdraw a pending submission', { exact: true }).click();
  const receiptField = form.locator('[data-field=receipt]');
  await receiptField.fill(await receipt.textContent());
  await form.locator('[data-action=withdraw]').click();
  await form.getByText('Submission withdrawn.', { exact: true }).waitFor();
  assert(!(await receiptField.inputValue()) && !(await receipt.count()), 'Used receipt still displayed');
  await form.locator('[data-action=submit]').click();
  await receipt.waitFor();
  const visitor = await open(browser, host, '?view=1&path=');
  const link = visitor.getByRole('link', { name: /Publisher studio/ });
  assert.equal(await link.count(), 0);
  await curatorReview(browser, panel, visitor, await receipt.textContent());
  await panel.locator('[data-action=inspect]').click();
  await panel.locator('[data-action=approve]').click();
  await panel.locator('[data-action=remove]').waitFor();
  await visitor.reload({ waitUntil: 'networkidle' });
  assert.equal(await link.getAttribute('href'), address);
  console.log('Editor approved a pending Node reference.');
  await link.click();
  await visitor.waitForURL(publisher.url);
  await visitor.getByText('painting.webp', { exact: true }).first().waitFor();
  console.log('Visitor followed a published link to the independent publisher.');
  await nodeStatus(editor, submitter);
}

async function nestedHostReview(browser, parentToken, parentReceipt) {
  const folder = 'Gallery Annex';
  const id = 'poff_runtime_annex';
  const title = 'Annex publisher';
  const dir = path.join(host.root, folder);
  const wrapper = '<main class="annex">{{> works}}</main>';
  fs.mkdirSync(dir);
  fs.writeFileSync(path.join(dir, 'poff.config.json'), JSON.stringify({
    id, work: { layout: { name: 'custom-layout', preset: 'custom', template: wrapper } },
  }));
  const owner = await login(browser, host);
  const lookups = [];
  let initializations = 0;
  owner.on('request', request => {
    const url = new URL(request.url());
    if (url.searchParams.get('edit') === 'auth' && request.method() === 'GET') initializations++;
    if (url.searchParams.get('ajax') === 'resolve') lookups.push(url.searchParams.get('slug'));
  });
  await owner.goto(host.url + '?edit=true#/' + encodeURIComponent(folder), { waitUntil: 'domcontentloaded' });
  const admin = owner.locator(`#editHostPanel[data-path="${folder}"]`);
  await admin.waitFor({ state: 'attached' });
  assert.deepEqual(lookups, [], 'A known Host folder should not be reinterpreted as a slug');
  assert.equal(await admin.getAttribute('data-path'), folder);
  assert.equal(initializations, 1, 'Duplicate editor initialization can replace an open Host panel');
  await admin.locator('summary').first().click();
  await admin.locator('select:enabled').selectOption('CURATED');
  await admin.locator('[data-action=configure]').click();
  await admin.locator('[data-action=issue]:visible').click();
  const token = await admin.locator('[data-proof] span').textContent();
  assert(token && token !== parentToken, 'Expected an independent curator grant');

  const publicUrl = '?view=1&path=' + encodeURIComponent(folder);
  const guest = await open(browser, host, publicUrl);
  const panel = guest.locator('main.annex [data-host-panel]');
  await panel.waitFor();
  assert.equal(await guest.locator('[data-host-panel]').count(), 1, 'Duplicate Host form in custom layout');
  assert.equal(await panel.getAttribute('data-path'), folder);
  assert.equal(await panel.getAttribute('data-host-id'), id);
  await panel.locator('summary').first().click();
  const act = async (operation, expected, credential) => {
    const [response] = await Promise.all([
      guest.waitForResponse(r => new URL(r.url()).searchParams.get('edit') === 'host'
        && r.request().postDataJSON().operation === operation),
      panel.locator('[data-action=' + operation + ']').click(),
    ]);
    const request = response.request();
    const body = request.postDataJSON();
    assert.equal(body.path, folder);
    assert.equal(body.hostId, id);
    const headers = await request.allHeaders();
    assert(!headers.cookie && !headers.authorization && !headers['x-poff-editor-auth'], 'Public panel sent owner credentials');
    const withdraw = operation === 'withdraw';
    assert(headers['x-poff-receipt'] === (withdraw ? credential : undefined), 'Wrong withdrawal credential');
    assert(headers['x-poff-curator'] === (withdraw ? undefined : credential), 'Wrong curator credential');
    assert.equal(response.status(), expected, 'Unexpected nested Host result for ' + operation);
    await guest.locator('main.annex [data-host-panel][aria-busy]').waitFor({ state: 'detached' });
  };
  await panel.locator('[data-field=title]').fill(title);
  await panel.locator('[data-field=url]').fill(address);
  await panel.locator('[data-field=nodeId]').fill(publisher.id);
  await panel.locator('[data-field=kind]').selectOption('node');
  await act('submit', 200);
  const receipt = await panel.locator('[data-proof] span').textContent();
  assert(receipt && receipt !== parentReceipt, 'Expected an independent receipt');
  await panel.getByText('Withdraw a pending submission', { exact: true }).click();
  await panel.locator('[data-field=receipt]').fill(parentReceipt);
  await act('withdraw', 403, parentReceipt);
  await panel.getByText('Curator access', { exact: true }).click();
  const field = panel.locator('[data-field=curator]');
  await field.fill(parentToken);
  await act('inspect', 403, parentToken);
  assert(!(await panel.locator('[data-review]').innerText()), 'Parent curator read the nested queue');
  await field.fill(token);
  await act('inspect', 200, token);
  const review = await panel.locator('[data-review]').innerText();
  assert(review.includes(title) && !review.includes('Publisher studio'), 'Host queues mixed');
  const visitor = await open(browser, host, publicUrl);
  const pendingHtml = await visitor.content();
  assert(![title, receipt, token].some(value => pendingHtml.includes(value)), 'Private queue leaked before approval');
  await act('approve', 200, token);
  await visitor.reload({ waitUntil: 'networkidle' });
  const link = visitor.getByRole('link', { name: title });
  assert.equal(await link.count(), 1, 'A custom wrapper should render the approved link once');
  assert.equal(await link.getAttribute('href'), address);
  assert.equal(await visitor.getByRole('link', { name: 'Publisher studio' }).count(), 0);
  await act('remove', 200, token);
  await visitor.reload({ waitUntil: 'networkidle' });
  assert.equal(await link.count(), 0);
  assert.equal(JSON.parse(read(host, folder + '/poff.config.json')).work.layout.template, wrapper);
  await Promise.all([visitor.close(), guest.close(), owner.close()]);
  console.log('Nested Host kept its custom wrapper and accepted only its own curator and queue.');
}

async function curatorReview(browser, owner, page, parentReceipt) {
  await owner.locator('[data-action=issue]').click();
  const grant = owner.locator('[data-proof] span');
  await grant.waitFor();
  const token = await grant.textContent();
  await nestedHostReview(browser, token, parentReceipt);
  const panel = page.locator('[data-host-panel]');
  await panel.locator('summary').first().click();
  const toggle = panel.getByText('Curator access', { exact: true });
  const field = panel.locator('[data-field=curator]');
  const inspect = panel.locator('[data-action=inspect]');
  const rows = panel.locator('[data-review]');
  await toggle.click();
  await field.fill(token);
  const target = u => u.origin === new URL(host.url).origin && u.searchParams.get('edit') === 'host';
  let held = false;
  await page.route(target, async route => {
    const reply = await route.fetch({ maxRedirects: 0 });
    assert.equal(reply.status(), 200);
    assert((await reply.json()).pending.some(item => item.title === 'Publisher studio'));
    await toggle.click();
    await page.waitForFunction(() => document.querySelector('[data-field=curator]').value === '');
    await toggle.click();
    held = true;
    await route.fulfill({ response: reply });
  }, { times: 1 });
  const delivered = page.waitForResponse(r => target(new URL(r.url())));
  await inspect.click();
  await delivered;
  await page.locator('[data-host-panel][aria-busy]').waitFor({ state: 'detached' });
  assert(held && !(await field.inputValue()) && !(await rows.innerText()), 'Late curator data reappeared');
  await field.fill(token);
  await inspect.click();
  await rows.locator('[data-action=approve]').waitFor();
  await field.fill('');
  assert(!(await rows.innerText()), 'Clearing curator token retained private review');
  await owner.locator('[data-action=revoke]').click();
  await owner.locator('[data-action=revoke]').waitFor({ state: 'detached' });
  assert.equal(await grant.count(), 0, 'Revoked grant still displayed');
  await field.fill(token);
  const denied = page.waitForResponse(r => target(new URL(r.url())));
  await inspect.click();
  assert.equal((await denied).status(), 403);
  assert(!(await rows.innerText()));
  await toggle.click();
  console.log('Closed curator panel discarded delayed review and revoked credentials were denied.');
}

async function nodeStatus(page, visitor) {
  const edge = () => config(host).tree.find(item => item.hostEntryId && item.remoteNodeId === publisher.id);
  const approved = edge();
  assert(approved.externalNode && !approved.remoteWorkId);
  const mount = approved.path;
  const row = page.locator(`a[data-path="${mount}"]`).locator('..');
  const button = row.locator('[data-nav-action="check-reference"]');
  const label = button.locator('.nav-row-action__label');
  const target = u => u.origin === new URL(host.url).origin && u.searchParams.get('route') === 'remote-reference-status';
  const reference = { nodeId: publisher.id, workId: '' };
  const relocated = 'https://relocated.example/index.php';
  const addressFile = '.poff-node-addresses.json';
  assert(!fs.existsSync(path.join(host.root, addressFile)));
  await page.reload({ waitUntil: 'networkidle' });
  // A first editor load can add derived fields such as modifiedAt. Capture
  // the normalized entry and require subsequent checks to leave it intact.
  const entry = edge();
  for (const [key, value] of Object.entries(approved)) assert.deepEqual(entry[key], value, key);
  const origin = row.locator('.nav-reference-source');
  assert.equal(await origin.innerText(), 'Node · No confirmed address');
  const first = await action(page, button, 'remote-reference-status');
  assert.equal(first.status, 'unknown');
  assert.deepEqual(edge(), entry);
  assert(!fs.existsSync(path.join(host.root, addressFile)));
  assert.equal((await sidebarReconnect(page, relocated, publisher, host, mount)).ok, true);
  await row.locator(`a[data-external-folder-url="${relocated}"]`).waitFor();
  await visitor.reload({ waitUntil: 'networkidle' });
  assert.equal(await visitor.getByRole('link', { name: /Publisher studio/ }).getAttribute('href'), relocated);
  assert.equal(await visitor.locator('[data-nav-action="check-reference"]').count(), 0);
  const original = read(host, addressFile);
  const checks = [];
  const probe = async route => {
    const request = route.request();
    const submitted = request.postDataJSON();
    const credential = await request.headerValue('x-poff-editor-auth');
    assert(credential);
    assert.deepEqual(submitted, { path: mount, reference });
    const body = await anonymousProbe(publisher.url + '?ajax=node-identity');
    const reply = editorProbe('reference-status', { ...submitted, mockResponse: { body } }, credential, host);
    assert.deepEqual(reply.requests, [relocated + '?ajax=node-identity']);
    checks.push(reply.result.status);
    await route.fulfill({ json: reply.result });
  };
  await page.route(target, probe);
  const result = await action(page, button, 'remote-reference-status');
  assert.equal(result.status, 'available');
  assert.deepEqual(checks, ['available']);
  await page.unroute(target, probe);
  assert(await label.isVisible(), 'The Node check result is hidden');
  await row.locator('[data-status="available"]:enabled').waitFor();
  assert.equal(await label.innerText(), 'Available');
  assert.equal(await origin.innerText(), 'Node · relocated.example');
  await page.setViewportSize({ width: 425, height: 907 });
  await button.scrollIntoViewIfNeeded();
  for (const text of [origin, label, row.locator('.nav-link__label'), row.locator('.nav-row-action-reconnect .nav-row-action__label')]) {
    assert(await text.isVisible(), 'Remote control text hidden on mobile');
    assert(await text.evaluate(el => {
      const rect = el.getBoundingClientRect();
      const container = el.closest('#appSidebar').getBoundingClientRect();
      return rect.left >= container.left && rect.right <= container.right && el.scrollWidth <= el.clientWidth + 1;
    }), 'Clipped mobile source row: ' + await text.innerText());
  }
  // Model a stale tab by changing only its selection snapshot. Leave the
  // actual Host entry and its local mapping untouched. Use the compiled POST.
  await row.locator('a[data-reference-node]').evaluate((link, id) => link.dataset.referenceNode = id, consumer.id);
  const pending = page.waitForResponse(r => target(new URL(r.url())));
  await button.click();
  const stale = await pending;
  assert.deepEqual(stale.request().postDataJSON(), { path: mount, reference: { nodeId: consumer.id, workId: '' } });
  assert.equal((await stale.json()).staleTarget, true);
  await row.locator('[data-status="unknown"]:enabled').waitFor();
  assert.equal(await label.innerText(), 'Changed');
  assert.deepEqual(read(host, addressFile), original);
  assert.deepEqual(edge(), entry);
  console.log('Host Check used only the manually confirmed Node identity endpoint.');
}

async function verifyRoutes(page, result) {
  const reference = new URLSearchParams({ ajax: 'snapshot', nodeId: publisher.id, workId: result.workId });
  const response = await page.request.get(publisher.url + '?' + reference);
  assert.equal(response.status(), 200);
  assert.match(response.headers()['content-type'], /application\/json/, 'Snapshot must return JSON');
  const snapshot = await response.json();
  assert(snapshot.resolved && snapshot.nodeId === publisher.id && snapshot.workId === result.workId);
  assert.equal(snapshot.kind, 'image');
  assert(snapshot.renderedHtml.includes('painting.webp'));
  reference.set('nodeId', consumer.id);
  assert.equal((await page.request.get(publisher.url + '?' + reference)).status(), 404);
  for (const file of ['.works/private.txt', 'poff.config.json', 'other.php', 'source.txt.bak', '.htaccess']) {
    const denied = await page.request.get(publisher.url + '?ajax=snapshot&file=' + encodeURIComponent(file));
    assert.equal(denied.status(), 400, 'Protected snapshot ' + file);
    assert.equal((await denied.json()).resolved, false);
  }
  console.log('Snapshot bound to publisher and public file identity.');
}

async function navigation(page) {
  const get = query => page.request.get(consumer.url + '?' + query, { maxRedirects: 0 });
  for (const name of ['alias', 'child', '.works']) {
    for (const prefix of ['ajax=nav&', '', 'edit=true&']) {
      assert.equal((await get(prefix + 'path=' + name)).status(), 404, prefix + name);
    }
  }
  assert.equal((await get('ajax=snapshot&file=child/local.txt')).status(), 400);
  assert.equal((await get('view=1&path=child/missing')).status(), 404);
  assert.equal((await get('view=1&remoteMountPath=absent')).status(), 400);
  assert.equal((await get('ajax=nav&path=archive')).status(), 200);
  for (const name of ['child', 'archive']) {
    assert(!fs.existsSync(path.join(consumer.root, name, 'poff.config.json')), 'Navigation wrote ' + name);
  }
  console.log('Navigation stayed inside the Node and did not create folder metadata.');
}

// Exercise the source handler with its existing identity callback. The actual
// compiled publisher supplies its ID, with no exception to public DNS rules.
async function anonymousProbe(url) {
  // The browser's request context shares cookies even across loopback ports.
  const response = await fetch(url, { redirect: 'error', signal: AbortSignal.timeout(5000) });
  assert.equal(response.status, 200);
  return response.json();
}

async function reconnect(url, responder, editor, receiver = consumer) {
  const reported = await anonymousProbe(responder.url + '?ajax=node-identity');
  const args = { nodeId: publisher.id, url, probeNodeId: reported.nodeId };
  return editorProbe('reconnect', args, editor, receiver);
}

function editorProbe(mode, args, editor, receiver = consumer) {
  return JSON.parse(require('node:child_process').execFileSync('php', [
    '-n', '-d', 'session.save_path=' + path.join(receiver.root, '../sessions'),
    path.join(__dirname, 'php_remote_content_routes.php'), mode, receiver.root, '', JSON.stringify(args), '--editor-stdin',
  ], {
    input: editor, timeout: 6000,
    env: {
      PATH: process.env.PATH, POFF_AUTH_STATE_DIR: path.join(receiver.root, '../auth'),
      TMPDIR: path.join(receiver.root, '../tmp'),
    },
  }));
}

// Exercise the real prompt and POST. Only the two reserved HTTPS identities
// use the CLI probe. Invalid schemes go to the unmodified compiled dispatcher.
async function sidebarReconnect(page, url, responder = null, receiver = consumer, mount = 'archive/Exhibit.webp') {
  const row = page.locator(`a[data-path="${mount}"]`).locator('..');
  const button = row.locator('[data-nav-action="reconnect-node"]');
  const isReconnect = u => u.origin === new URL(receiver.url).origin && u.searchParams.get('route') === 'reconnect-node';
  const posts = [];
  const observe = req => { if (isReconnect(new URL(req.url()))) posts.push(req); };
  page.on('request', observe);
  const probe = async route => {
    const request = route.request();
    const submitted = request.postDataJSON();
    const credential = await request.headerValue('x-poff-editor-auth');
    assert(credential, 'Missing editor credential on Reconnect');
    assert.deepEqual(submitted, { nodeId: publisher.id, url });
    const result = await reconnect(submitted.url, responder, credential, receiver);
    await route.fulfill({ json: result });
  };
  if (responder) await page.route(isReconnect, probe);
  const prompt = d => url === null ? d.dismiss() : d.accept('  ' + url + '  ');
  const alerts = [];
  const dialog = async d => {
    if (d.type() === 'prompt') {
      assert.match(d.message(), /HTTPS/);
      assert(d.message().includes(publisher.id));
      await prompt(d);
    } else {
      alerts.push(d.message());
      await d.accept();
    }
  };
  page.on('dialog', dialog);
  try {
    const answer = url === null ? null : page.waitForResponse(r => isReconnect(new URL(r.url())));
    const shown = page.waitForEvent('dialog', d => d.type() === 'prompt');
    await button.click();
    await shown;
    if (!answer) {
      await page.waitForLoadState('networkidle');
      assert.equal(posts.length, 0);
      assert(await button.isEnabled());
      return;
    }
    const reply = await answer;
    const result = await reply.json();
    assert.equal(posts.length, 1);
    assert.equal(posts[0].method(), 'POST');
    assert.deepEqual(posts[0].postDataJSON(), { nodeId: publisher.id, url });
    if (result.ok) {
      await page.waitForLoadState('networkidle');
      assert.equal(alerts.length, 0);
    } else {
      await row.locator('[data-nav-action="reconnect-node"]:enabled').waitFor();
      assert.deepEqual(alerts, [result.error]);
    }
    return result;
  } finally {
    page.off('dialog', dialog);
    page.off('request', observe);
    if (responder) await page.unroute(isReconnect, probe);
  }
}

// Only substitute the publisher lookup. Check the exact address selected by
// the PHP handler, and use an anonymous request to resolve the actual Work.
async function folderStatus(page, path, workId) {
  const target = u => u.origin === new URL(consumer.url).origin && u.searchParams.get('route') === 'remote-reference-status';
  const button = page.locator(`[data-nav-action="check-reference"][data-nav-path="${path}"]`);
  const reference = { nodeId: publisher.id, workId };
  const query = '?' + new URLSearchParams({ ajax: 'resolve', ...reference });
  const requests = [];
  let destination;
  const probe = async route => {
    const request = route.request();
    const credential = await request.headerValue('x-poff-editor-auth');
    assert(credential);
    assert.equal(request.method(), 'POST');
    const submitted = request.postDataJSON();
    assert.deepEqual(submitted, { path, reference });
    const offline = destination === address && fs.existsSync(outageFile);
    const mockResponse = offline ? { ok: false } : {
      body: await anonymousProbe(publisher.url + query),
    };
    const reply = editorProbe('reference-status', { ...submitted, mockResponse }, credential);
    assert.deepEqual(reply.requests, [destination + query]);
    requests.push(reply.result.status);
    await route.fulfill({ json: reply.result });
  };
  await page.route(target, probe);
  await page.reload({ waitUntil: 'networkidle' });
  await button.waitFor();
  assert.equal(requests.length, 0);
  return async (base, expected) => {
    destination = base;
    const count = requests.length;
    await button.click();
    await page.locator(`[data-nav-action="check-reference"][data-nav-path="${path}"][data-status="${expected.toLowerCase()}"]:enabled`).waitFor();
    assert.equal(requests.length, count + 1);
    assert.equal(await button.getAttribute('aria-label'), 'Source status: ' + expected + '. Select to check again.');
    assert.equal(await button.innerText(), expected);
    assert.equal(await button.locator('xpath=ancestor::li[1]').locator('.nav-reference-source').innerText(),
      'Folder · ' + new URL(base).hostname);
    if (base !== address) {
      assert.deepEqual(requests, ['available', 'unavailable', 'available']);
      await page.unroute(target, probe);
      console.log('Manual Folder checks followed the confirmed address through outage and recovery.');
    }
  };
}

async function mountFolder(browser) {
  const page = await login(browser, consumer);
  await add(page);
  await page.locator('#edit-upload-source').selectOption('poff');
  await page.locator('#edit-poff-url').fill(address + '?view=1&path=album');
  await page.locator('input[name=poff_takeover_mode][value=mount]').check();
  const result = await action(page, '#editUploadSubmit', 'import-remote');
  assert(result.mounted && result.nodeId === publisher.id);
  assert.equal(result.workId, 'poff_runtime_album');
  // Finish post-import navigation and its metadata normalization before comparing reads.
  await page.locator('#editUploadDialog').waitFor({ state: 'hidden' });
  await page.reload({ waitUntil: 'networkidle' });
  const prompts = ['archive', 'Summer album'];
  page.on('dialog', d => d.type() === 'prompt' ? d.accept(prompts.shift()) : d.accept());
  const pending = page.waitForResponse(r => new URL(r.url()).searchParams.get('edit') === 'move');
  await page.locator('[data-nav-action="move-target"][data-nav-path="album"]').click();
  const reply = await (await pending).json();
  assert(!reply.error && reply.allowed !== false, 'Folder move failed');
  await page.waitForLoadState('networkidle');
  await page.close();
  assert(!config(consumer).tree.some(item => item.remoteWorkId === result.workId));
  const edge = () => JSON.parse(read(consumer, 'archive/poff.config.json')).tree
    .find(item => item.remoteWorkId === result.workId);
  const mounted = edge();
  assert.equal(mounted.remoteNodeId, publisher.id);
  assert.equal(mounted.name, 'Summer album');
  const mountPath = 'archive/' + mounted.name;
  assert(!fs.existsSync(path.join(consumer.root, mountPath)));
  const visitor = await open(browser, consumer, '?view=1&path=' + encodeURIComponent(mountPath));
  const link = visitor.locator('a[href*="remoteMountPath"]').first();
  const child = new URL(await link.getAttribute('href'), consumer.url);
  assert.equal(child.origin, new URL(consumer.url).origin);
  for (const [key, expected] of Object.entries({
    remoteNodeId: publisher.id, remoteWorkId: 'poff_runtime_spring',
    remoteMountNodeId: publisher.id, remoteMountWorkId: result.workId, remoteMountPath: mountPath,
  })) assert.equal(child.searchParams.get(key), expected, key);
  await link.click();
  await visitor.getByText('program.md', { exact: true }).first().waitFor();
  assert.equal(visitor.url(), child.href);
  for (const [key, value] of Object.entries({ remoteMountWorkId: 'poff_runtime_story', remoteNodeId: host.id, remoteMountPath: 'album' })) {
    const other = new URL(child);
    other.searchParams.set(key, value);
    assert.equal((await visitor.request.get(other.href)).status(), 502);
  }
  console.log('Visitor opened the exported child through the moved local Folder mount.');
  return async available => {
    const response = await visitor.reload({ waitUntil: 'networkidle' });
    assert.equal(response.status(), available ? 200 : 502);
    await visitor.getByText(available ? 'program.md' : 'Remote Folder unavailable', { exact: true }).first().waitFor();
    assert.deepEqual(edge(), mounted);
    assert(!fs.existsSync(path.join(consumer.root, mountPath)));
    if (available) await visitor.close();
  };
}

async function moveReference(browser, page, result) {
  const original = read(publisher, 'painting.webp');
  const metadata = read(publisher, '.works/painting.webp.config.json');
  const work = folder => JSON.parse(read(consumer, folder + 'poff.config.json')).tree
    .find(item => item.remoteWorkId === result.workId);
  await page.goto(consumer.url + '?edit=true', { waitUntil: 'networkidle' });
  const prompts = ['archive', 'Exhibit.webp'];
  const moveDialog = d => d.type() === 'prompt' ? d.accept(prompts.shift()) : d.accept();
  page.on('dialog', moveDialog);
  const edit = async (selector, operation) => {
    const [reply] = await Promise.all([
      page.waitForResponse(r => new URL(r.url()).searchParams.get('edit') === operation),
      page.locator(selector).click({ timeout: 6000 }),
    ]);
    assert(await reply.request().headerValue('x-poff-editor-auth'), 'Editor credential missing');
    const response = await reply.json();
    assert(!response.error && response.allowed !== false, operation + ' failed: ' + String(response.error || response.allowed));
    return response;
  };
  await edit('[data-nav-action="move-target"][data-nav-path="painting.webp"]', 'move');
  page.off('dialog', moveDialog);
  assert.equal(work(''), undefined);
  const moved = work('archive/');
  assert.equal(moved.remoteNodeId, publisher.id);
  assert.equal(moved.name, 'Exhibit.webp');
  assert(!fs.existsSync(path.join(consumer.root, 'archive/Exhibit.webp')));
  assert.equal((await reconnect(address, publisher, '')).ok, false);
  assert.equal((await sidebarReconnect(page, address, publisher)).ok, true);
  const view = async state => {
    const visitor = await open(browser, consumer, '?view=1&file=archive%2FExhibit.webp');
    await visitor.getByText('Source check: ' + state, { exact: true }).waitFor();
    if (state.startsWith('Available')) {
      const image = visitor.locator('.external-work__body--rendered img[src*="painting.webp"]').first();
      assert.equal(await image.evaluate(img => img.naturalWidth), 32, 'Remote Work image did not decode');
    }
    await visitor.close();
  };
  await view('Available for this reference');
  const checkFolder = await mountFolder(browser);
  const status = await folderStatus(page, 'archive/Summer album', 'poff_runtime_album');
  await status(address, 'Available');
  fs.writeFileSync(outageFile, '');
  await status(address, 'Unavailable');
  await checkFolder(false);
  await view('Unavailable');
  assert.deepEqual(work('archive/'), moved);
  const next = 'https://relocated.example/index.php';
  const before = read(consumer, '.poff-node-addresses.json');
  await sidebarReconnect(page, null);
  assert.deepEqual(read(consumer, '.poff-node-addresses.json'), before);
  const insecure = await sidebarReconnect(page, 'http://relocated.example/index.php');
  assert.equal(insecure.ok, false);
  assert.match(insecure.error, /HTTPS/);
  assert.deepEqual(read(consumer, '.poff-node-addresses.json'), before);
  const wrong = await sidebarReconnect(page, next, host);
  assert.equal(wrong.ok, false);
  assert.match(wrong.error, /expected node ID/);
  assert.deepEqual(read(consumer, '.poff-node-addresses.json'), before);
  assert.equal((await sidebarReconnect(page, next, publisher)).ok, true);
  assert.equal(JSON.parse(read(consumer, '.poff-node-addresses.json'))[publisher.id], next);
  console.log('Sidebar Reconnect canceled, rejected HTTP and mismatched identity, then updated the confirmed address.');
  await view('Available for this reference');
  assert.deepEqual(work('archive/'), moved);
  await status(next, 'Available');
  await checkFolder(true);
  const unmount = '[data-nav-unmount="1"][data-nav-path="archive/Exhibit.webp"]';
  const remove = page.locator(unmount);
  await remove.scrollIntoViewIfNeeded();
  const hit = await remove.evaluate(el => {
    const box = el.getBoundingClientRect();
    const x = box.left + box.width / 2;
    const y = box.top + box.height / 2;
    const target = document.elementFromPoint(x, y);
    return el.contains(target) ? null : [x, y, target?.tagName, target?.id, target?.parentElement?.className,
      el.closest('#appSidebar').scrollTop, document.querySelector('.app-edit-toggle-wrap').getBoundingClientRect().bottom];
  });
  assert.equal(hit, null, 'Unmount covered ' + JSON.stringify(hit));
  page.once('dialog', d => d.accept());
  const deleted = await edit(unmount, 'delete');
  assert.equal(deleted.unmounted, true);
  assert.equal(work('archive/'), undefined);
  assert.deepEqual(read(publisher, 'painting.webp'), original);
  assert.deepEqual(read(publisher, '.works/painting.webp.config.json'), metadata);
  console.log('Move, outage, address change and unmount preserved the owner Work.');
}

async function mount(browser) {
  const page = await login(browser, consumer);
  await navigation(page);
  await add(page);
  await page.locator('#edit-upload-source').selectOption('poff');
  await page.locator('#edit-poff-url').fill(address + '?view=1&file=painting.webp');
  await page.locator('input[name=poff_takeover_mode][value=mount]').check();
  const submitted = page.waitForRequest(r => new URL(r.url()).searchParams.get('route') === 'import-remote');
  const result = await action(page, '#editUploadSubmit', 'import-remote');
  const request = (await submitted).postDataJSON();
  assert.equal(request.path, '');
  assert.equal(request.destinationWorkId, config(consumer).id);
  assert(result.mounted && result.workId && result.nodeId === publisher.id);
  const entry = config(consumer).tree.find(item => item.remoteWorkId === result.workId);
  assert.equal(entry.remoteNodeId, publisher.id);
  assert.equal(JSON.parse(read(publisher, '.works/painting.webp.config.json')).id, result.workId);
  assert(!fs.existsSync(path.join(consumer.root, 'painting.webp')));
  console.log('Curator mounted a reference without copying the image.');
  await verifyRoutes(page, result);
  await moveReference(browser, page, result);
}

(async () => {
  const browser = await chromium.launch({ channel: process.env.POFF_BROWSER_CHANNEL });
  try {
    await promptScriptReview(browser);
    await reviewImportDestination(browser);
    await promptReview(browser);
    const page = await artist(browser);
    await operator(page);
    await writer(browser);
    await reviewLayout(browser);
    await hostReview(browser);
    await mount(browser);
    assert.deepEqual(errors, []);
  } finally {
    await browser.close();
  }
})().catch(error => {
  console.error(error.message.slice(0, 380));
  process.exitCode = 1;
});
