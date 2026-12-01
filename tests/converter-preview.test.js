const fs = require('fs');
const path = require('path');
const vm = require('vm');

test('preview-only conversion displays HTML without saving or refreshing', async () => {
  const source = fs.readFileSync(path.join(__dirname, '../src/assets/js/edit/controller/panel-actions.js'), 'utf8')
    .replace(/import[\s\S]*?from\s+['"][^'"]+['"];\n/g, '')
    .replace(/export function /g, 'function ');
  const container = { hidden: true, replaceChildren(node) { this.child = node; } };
  const calls = [];
  const context = vm.createContext({
    document: {
      getElementById: () => container,
      createElement: (tag) => ({ tag, setAttribute(name, value) { this[name] = value; } }),
    },
    window: { location: { href: 'http://localhost/' }, alert: () => { throw new Error('unexpected alert'); } },
    URL, TextDecoder, Uint8Array,
    atob: (value) => Buffer.from(value, 'base64').toString('binary'),
    setStatusMessage: (_element, message) => calls.push(message),
    resolveConverterPayloadProvider: () => null,
    buildConverterSaveAs: () => 'result.html',
    requestMcpRoute: async (route) => {
      calls.push(route);
      return { ok: true, output: { mimeType: 'text/html', bodyBase64: Buffer.from('<h1>Preview</h1>').toString('base64') } };
    },
  });
  vm.runInContext(`${source}\nthis.create = createPanelActions;`, context);
  const actions = context.create({
    getSelection: () => ({}), getEditTargetPath: () => 'source.txt',
    getEditConfig: () => ({ mimeType: 'text/plain' }),
    persistSelectedConverter: () => { throw new Error('unexpected save'); },
    refreshCurrentEditState: () => { throw new Error('unexpected refresh'); },
  });
  await actions.onConvertWork({ statusEl: {}, convertAllOfType: true, converter: { id: 'converter/test', format: 'html', saveMode: 'temporary-preview-only' } });
  expect(calls).toEqual(['Converting...', 'convert', 'Conversion preview ready.']);
  expect(container.hidden).toBe(false);
  expect(container.child.tag).toBe('iframe');
  expect(container.child.sandbox).toBe('');
  expect(container.child.srcdoc).toContain("default-src 'none'");
  expect(container.child.srcdoc).toContain('<h1>Preview</h1>');
});
