const fs = require('fs');
const os = require('os');
const path = require('path');
const crypto = require('crypto');
const { spawnSync } = require('child_process');
const edit = path.join(__dirname, 'php_edit_request.php');
const cli = path.join(__dirname, '../scripts/runtime/auth-credentials.php');
function fixture() {
  const base = fs.realpathSync(fs.mkdtempSync(path.join(os.tmpdir(), 'poff-editor-v2-')));
  const root = path.join(base, 'node'); fs.mkdirSync(root);
  const sessions = path.join(base, 'sessions'); fs.mkdirSync(sessions);
  const hash = spawnSync('php', ['-r', 'echo password_hash("fixture-password", PASSWORD_DEFAULT);'], { encoding: 'utf8' });
  fs.writeFileSync(path.join(root, '.poff-auth.php'), `<?php return ['passwordHash'=>'${hash.stdout}'];\n`);
  const env = { ...process.env, POFF_TEST_AUTH_BYPASS: '0', POFF_AUTH_STATE_DIR: path.join(base, 'state'), POFF_TEST_SESSION_PATH: sessions };
  const run = (payload = {}, session = '', extraEnv = {}) => {
    const p = spawnSync('php', [edit, root, 'auth', '', JSON.stringify(payload), session], { env: { ...env, ...extraEnv }, encoding: 'utf8' });
    if (p.status !== 0 || p.stderr) throw new Error(p.stderr || p.stdout);
    return JSON.parse(p.stdout);
  };
  const operator = (...args) => {
    const p = spawnSync('php', [cli, root, ...args], { env, encoding: 'utf8' });
    if (p.status !== 0 || p.stderr) throw new Error(p.stderr || p.stdout);
    return JSON.parse(p.stdout);
  };
  const cookie = token => Buffer.from(JSON.stringify({ [crypto.createHash('sha1').update(root).digest('hex')]: token })).toString('base64url');
  const statePath = path.join(env.POFF_AUTH_STATE_DIR, crypto.createHash('sha256').update(root).digest('hex'), 'credentials.json');
  return { base, root, run, operator, cookie, statePath };
}
function login(f, version = 2) { return f.run({ intent: 'login', password: 'fixture-password', credentialVersion: version }); }
function mutate(f, fn) { const state = JSON.parse(fs.readFileSync(f.statePath)); fn(state); fs.writeFileSync(f.statePath, JSON.stringify(state)); }
test('v2 browser login/logout revokes cookie, bearer and copied session, preserving another login', () => {
  const f = fixture();
  try {
    const a = login(f); const b = login(f);
    expect(a.authToken).toMatch(/^poff_v2\.[a-f0-9]{32}\.[a-f0-9]{64}$/);
    expect(a.auth.authenticated).toBe(true);
    const credentials = { _authToken: a.authToken, _authCookie: f.cookie(a.authToken) };
    expect(f.run(credentials, a.sessionId).auth.authenticated).toBe(true);
    const logout = f.run({ intent: 'logout', ...credentials }, a.sessionId);
    expect(logout.auth.authenticated).toBe(false);
    expect(f.run(credentials, a.sessionId).auth.authenticated).toBe(false);
    expect(f.run({ _authToken: b.authToken }, b.sessionId).auth.authenticated).toBe(true);
  } finally { fs.rmSync(f.base, { recursive: true, force: true }); }
});
test.each(['expiresAt', 'lastSeen'])('expired v2 %s cannot be restored by cached PHP session or cookie', field => {
  const f = fixture();
  try {
    const a = login(f); const id = a.authToken.split('.')[1];
    mutate(f, state => { state.credentials[id][field] = Math.floor(Date.now() / 1000) - (field === 'lastSeen' ? 1800 : 1); });
    expect(f.run({ _authToken: a.authToken, _authCookie: f.cookie(a.authToken) }, a.sessionId).auth.authenticated).toBe(false);
    expect(f.run({}, a.sessionId).auth.authenticated).toBe(false);
  } finally { fs.rmSync(f.base, { recursive: true, force: true }); }
});
test('v2 password change replaces current token and revokes other editor/MCP credentials', () => {
  const f = fixture();
  try {
    const a = login(f); const b = login(f); const mcp = f.operator('issue');
    const changed = f.run({ intent: 'change-password', currentPassword: 'fixture-password', newPassword: 'new-password', confirmPassword: 'new-password', _authToken: a.authToken }, a.sessionId);
    expect(changed.changed).toBe(true);
    expect(changed.auth.authenticated).toBe(true);
    expect(changed.authToken).toMatch(/^poff_v2\./);
    expect(changed.authToken).not.toBe(a.authToken);
    expect(f.run({ _authToken: changed.authToken }).auth.authenticated).toBe(true);
    for (const token of [a.authToken, b.authToken, mcp.token]) expect(f.run({ _authToken: token }).auth.authenticated).toBe(false);
    expect(f.operator('list').map(x => x.id)).not.toContain(mcp.credential.id);
  } finally { fs.rmSync(f.base, { recursive: true, force: true }); }
});
test('URL migration preserves explicit legacy policy; v2 URL and wrong audience never authenticate', () => {
  const f = fixture();
  try {
    const modern = login(f); const legacy = login(f, 1); const mcp = f.operator('issue');
    expect(legacy.authToken).not.toMatch(/^poff_v2\./);
    expect(f.run({ _queryAuthToken: modern.authToken }).auth.authenticated).toBe(false);
    expect(f.run({ _authToken: mcp.token }).auth.authenticated).toBe(false);
    expect(f.run({ _queryAuthToken: legacy.authToken }).auth.authenticated).toBe(true);
    expect(f.run({ _queryAuthToken: legacy.authToken }, '', { POFF_AUTH_ALLOW_LEGACY_URL: '0' }).auth.authenticated).toBe(false);
    expect(f.run({ _authToken: legacy.authToken }, '', { POFF_AUTH_ALLOW_LEGACY_TOKENS: '0' }).auth.authenticated).toBe(false);
    expect(f.run({ _authToken: modern.authToken, _queryAuthToken: 'invalid' }).auth.authenticated).toBe(true);
    expect(f.run({ _authToken: 'poff_v2.invalid', _queryAuthToken: legacy.authToken, _authCookie: f.cookie(modern.authToken) }).auth.authenticated).toBe(false);
  } finally { fs.rmSync(f.base, { recursive: true, force: true }); }
});
test('corrupt private state cannot fall back to a previously authenticated session', () => {
  const f = fixture();
  try {
    const a = login(f); fs.writeFileSync(f.statePath, '{broken');
    expect(f.run({ _authToken: a.authToken }, a.sessionId).auth.authenticated).toBe(false);
    expect(fs.readFileSync(f.statePath, 'utf8')).toBe('{broken');
  } finally { fs.rmSync(f.base, { recursive: true, force: true }); }
});

