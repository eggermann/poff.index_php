const fs = require('fs');
const os = require('os');
const path = require('path');
const { spawnSync } = require('child_process');
let root;
beforeEach(() => { root = fs.mkdtempSync(path.join(os.tmpdir(), 'poff-dispatch-admission-')); });
afterEach(() => fs.rmSync(root, { recursive: true, force: true }));
function run(route, method, adapter = 'shared') {
  const result = spawnSync('php', [path.join(__dirname, 'php_json_dispatch_admission.php'), root, route, method, adapter], { encoding: 'utf8' });
  expect(result.status).toBe(0);
  expect(fs.readdirSync(root)).toEqual([]);
  return { status: result.stderr, body: JSON.parse(result.stdout) };
}
test.each(['shared', 'standalone'])('%s rejects wrong methods before oversized body parsing or mutations', adapter => {
  for (const route of ['create', 'convert', 'convert-offered']) {
    const result = run(route, 'GET', adapter);
    expect(result.status).toBe('405');
    expect(result.body.ok).toBe(false);
  }
});
test('standalone info remains read-only and does not parse an irrelevant oversized body', () => {
  const result = run('info', 'GET', 'standalone');
  expect(result.status).toBe('200');
  expect(result.body.route).toBe('info');
  expect(result.body.configCreated).toBe(false);
});
