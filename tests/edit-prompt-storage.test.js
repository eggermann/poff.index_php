const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

function browser() {
  const values = new Map();
  const context = vm.createContext({
    window: { location: { pathname: '/node-a/' } },
    localStorage: {
      getItem: key => values.get(key) ?? null,
      setItem: (key, value) => values.set(key, value),
    },
    promptSettingsKey: 'poffEditPromptSettings',
    promptHistoryKey: 'poffEditPromptHistory',
    defaultPromptSettings: { provider: 'local', apiKey: '', model: '', endpoint: 'local-only' },
  });
  const source = fs.readFileSync(path.join(__dirname, '../src/assets/js/edit/prompt/storage.js'), 'utf8')
    .replace(/^import .*;\r?\n/gm, '').replace(/export function /g, 'function ');
  vm.runInContext(source, context);
  return { ...context, values };
}

test('Prompt settings and history do not adopt unbound credentials or conversations', () => {
  const b = browser();
  b.values.set(b.promptSettingsKey, JSON.stringify({ provider: 'openai', apiKey: 'former', endpoint: 'previous' }));
  b.values.set(b.promptHistoryKey, JSON.stringify({ 'folder:news': ['previous'], news: ['previous'] }));
  const prior = new Map(b.values);
  expect(b.loadPromptSettings()).toMatchObject({ apiKey: '', provider: 'local', endpoint: 'local-only' });
  expect(b.readStoredHistory('news', 'folder', 'work-a')).toEqual([]);
  b.savePromptSettings({ provider: 'local', model: 'new' });
  b.writeStoredHistory('news', ['current'], 'folder', 'work-a');
  for (const [key, value] of prior) expect(b.values.get(key)).toBe(value);
});

test('Prompt settings stay with the installation and history also checks the selected Work', () => {
  const b = browser();
  b.savePromptSettings({ provider: 'gemini', model: 'one', apiKey: 'fixture' });
  b.writeStoredHistory('news', ['private'], 'folder', 'work-a');
  expect(b.readStoredHistory('news', 'folder', 'work-b')).toEqual([]);
  expect(b.readStoredHistory('news', 'layout', 'work-a')).toEqual([]);
  b.window.location.pathname = '/node-b/';
  expect(b.loadPromptSettings().apiKey).toBe('');
  expect(b.readStoredHistory('news', 'folder', 'work-a')).toEqual([]);
  b.savePromptSettings({ provider: 'local', endpoint: 'two' });
  b.window.location.pathname = '/node-a/';
  expect(b.loadPromptSettings()).toMatchObject({ provider: 'gemini', model: 'one', apiKey: 'fixture' });
  expect(b.readStoredHistory('news', 'folder', 'work-a')).toEqual(['private']);
});

test('Provider changes and reset keep model credentials separate', () => {
  const b = browser();
  b.savePromptSettings({ provider: 'openai', apiKey: 'first' });
  b.savePromptSettings({ provider: 'gemini', apiKey: 'second' });
  expect(b.loadPromptSettings('openai').apiKey).toBe('first');
  expect(b.loadPromptSettings('gemini').apiKey).toBe('second');
  expect(b.loadPromptSettings('local').apiKey).toBe('');
  b.savePromptSettings({ provider: 'local' }, { reset: true });
  expect(b.loadPromptSettings('openai').apiKey).toBe('');
  expect(b.loadPromptSettings('gemini').apiKey).toBe('');
});
