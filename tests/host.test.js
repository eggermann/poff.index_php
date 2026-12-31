const fs = require('node:fs');
const os = require('node:os');
const path = require('node:path');
const { spawnSync, execFileSync } = require('node:child_process');

let base, root, editor, env;
const config = dir => JSON.parse(fs.readFileSync(path.join(dir, 'poff.config.json')));
const ref = {
  kind: 'file', title: 'A photograph', url: 'https://owner.example/studio/',
  nodeId: 'poff_node_' + 'b'.repeat(32), workId: 'poff_photo',
};
function request(data, node = root) {
  const result = spawnSync('php', [path.join(__dirname, 'php_host.php'), node], {
    cwd: node, env, input: JSON.stringify(data), encoding: 'utf8',
  });
  if (result.status || (result.stderr && !/^\d{3}$/.test(result.stderr))) throw Error(result.stderr + result.stdout);
  const value = JSON.parse(result.stdout);
  return data.fixture ? value : { ...value, http: Number(result.stderr) };
}
const act = (operation, input = {}, auth = {}) => request({
  input: { operation, path: '', hostId: config(root).id, ...input }, ...auth,
});
function configure(mode = 'CURATED') {
  expect(act('configure', { mode }, { editor })).toMatchObject({ http: 200, mode, hostId: config(root).id });
}
beforeEach(() => {
  base = fs.realpathSync(fs.mkdtempSync(path.join(os.tmpdir(), 'poff-host-')));
  root = path.join(base, 'node');
  fs.mkdirSync(root);
  env = { ...process.env, POFF_AUTH_STATE_DIR: path.join(base, 'private'), POFF_TEST_AUTH_BYPASS: '0' };
  fs.writeFileSync(path.join(root, '.poff-auth.php'), "<?php return ['passwordHash'=>'fixture-hash'];");
  editor = request({ fixture: 'owner' });
});
afterEach(() => fs.rmSync(base, { recursive: true, force: true }));

test('a Host is opt-in and protected by method, origin, identity, edit mode and Node boundaries', () => {
  const before = config(root);
  expect(act('submit', ref).http).toBe(403);
  expect(act('configure', { mode: 'OPEN' }).http).toBe(403);
  expect(act('configure', { mode: 'OPEN' }, { editor, method: 'GET' }).http).toBe(405);
  expect(act('configure', { mode: 'OPEN' }, { editor, site: 'cross-site' }).http).toBe(403);
  expect(act('configure', { mode: 'OPEN', hostId: 'poff_old' }, { editor }).http).toBe(403);
  expect(act('configure', { mode: 'PRIVATE' }, { editor }).http).toBe(400);
  expect(act('inspect', { padding: 'x'.repeat(8192) }, { editor }).http).toBe(413);
  expect(config(root)).toEqual(before);
  expect(fs.existsSync(path.join(root, 'poff.node.json'))).toBe(false);
  const child = path.join(root, 'child');
  fs.mkdirSync(child);
  fs.writeFileSync(path.join(child, 'poff.node.json'), JSON.stringify({ id: ref.nodeId }));
  fs.symlinkSync(child, path.join(root, 'alias'));
  for (const name of ['child', 'alias', '..', '.works', '/child', 'child/']) {
    expect(act('configure', { mode: 'OPEN', path: name, hostId: '' }, { editor }).http).toBe(403);
  }
  expect(fs.readdirSync(child)).toEqual(['poff.node.json']);
  fs.writeFileSync(path.join(root, '.edit.not-allow'), '');
  expect(act('configure', { mode: 'OPEN' }, { editor }).http).toBe(403);
});

test('curator is scoped to one exact Host, cannot administer it, and can be revoked', () => {
  configure();
  const curator = act('issue', {}, { editor });
  expect(curator).toMatchObject({ http: 200, credential: { audience: 'host', paths: [''] } });
  const auth = { curator: curator.token };
  expect(act('inspect', {}, auth)).toMatchObject({ owner: false, entries: [], pending: [] });
  expect(act('inspect', {}, { editor: curator.token }).http).toBe(403);
  expect(act('inspect', {}, { curator: editor }).http).toBe(403);
  for (const operation of ['configure', 'issue', 'revoke']) {
    expect(act(operation, { mode: 'OPEN', credentialId: curator.credential.id }, auth).http).toBe(403);
  }
  fs.mkdirSync(path.join(root, 'nested'));
  const nested = act('configure', { path: 'nested', hostId: '', mode: 'CURATED' }, { editor });
  expect(nested.http).toBe(200);
  expect(act('inspect', { path: 'nested' }, auth).http).toBe(403);
  expect(act('revoke', { path: 'nested', hostId: nested.hostId, credentialId: curator.credential.id }, { editor }).http).toBe(403);
  expect(act('inspect', {}, { editor }).curators.map(row => row.id)).toEqual([curator.credential.id]);
  expect(act('revoke', { credentialId: curator.credential.id }, { editor }).revoked).toBe(true);
  expect(act('inspect', {}, auth).http).toBe(403);
  expect(JSON.stringify(config(root))).not.toContain(curator.token);
});

