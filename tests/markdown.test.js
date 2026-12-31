const fs = require('node:fs');
const path = require('node:path');
const os = require('node:os');
const { execFileSync, spawnSync } = require('node:child_process');
const vm = require('node:vm');

let root;
const source = '# Hallo **Welt**\n\n[Weiter](next.md)\n\n![Foto](img/pic.png)';
const editorDir = path.join(__dirname, '../src/includes/worktypes/templates/converter/convert-text-editor');
beforeEach(() => {
  root = fs.mkdtempSync(path.join(os.tmpdir(), 'poff-md-'));
  fs.mkdirSync(path.join(root, 'docs'));
  fs.writeFileSync(path.join(root, 'docs/test.md'), source);
});
afterEach(() => fs.rmSync(root, { recursive: true, force: true }));

function view(file, options = { mode: 'snapshot' }, auth = false) {
  return execFileSync('php', [path.join(__dirname, 'php_render_viewer.php'), root, file, JSON.stringify(options)], {
    cwd: root, encoding: 'utf8', env: { ...process.env, POFF_TEST_AUTH_BYPASS: auth ? '1' : '0' },
  });
}

function preview(content, file = 'docs/test.md', auth = true, method = 'POST', site = 'same-origin') {
  const result = spawnSync('php', [path.join(__dirname, 'php_markdown_preview.php'), root, method, site], {
    input: JSON.stringify({ path: file, content }), cwd: root, encoding: 'utf8',
    maxBuffer: 3 * 1024 * 1024,
    env: { ...process.env, POFF_TEST_AUTH_BYPASS: auth ? '1' : '0' },
  });
  expect(result.status).toBe(0);
  return { status: Number(result.stderr), ...JSON.parse(result.stdout) };
}

test.each(['a.md', 'a.MD', 'a.markdown'])('viewer selects Markdown for %s and shares preview markup', file => {
  fs.writeFileSync(path.join(root, 'docs', file), source);
  const html = view('docs/' + file);
  const draft = preview(source, 'docs/' + file);
  expect(draft.status).toBe(200);
  expect(draft.html).toContain('<h1>Hallo <strong>Welt</strong></h1>');
  expect(draft.html).toContain('href="?view=1&amp;file=docs%2Fnext.md"');
  expect(draft.html).toContain('src="./docs/img/pic.png"');
  expect(html).toContain(draft.html);
  expect(html).toContain('poff-markdown');
});

test('plain text and explicit text template retain their own viewer', () => {
  fs.writeFileSync(path.join(root, 'note.txt'), source);
  expect(view('note.txt')).not.toContain('poff-markdown');
  fs.mkdirSync(path.join(root, 'docs/.works'));
  fs.writeFileSync(path.join(root, 'docs/.works/test.md.config.json'), JSON.stringify({
    work: { template: 'text' },
  }));
  expect(view('docs/test.md')).not.toContain('poff-markdown');
});

test('raw markup is escaped and active URLs and external images are discarded', () => {
  const { html } = preview([
    '<script>alert(1)</script>', '[bad](javascript:alert(1))', '[bad](data:text/html,x)',
    '![remote](https://example.org/pixel.png)', '![tracker](//example.org/p.png)',
    '![no](../../escape.jpg)', '[normal](https://example.org/)',
    '```html\n<img onerror="bad">\n```', 'A | B\n--- | ---\n1 | 2',
  ].join('\n\n'));
  expect(html).toContain('&lt;script&gt;');
  expect(html).toContain('<table>');
  expect(html).toContain('<pre><code');
  expect(html).toContain('href="https://example.org/"');
  expect(html).not.toMatch(/<script|<img|javascript:|data:text/i);
});

test('draft preview is read-only, bounded and restricted to editable files on this Node', () => {
  expect(preview('# Entwurf').html).toBe('<h1>Entwurf</h1>');
  expect(fs.readdirSync(path.join(root, 'docs'))).toEqual(['test.md']);
  expect(fs.readFileSync(path.join(root, 'docs/test.md'), 'utf8')).toBe(source);
  expect(preview('X', 'docs/test.md', false).status).toBe(403);
  expect(preview('X', 'docs/test.md', true, 'GET').status).toBe(405);
  expect(preview('X', 'docs/test.md', true, 'POST', 'cross-site').status).toBe(403);
  expect(preview('X', '../test.md').status).toBe(403);
  expect(preview('X', 'test.txt').status).toBe(400);
  expect(preview('x'.repeat(262145)).status).toBe(413);
  expect(preview('> '.repeat(50) + 'deep').status).toBe(413);
  fs.writeFileSync(path.join(root, 'docs/.edit.not-allow'), '');
  expect(preview('X').status).toBe(403);
  fs.unlinkSync(path.join(root, 'docs/.edit.not-allow'));
  fs.writeFileSync(path.join(root, 'docs/poff.node.json'), '{}');
  expect(preview('X').status).toBe(403);
});