test('logout reports unavailable revocation storage instead of claiming persistent revocation', () => {
  const f = fixture();
  try {
    const a = login(f); const original = fs.readFileSync(f.statePath, 'utf8');
    fs.writeFileSync(f.statePath, '{broken');
    const result = f.run({ intent: 'logout', _authToken: a.authToken });
    expect(result.allowed).toBe(false);
    expect(result.auth.authenticated).toBe(false);
    expect(result.error).toContain('revocation could not be confirmed');
    fs.writeFileSync(f.statePath, original);
    // Failed revocation must remain visible: recovering unchanged state still
    // accepts the token, which is why the logout response above must fail.
    expect(f.run({ _authToken: a.authToken }).auth.authenticated).toBe(true);
    expect(f.run({ intent: 'logout', _authToken: a.authToken }).authenticated).toBe(false);
    expect(f.run({ _authToken: a.authToken }).auth.authenticated).toBe(false);
  } finally { fs.rmSync(f.base, { recursive: true, force: true }); }
});
test('strict migration issues v2 after password login and malformed query/cookie values fail quietly', () => {
  const f = fixture();
  try {
    const strict = f.run({ intent: 'login', password: 'fixture-password' }, '', { POFF_AUTH_ALLOW_LEGACY_TOKENS: '0' });
    expect(strict.authToken).toMatch(/^poff_v2\./);
    expect(strict.auth.authenticated).toBe(true);
    expect(f.run({ _queryAuthToken: ['invalid'] }).auth.authenticated).toBe(false);
    const key = crypto.createHash('sha1').update(f.root).digest('hex');
    const malformedCookie = Buffer.from(JSON.stringify({ [key]: { token: strict.authToken } })).toString('base64url');
    expect(f.run({ _authCookie: malformedCookie }).auth.authenticated).toBe(false);
  } finally { fs.rmSync(f.base, { recursive: true, force: true }); }
});