test('pending references stay private, withdrawal is single-use and approval mounts a direct Work', () => {
  configure();
  const curator = act('issue', {}, { editor }).token;
  const first = act('submit', { ...ref, children: [ref], script: 'bad', trusted: true });
  expect(first).toMatchObject({ http: 200, status: 'pending' });
  expect(first.receipt).toMatch(/^[a-f0-9]{64}$/);
  expect(act('inspect').http).toBe(403);
  expect(act('submit', ref).http).toBe(409);
  for (const fixture of ['read', 'ensure', 'update']) {
    const response = JSON.stringify(request({ fixture }));
    expect(response).not.toContain('hostInbox');
    expect(response).not.toContain(ref.title);
  }
  expect(Object.values(config(root).hostInbox.pending)).toHaveLength(1);
  expect(config(root).tree).toEqual([]);
  expect(JSON.stringify(config(root))).not.toContain(first.receipt);
  const publicView = () => execFileSync('php', [path.join(__dirname, 'php_render_viewer.php'), root, ''], {
    cwd: root, env, encoding: 'utf8',
  });
  const html = publicView();
  expect(html).not.toContain(ref.title);
  expect(html).toContain('data-host-panel');
  expect(html).toContain('data-host-id="' + config(root).id + '"');
  expect(html).toContain('function bindHostPanel(');
  expect(html).not.toContain(first.receipt);
  const other = act('submit', { ...ref, workId: 'poff_other', title: 'Other' });
  expect(act('withdraw', {}, { receipt: 'f'.repeat(64) }).http).toBe(403);
  expect(act('withdraw', {}, { receipt: other.receipt }).status).toBe('withdrawn');
  expect(act('withdraw', {}, { receipt: other.receipt }).http).toBe(403);
  expect(act('configure', { mode: 'OFF' }, { editor }).http).toBe(409);
  const list = act('inspect', {}, { curator });
  expect(list.pending).toHaveLength(1);
  const { id } = list.pending[0];
  expect(list.pending[0]).toMatchObject(ref);
  expect(act('approve', { id }).http).toBe(403);
  expect(act('approve', { id }, { curator }).status).toBe('approved');
  expect(act('withdraw', {}, { receipt: first.receipt }).http).toBe(403);
  const [edge] = config(root).tree;
  expect(edge).toMatchObject({ externalWork: true, remoteNodeId: ref.nodeId, remoteWorkId: ref.workId, title: ref.title });
  expect(publicView()).toContain('>' + ref.title + '</a>');
  expect(act('submit', ref).http).toBe(409);
  expect(edge).not.toHaveProperty('children');
  expect(edge).not.toHaveProperty('script');
  expect(edge).not.toHaveProperty('trusted');
  expect(fs.existsSync(path.join(root, edge.path))).toBe(false);
  expect(act('remove', { id }, { curator }).status).toBe('removed');
  expect(config(root).tree).toEqual([]);
  expect(act('remove', { id }, { curator }).http).toBe(403);
});

test('open admission, rejection, copy, disable and reactivation keep authority local', () => {
  configure();
  const curator = act('issue', {}, { editor }).token;
  expect(act('submit', ref).status).toBe('pending');
  const copy = request({ fixture: 'copy' });
  expect(copy.work.capabilities).not.toHaveProperty('host');
  expect(copy).not.toHaveProperty('hostInbox');
  const [pending] = act('inspect', {}, { editor }).pending;
  expect(act('reject', { id: pending.id }, { curator }).status).toBe('rejected');
  configure('OPEN');
  for (const url of ['http://example.org/', 'https://a:b@example.org/', 'https://example.org/?token=x', 'https://127.0.0.1/', 'javascript:alert(1)']) {
    expect(act('submit', { ...ref, url }).http).toBe(400);
  }
  expect(act('submit', { ...ref, kind: 'node', workId: '' })).toMatchObject({ status: 'approved' });
  expect(config(root).tree[0]).toMatchObject({ externalNode: true, remoteNodeId: ref.nodeId });
  expect(act('submit', { ...ref, kind: 'folder' }).status).toBe('approved');
  expect(config(root).tree[1]).toMatchObject({ type: 'folder', externalWork: true });
  configure('OFF');
  expect(act('submit', ref).http).toBe(403);
  configure();
  expect(act('inspect', {}, { curator }).http).toBe(403);
  expect(config(root).tree).toHaveLength(2);
});

