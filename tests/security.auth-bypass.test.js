const { spawnSync } = require('child_process');
const path = require('path');

const ROOT = path.join(__dirname, '..');

test('test auth bypass is available only to CLI SAPI', () => {
  const result = spawnSync('php', [path.join(ROOT, 'tests/php_auth_bypass_policy.php')], {
    cwd: ROOT,
    encoding: 'utf8',
  });
  expect(result.status).toBe(0);
  expect(result.stderr).toBe('');
  expect(JSON.parse(result.stdout)).toEqual({ cli: true, cliServer: false, fpm: false, default: true });
});
