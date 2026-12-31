const fs = require('fs');
const os = require('os');
const path = require('path');
const { spawn, spawnSync } = require('child_process');
const probe = path.join(__dirname, 'php_credentials.php');
function fixture() {
  const base = fs.realpathSync(fs.mkdtempSync(path.join(os.tmpdir(), 'poff-credential-')));
  const root = path.join(base, 'node'); fs.mkdirSync(root);
  return { base, root };
}
function run(root, mode) {
  const p = spawnSync('php', [probe, root, mode], { encoding: 'utf8' });
  if (p.status !== 0 || p.stderr) throw new Error(p.stderr || p.stdout);
  return JSON.parse(p.stdout);
}
test.each(['identity', 'expiry', 'revoke', 'rotation', 'scope', 'storage', 'offline-restore', 'capacity', 'password', 'sessions', 'interrupted-password', 'login-race-v2', 'login-race-legacy'])('private credential registry: %s', mode => {
  const { base, root } = fixture();
  try { expect(run(root, mode).checks.length).toBeGreaterThan(2); }
  finally { fs.rmSync(base, { recursive: true, force: true }); }
});
test('concurrent issuance preserves every independent credential', async () => {
  const { base, root } = fixture();
  try {
    run(root, 'identity');
    const issued = await Promise.all(Array.from({ length: 8 }, () => new Promise((resolve, reject) => {
      const p = spawn('php', [probe, root, 'issue']); let out = '', err = '';
      p.stdout.on('data', x => { out += x; }); p.stderr.on('data', x => { err += x; });
      p.on('error', reject); p.on('close', code => code === 0 && !err ? resolve(JSON.parse(out)) : reject(new Error(err || out)));
    })));
    const records = run(root, 'list');
    for (const { id } of issued) expect(records.some(x => x.id === id)).toBe(true);
    expect(new Set(issued.map(x => x.id)).size).toBe(8);
  } finally { fs.rmSync(base, { recursive: true, force: true }); }
});

test('first-store parallel creation and revocation retain all successful mutations', async () => {
  const { base, root } = fixture();
  const env = { ...process.env, POFF_AUTH_STATE_DIR: path.join(base, 'auth-state') };
  const cli = path.join(__dirname, '../scripts/runtime/auth-credentials.php');
  const hash = spawnSync('php', ['-r', 'echo password_hash("fixture-password", PASSWORD_DEFAULT);'], { encoding: 'utf8' });
  fs.writeFileSync(path.join(root, '.poff-auth.php'), `<?php return ['passwordHash'=>'${hash.stdout}'];\n`);
  function operation(...args) {
    return new Promise((resolve, reject) => {
      const p = spawn('php', [cli, root, ...args], { env }); let out = '', err = '';
      p.stdout.on('data', x => { out += x; }); p.stderr.on('data', x => { err += x; });
      p.on('error', reject); p.on('close', code => code === 0 && !err ? resolve(JSON.parse(out)) : reject(new Error(err || out)));
    });
  }
  try {
    const initial = await Promise.all(Array.from({ length: 8 }, () => operation('issue')));
    const victim = initial[0].credential.id;
    const [revoked, ...created] = await Promise.all([operation('revoke', '--id=' + victim), ...Array.from({ length: 8 }, () => operation('issue'))]);
    expect(revoked).toBe(true);
    const list = await operation('list');
    expect(list.some(x => x.id === victim && x.revokedAt === null)).toBe(false);
    for (const result of [...initial.slice(1), ...created]) expect(list.some(x => x.id === result.credential.id && x.revokedAt === null)).toBe(true);
  } finally { fs.rmSync(base, { recursive: true, force: true }); }
});