test('curator secrets expire, stay in one registry and stop working on Node rotation', () => {
  configure();
  const { token, credential } = act('issue', {}, { editor });
  expect(credential.expiresAt - credential.issuedAt).toBe(604800);
  expect(request({ fixture: 'descendant', credential })).toBe(false);
  expect(request({ fixture: 'mcp', token })).toBeNull();
  expect(request({ fixture: 'expiry', token })).toBeNull();
  const clone = path.join(base, 'other');
  fs.cpSync(root, clone, { recursive: true });
  expect(request({ input: { operation: 'inspect', path: '' }, curator: token }, clone).http).toBe(403);
  expect(act('inspect', {}, { editor, curator: 'invalid' }).http).toBe(403);
  expect(act('inspect', {}, { curator: token }).http).toBe(200);
  request({ fixture: 'rotate' });
  expect(act('inspect', {}, { curator: token }).http).toBe(403);
  expect(act('submit', ref).http).toBe(403);
});

test('guest link upload cannot bypass Host policy and rate limits survive withdrawals', () => {
  configure();
  expect(request({ fixture: 'legacy' }).errors).toEqual(['Submit a direct reference through this Host.']);
  const { receipt } = act('submit', ref);
  const file = path.join(root, 'poff.config.json');
  const state = config(root);
  state.hostInbox.acceptedAt = Array(20).fill(Math.floor(Date.now() / 1000));
  fs.writeFileSync(file, JSON.stringify(state));
  expect(act('withdraw', {}, { receipt }).status).toBe('withdrawn');
  expect(act('submit', ref).http).toBe(429);
  expect(config(root).tree).toEqual([]);
  configure('OFF');
  expect(request({ fixture: 'legacy' }).errors).toEqual([]);
});

test('expired submissions cannot be approved or withdrawn and are pruned on mutation', () => {
  configure();
  const { receipt } = act('submit', ref);
  const state = config(root);
  const [item] = Object.values(state.hostInbox.pending);
  item.expiresAt = 1;
  fs.writeFileSync(path.join(root, 'poff.config.json'), JSON.stringify(state));
  expect(act('inspect', {}, { editor }).pending).toEqual([]);
  expect(act('approve', { id: item.id }, { editor }).http).toBe(403);
  expect(act('withdraw', {}, { receipt }).http).toBe(403);
  expect(act('submit', ref).status).toBe('pending');
  expect(Object.keys(config(root).hostInbox.pending)).not.toContain(item.id);
});

test('simultaneous approval and withdrawal consume the same pending item exactly once', async () => {
  configure();
  const { receipt } = act('submit', ref);
  const { id } = act('inspect', {}, { editor }).pending[0];
  const hostId = config(root).id;
  const race = (operation, headers) => new Promise((resolve, reject) => {
    const child = require('node:child_process').execFile('php', [path.join(__dirname, 'php_host.php'), root],
      { env, cwd: root }, (error, stdout, stderr) => error ? reject(error) : resolve({ http: Number(stderr), ...JSON.parse(stdout) }));
    child.stdin.end(JSON.stringify({ input: { operation, path: '', hostId, id }, ...headers }));
  });
  const results = await Promise.all([race('approve', { editor }), race('withdraw', { receipt })]);
  expect(results.map(r => r.http).sort()).toEqual([200, 403]);
  expect(act('inspect', {}, { editor }).pending).toEqual([]);
  expect(config(root).tree).toHaveLength(results[0].http === 200 ? 1 : 0);
  expect(config(root).id).toBe(hostId);
});