test('expanded Markdown links share one HTML budget across nested elements and paragraphs', () => {
  // 512 anchors of 4095 bytes, 7 bytes of paragraph tags and 505 bytes of text.
  const url = 'https://example.org/'.padEnd(4095 - '<a href="">x</a>'.length, 'a');
  const links = '[x][ref]'.repeat(512);
  const doc = '[ref]: ' + url + '\n\n' + links + 'z'.repeat(505);
  const exact = preview(doc);
  expect(exact.status).toBe(200);
  expect(Buffer.byteLength(exact.html)).toBe(2 * 1024 * 1024);
  expect(preview(doc + 'z').status).toBe(413);

  // The newline between paragraphs counts too, even if each paragraph fits.
  const split = doc.slice(0, -8) + '\n\nx';
  expect(preview(split).status).toBe(413);
  fs.writeFileSync(path.join(root, 'docs/test.md'), split);
  const html = view('docs/test.md');
  expect(html).toContain('Markdown preview limit reached');
  expect(html).not.toContain('data-markdown-playground');
  expect(html).toContain('[x][ref]');
  expect(fs.readFileSync(path.join(root, 'docs/test.md'), 'utf8')).toBe(split);
});

test('oversized document falls back to escaped source with a notice', () => {
  fs.writeFileSync(path.join(root, 'large.md'), '<script>test</script>' + 'x'.repeat(262144) + 'END');
  const html = view('large.md');
  expect(html).toContain('Markdown preview limit reached');
  expect(html).toContain('&lt;script&gt;');
  expect(html).not.toContain('END');
});

test('local editor layout provides Markdown path and draft only to authenticated editors', () => {
  const { definition } = JSON.parse(execFileSync('php', [
    path.join(__dirname, 'php_converter_routes.php'), 'ensure-visible', root, JSON.stringify({ name: 'convert-text-editor' }),
  ], { cwd: root, encoding: 'utf8' }));
  const landing = view('converters/convert-text-editor', {});
  expect(landing).toContain('class="poff-text-editor-intro"');
  expect(landing).toContain('<h1>Convert Text Editor</h1>');
  expect(landing).toContain('Choose a file');
  expect(landing).not.toContain('data-poff-text-editor-fallback');
  expect(landing).not.toContain('<main class="poff-default-layout__main">');
  const opts = { query: {
    converter_preview: '1', converter_id: definition.id, converter_format: 'source',
    converter_has_identity: '1', converter_node_id: definition.workIdentity.nodeId,
    converter_work_id: definition.workIdentity.workId,
  } };
  expect(view('docs/test.md', opts)).not.toContain('data-markdown-preview');
  const html = view('docs/test.md', opts, true);
  expect(html).toContain('data-markdown-preview');
  expect(html).toContain('data-source-path="docs/test.md"');
  expect(html).toContain('# Hallo **Welt**');
  fs.writeFileSync(path.join(root, 'docs/test.md'), 'X'.repeat(1024 * 1024 + 1));
  expect(view('docs/test.md', opts, true)).not.toContain('data-markdown-preview');
});

