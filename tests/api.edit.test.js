const fs = require('fs');
const path = require('path');
const vm = require('vm');

function loadApiEdit(overrides = {}) {
  const filePath = path.join(__dirname, '..', 'src', 'assets', 'js', 'api', 'edit.js');
  const source = fs.readFileSync(filePath, 'utf8')
    .replace(/export async function /g, 'async function ')
    .replace(/export function /g, 'function ');

  const fetchCalls = [];
  const module = { exports: {} };
  const context = vm.createContext({
    module,
    exports: module.exports,
    console,
    URL,
    URLSearchParams,
    window: overrides.window || {
      location: {
        href: 'https://example.test/app?edit=true',
        origin: 'https://example.test',
        pathname: '/app',
      },
      localStorage: {
        getItem(key) {
          return key === 'poff.editorAuthToken' ? 'token-123' : null;
        },
        setItem() {},
        removeItem() {},
      },
    },
    fetch: overrides.fetch || (async (url, options) => {
      fetchCalls.push({ url, options });
      return {
        ok: true,
        text: async () => JSON.stringify({ ok: true }),
        json: async () => ({ ok: true }),
      };
    }),
    setTimeout,
    clearTimeout,
  });

  vm.runInContext(`${source}
module.exports = {
  buildCmsUrl,
  requestEditConfig,
  retireEditorAuthUrl, requestEditAuth, getEditorAuthToken, setEditorAuthToken, clearEditorAuthToken,
};
`, context);

  return {
    buildCmsUrl: module.exports.buildCmsUrl,
    requestEditConfig: module.exports.requestEditConfig,
    retireEditorAuthUrl: module.exports.retireEditorAuthUrl,
    requestEditAuth: module.exports.requestEditAuth,
    getEditorAuthToken: module.exports.getEditorAuthToken,
    setEditorAuthToken: module.exports.setEditorAuthToken,
    clearEditorAuthToken: module.exports.clearEditorAuthToken,
    fetchCalls,
  };
}

describe('api/edit save transport', () => {
  test('requestEditConfig(save) form-encodes payloads', async () => {
    const { requestEditConfig, fetchCalls } = loadApiEdit();

    const response = await requestEditConfig('save', {
      path: 'index.php',
      title: 'saved title',
      description: 'saved description',
      work: {
        type: 'other',
        layout: {
          name: 'poff-layout',
          preset: 'actual',
        },
      },
    });

    expect(response).toEqual({ ok: true });
    expect(fetchCalls).toHaveLength(1);
    const [{ url, options }] = fetchCalls;
    expect(url).toContain('edit=save');
    expect(url).toContain('path=index.php');
    expect(url).not.toContain('authToken=');
    expect(options.method).toBe('POST');
    expect(options.headers['Content-Type']).toBe('application/x-www-form-urlencoded;charset=UTF-8');

    const body = new URLSearchParams(options.body);
    expect(body.get('path')).toBe('index.php');
    expect(body.get('title')).toBe('saved title');
    expect(body.get('description')).toBe('saved description');
    expect(body.get('work[type]')).toBe('other');
    expect(body.get('work[layout][name]')).toBe('poff-layout');
    expect(body.get('work[layout][preset]')).toBe('actual');
    expect(options.headers['X-Poff-Editor-Auth']).toBe('token-123');
  });
});

test('browser opts into v2, scopes stored bearers by Node path and replaces password-rotation responses', async () => {
  const storage = new Map([['poff.editorAuthToken', 'legacy-token']]);
  const win = { location: { origin: 'https://example.test', pathname: '/node-a/index.php' }, localStorage: {
    getItem: key => storage.get(key) || null, setItem: (key, value) => storage.set(key, value), removeItem: key => storage.delete(key),
  } };
  const requests = []; let nextToken = 'poff_v2.first';
  const api = loadApiEdit({ window: win, fetch: async (url, options) => {
    requests.push({ url, options });
    return { ok: true, text: async () => JSON.stringify({ allowed: true, changed: true, authToken: nextToken, auth: { authenticated: true } }) };
  } });
  await api.requestEditAuth({ intent: 'login', password: 'fixture' });
  expect(new URLSearchParams(requests[0].options.body).get('credentialVersion')).toBe('2');
  expect(requests[0].url).not.toContain('authToken');
  expect(api.getEditorAuthToken()).toBe('poff_v2.first');
  win.location.pathname = '/node-b/index.php';
  expect(api.getEditorAuthToken()).toBe('');
  api.setEditorAuthToken('poff_v2.node-b');
  win.location.pathname = '/node-a/index.php';
  nextToken = 'poff_v2.rotated';
  await api.requestEditAuth({ intent: 'change-password', currentPassword: 'fixture', newPassword: 'next' });
  expect(requests[1].options.headers['X-Poff-Editor-Auth']).toBe('poff_v2.first');
  expect(api.getEditorAuthToken()).toBe('poff_v2.rotated');
  api.clearEditorAuthToken();
  win.location.pathname = '/node-b/index.php';
  expect(api.getEditorAuthToken()).toBe('poff_v2.node-b');
});
test('an older server login can replace the current path v2 token with legacy compatibility credentials', () => {
  const storage = new Map(); const win = { location: { pathname: '/node/index.php' }, localStorage: {
    getItem: key => storage.get(key) || null, setItem: (key, value) => storage.set(key, value), removeItem: key => storage.delete(key),
  } };
  const api = loadApiEdit({ window: win });
  api.setEditorAuthToken('poff_v2.stale');
  api.setEditorAuthToken('legacy-replacement');
  expect(api.getEditorAuthToken()).toBe('legacy-replacement');
});

test('legacy URL token is scrubbed from browser history without storing it as a bearer', () => {
  const replaced = [];
  const api = loadApiEdit({ window: { location: { href: 'https://example.test/node/index.php?authToken=legacy-secret&edit=true#/work' }, history: { state: { route: 1 }, replaceState: (...args) => replaced.push(args) } } });
  api.retireEditorAuthUrl();
  expect(replaced).toEqual([[{ route: 1 }, '', '/node/index.php?edit=true#/work']]);
});
