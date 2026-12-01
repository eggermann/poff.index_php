const fs = require('fs');
const path = require('path');
const vm = require('vm');
test.each(['convert-pageoff-remote-text', 'convert-text-editor'])('%s presentation contributes drafts without overriding the selected owner/provider', name => {
  class Element { constructor(value = '') { this.value = value; this.dataset = {}; this.style = {}; } addEventListener() {} }
  const textarea = new Element('current draft');
  const font = new Element('22px');
  const status = new Element();
  const host = new Element();
  const root = new Element();
  root.querySelector = selector => selector.includes('status') ? status : selector.includes('font-size') ? font : selector.includes('host') ? host : textarea;
  const document = { readyState: 'complete', querySelector: () => root };
  const ace = { edit: () => ({ getValue: () => 'current draft', setTheme() {}, session: { setMode() {}, setUseWrapMode() {} }, setValue() {}, setOptions() {} }) };
  const window = { ace };
  const source = fs.readFileSync(path.join(__dirname, '../src/includes/worktypes/templates/converter', name, 'script.js'), 'utf8');
  vm.runInNewContext(source, { window, document, HTMLElement: Element, HTMLTextAreaElement: Element, HTMLSelectElement: Element, console });
  const provider = window.poffConverterPayloadProvider;
  expect(typeof provider).toBe('function');
  for (const node of ['local', { id: 'provider', endpoint: 'https://provider.example/index.php?mcp=1&route=convert-offered', converterId: 'converter/shared' }]) {
    const converter = { id: 'converter/shared', workIdentity: { nodeId: 'provider', workId: 'owner-work' }, node };
    const payload = provider({ converter });
    expect(payload.converter.node).toEqual(node);
    expect(payload.converter.workIdentity).toEqual(converter.workIdentity);
    expect(payload.editor.content).toBe('current draft');
  }
  expect(provider().converter.node).toBeUndefined();
});