test('typing cancels old previews and leaves the Markdown save payload intact', async () => {
  class Element {}
  class Textarea extends Element {}
  const field = new Textarea();
  field.value = source;
  field.addEventListener = (event, fn) => { field[event] = fn; };
  const body = { querySelectorAll: () => [] };
  const elements = {
    '[data-poff-text-editor-fallback]': field, '[data-poff-text-editor-host]': new Element(),
    '[data-markdown-preview]': {}, '[data-markdown-body]': body, '[data-markdown-status]': {},
  };
  const container = {
    dataset: { sourcePath: 'docs/test.md', sourceExtension: 'md' }, isConnected: true,
    querySelector: key => elements[key],
  };
  const calls = [];
  let timer;
  const window = {
    setTimeout() {},
    poffPreviewMarkdown: (file, text, signal) => new Promise(resolve => {
      calls.push({ file, text, signal, reply: html => resolve({ ok: true, json: () => ({ html }) }) });
    }),
  };
  const document = { querySelector: () => container, createElement: () => ({}), head: { appendChild() {} } };
  vm.runInNewContext(fs.readFileSync(path.join(editorDir, 'script.js'), 'utf8'), {
    window, document, HTMLElement: Element, HTMLTextAreaElement: Textarea, AbortController, Blob,
    setTimeout: fn => { timer = fn; }, clearTimeout() {},
  });
  const first = timer();
  field.value = '# Neu';
  field.input();
  const second = timer();
  expect(calls[0].signal.aborted).toBe(true);
  expect(calls[1].file).toBe('docs/test.md');
  calls[1].reply('<h1>Neu</h1>');
  await second;
  calls[0].reply('old');
  await first;
  expect(body.innerHTML).toBe('<h1>Neu</h1>');
  expect(window.poffConverterPayloadProvider().editor.content).toBe('# Neu');
});

test('guest playground receives literal source safely, without enabling the editor', () => {
  const original = '\n# Grüße\n\n</textarea><script>oops()</script>\n\n[Link](doc.md) & "{{title}}"';
  fs.writeFileSync(path.join(root, 'guest.md'), original);
  const page = view('guest.md', {});
  const encoded = page.match(/data-source="([^"]+)"/)[1].replaceAll('&#x3D;', '=');
  expect(Buffer.from(encoded, 'base64').toString()).toBe(original);
  expect(page).toContain('Ausprobieren');
  expect(page).not.toContain('<script>oops()');
  expect(page).not.toContain('data-poff-text-editor-converter');
  expect(preview('test', 'guest.md', false).status).toBe(403);
  expect(view('docs/test.md', {})).toContain('data-markdown-playground');
  expect(view('guest.md', {})).toContain('document.currentScript');
});

test('browser-only draft renders text nodes and downloads locally without sending data', async () => {
  const links = [];
  class Element {
    constructor(tag) {
      this.localName = tag;
      this.dataset = {};
      this.nodes = [];
    }
    append(...nodes) { this.nodes.push(...nodes); }
    replaceChildren(...nodes) { this.nodes = nodes; }
    addEventListener(event, listener) { this[event] = listener; }
    setAttribute() {}
    removeAttribute() {}
    focus() {}
    scrollIntoView() {}
    click() { links.push(this); }
    get tags() { return [this.localName, ...this.nodes.flatMap(n => n.tags || [])]; }
  }
  const parts = {};
  const root = new Element('section');
  const find = selector => parts[selector] ||= new Element(selector);
  root.querySelector = find;
  root.dataset.file = 'README.de.md';
  find('[data-draft]').querySelector = find;
  const input = find('textarea');
  input.dataset.source = Buffer.from(source).toString('base64');
  let blob;
  const script = fs.readFileSync(path.join(__dirname, '../src/assets/js/markdown-playground.js'), 'utf8');
  vm.runInNewContext(script, {
    document: {
      currentScript: { parentNode: { querySelector: () => root } },
      createElement: tag => new Element(tag), createDocumentFragment: () => new Element('fragment'),
    },
    Blob, TextDecoder, atob, clearTimeout() {}, setTimeout: fn => fn(),
    URL: { createObjectURL(value) { blob = value; return 'blob:local'; }, revokeObjectURL() {} },
  });
  find('[data-try]').click();
  expect(input.value).toBe(source);
  const draft = '# Hallo\n\n**Test** <script>alert(1)</script>\n\n![x](https://example.org/x.jpg)\n\n[A](javascript:alert(1))';
  input.value = draft;
  input.input();
  const tags = find('[data-rendered]').tags;
  expect(tags).toEqual(expect.arrayContaining(['h1', 'strong', 'span']));
  for (const tag of ['img', 'a', 'script', 'iframe']) expect(tags).not.toContain(tag);
  find('[data-read]').click();
  expect(find('[data-original]').hidden).toBe(false);
  find('[data-try]').click();
  expect(input.value).toBe(draft);
  find('[data-download]').click();
  expect(links[0].download).toBe('README.de-Kopie.md');
  expect(await blob.text()).toBe(draft);
});