test('ordinary metadata edits and layout reset preserve Host policy and pending decisions', () => {
  expect(request({ fixture: 'generic' })).toEqual({ other: true });
  configure();
  const curator = act('issue', {}, { editor }).token;
  const before = config(root);
  expect(request({ fixture: 'generic' })).toEqual({ host: before.work.capabilities.host, other: true });
  const { receipt } = act('submit', ref);
  expect(request({ fixture: 'reset' }).errors).toEqual([]);
  expect(config(root).work.capabilities.host).toEqual(before.work.capabilities.host);
  expect(act('inspect', {}, { curator }).pending).toHaveLength(1);
  expect(act('withdraw', {}, { receipt }).status).toBe('withdrawn');
});

test('moderation cannot remove a physical replacement, unrelated mount or local Work', () => {
  configure('OPEN');
  const curator = act('issue', {}, { editor }).token;
  expect(act('submit', ref).status).toBe('approved');
  const edge = config(root).tree[0];
  const local = path.join(root, edge.name);
  fs.writeFileSync(local, 'local replacement');
  expect(act('remove', { id: edge.hostEntryId }, { curator }).http).toBe(403);
  expect(fs.readFileSync(local, 'utf8')).toBe('local replacement');
  const state = config(root);
  const other = { ...edge, name: 'unrelated', path: 'unrelated', hostEntryId: 'b'.repeat(64) };
  delete other.hostWorkId;
  state.tree.push(other);
  fs.writeFileSync(path.join(root, 'poff.config.json'), JSON.stringify(state));
  expect(act('remove', { id: other.hostEntryId }, { curator }).http).toBe(403);
  expect(config(root).tree).toContainEqual(other);
});

test('the same submission on two Hosts requires two different receipts', () => {
  configure();
  fs.mkdirSync(path.join(root, 'second'));
  const second = act('configure', { path: 'second', hostId: '', mode: 'CURATED' }, { editor });
  const destination = { path: 'second', hostId: second.hostId };
  const first = act('submit', ref);
  const other = act('submit', { ...ref, ...destination });
  expect(other.status).toBe('pending');
  expect(act('withdraw', destination, { receipt: first.receipt }).http).toBe(403);
  expect(act('withdraw', {}, { receipt: other.receipt }).http).toBe(403);
  expect(act('withdraw', destination, { receipt: other.receipt }).status).toBe('withdrawn');
  expect(act('inspect', {}, { editor }).pending).toHaveLength(1);
});

test('a full inbox or full published collection rejects further references without partial writes', () => {
  configure();
  expect(act('submit', ref).status).toBe('pending');
  const file = path.join(root, 'poff.config.json');
  const state = config(root);
  const [first] = Object.values(state.hostInbox.pending);
  for (let i = 1; i < 20; i++) {
    const id = String(i).padStart(64, '0');
    state.hostInbox.pending[id] = { ...first, id, workId: 'poff_item_' + i };
  }
  fs.writeFileSync(file, JSON.stringify(state));
  expect(act('submit', { ...ref, workId: 'poff_next' }).http).toBe(429);
  expect(config(root)).toEqual(state);
  configure('OPEN');
  expect(act('submit', { ...ref, workId: 'poff_first' }).status).toBe('approved');
  const full = config(root);
  const edge = full.tree[0];
  for (let i = 1; i < 100; i++) {
    const name = 'published-' + i;
    full.tree.push({ ...edge, path: name, name, hostEntryId: String(i).padStart(64, '0'), remoteWorkId: 'poff_published_' + i });
  }
  fs.writeFileSync(file, JSON.stringify(full));
  expect(act('approve', { id: first.id }, { editor }).http).toBe(409);
  expect(act('submit', { ...ref, workId: 'poff_next' }).http).toBe(409);
  expect(config(root)).toEqual(full);
});

test('Host activation and moderation preserve the stored layout and Markdown preview', () => {
  const layout = config(root).work.layout;
  fs.mkdirSync(path.join(root, '.layout'), { recursive: true });
  fs.writeFileSync(path.join(root, '.layout/style.css'), 'body { color: navy }');
  fs.writeFileSync(path.join(root, 'README.de.md'), '# Entwurf');
  const view = () => execFileSync('php', [path.join(__dirname, 'php_render_viewer.php'), root, 'README.de.md'], {
    cwd: root, env, encoding: 'utf8',
  });
  expect(view()).toContain('data-markdown-playground');
  configure();
  expect(config(root).work.layout).toEqual(layout);
  expect(act('submit', ref).status).toBe('pending');
  const [entry] = act('inspect', {}, { editor }).pending;
  expect(act('approve', { id: entry.id }, { editor }).http).toBe(200);
  expect(config(root).work.layout).toEqual(layout);
  expect(view()).toContain('data-markdown-playground');
});
