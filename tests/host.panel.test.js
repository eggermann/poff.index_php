const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

function mount(owner = false) {
  const element = () => ({
    open: true, isConnected: true, dataset: {}, value: '', textContent: '', listeners: {}, children: [],
    addEventListener(type, fn) { this.listeners[type] = fn; },
    setAttribute() {}, removeAttribute() {},
    append(el) { this.children.push(el); },
    replaceChildren(...els) { this.children = els; this.textContent = els.map(el => el.textContent || el).join(''); },
  });
  const panel = element();
  const fields = {};
  const section = element();
  panel.querySelector = selector => fields[selector] ??= element();
  const curator = panel.querySelector('[data-field="curator"]');
  curator.value = 'test-only';
  curator.closest = () => section;
  const pending = [];
  const fetch = jest.fn(() => new Promise(done => pending.push(done)));
  const source = fs.readFileSync(path.join(__dirname, '../src/assets/js/host-panel.js'), 'utf8');
  const context = { fetch, URL, document: { createElement: element }, window: { location: { href: 'https://host.example/' } } };
  vm.runInNewContext(source.replace('export function', 'function'), context);
  context.bindHostPanel(panel, owner ? () => 'owner' : null);
  return {
    panel, curator, section, fetch, proof: fields['[data-proof]'], review: fields['[data-review]'],
    start(action) { panel.listeners.click({ target: { closest: () => ({ dataset: { action } }) } }); },
    async reply(data) {
      pending.shift()({ ok: true, json: async () => ({ ok: true, ...data }) });
      await new Promise(resolve => setImmediate(resolve));
    },
  };
}

function toggle(el) {
  el.open = !el.open;
  el.listeners.toggle?.();
}

const queue = { mode: 'CURATED', pending: [{ title: 'Private draft' }], entries: [], curators: [] };

test.each(['clear token', 'replace token', 'close curator section', 'reopen panel'])(
  'a delayed Host review stays private after %s', async change => {
    const ui = mount();
    ui.start('inspect');
    if (change === 'reopen panel') {
      toggle(ui.panel);
      toggle(ui.panel);
    } else if (change === 'close curator section') {
      toggle(ui.section);
      expect(ui.curator.value).toBe('');
    } else {
      ui.curator.value = change === 'clear token' ? '' : 'new token';
      ui.curator.listeners.input();
    }
    await ui.reply(queue);
    expect(ui.review.children).toHaveLength(0);
    ui.curator.value = 'current token';
    ui.start('inspect');
    await ui.reply(queue);
    expect(ui.review.children.some(row => row.textContent === 'Private draft')).toBe(true);
  }
);

test('a late approval cannot inspect with a replacement curator token', async () => {
  const ui = mount();
  ui.start('approve');
  ui.curator.value = 'new token';
  ui.curator.listeners.input();
  await ui.reply({});
  expect(ui.fetch).toHaveBeenCalledTimes(1);
});

test('a late receipt does not reappear after closing and reopening the panel', async () => {
  const ui = mount();
  ui.start('submit');
  toggle(ui.panel);
  toggle(ui.panel);
  await ui.reply({ receipt: 'old receipt', status: 'pending' });
  expect(ui.proof.textContent).toBe('');
  ui.start('submit');
  await ui.reply({ receipt: 'current receipt', status: 'pending' });
  expect(ui.proof.textContent).toContain('current receipt');
});

test('reopening the owner panel requests a fresh queue without revealing a late grant', async () => {
  const ui = mount(true);
  ui.start('issue');
  toggle(ui.panel);
  toggle(ui.panel);
  await ui.reply({ token: 'old grant' });
  expect(ui.proof.textContent).toBe('');
  expect(ui.fetch).toHaveBeenCalledTimes(2);
  await ui.reply(queue);
  expect(ui.review.children.some(row => row.textContent === 'Private draft')).toBe(true);
});

test('refresh removes stale moderation actions until the new queue arrives', async () => {
  const ui = mount(true);
  ui.start('inspect');
  await ui.reply(queue);
  expect(ui.review.children.some(row => row.textContent === 'Private draft')).toBe(true);
  ui.start('inspect');
  expect(ui.review.children).toHaveLength(0);
  await ui.reply({ ...queue, pending: [{ title: 'New submission' }] });
  expect(ui.review.children.some(row => row.textContent === 'New submission')).toBe(true);
});
