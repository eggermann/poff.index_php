const fs = require('fs');
const os = require('os');
const path = require('path');
const { spawnSync } = require('child_process');

test('logout cannot reauthenticate from the same request; explicit login and legacy clients remain supported', () => {
  const root = fs.mkdtempSync(path.join(os.tmpdir(), 'poff-logout-boundary-'));
  // Generate the fixture hash through a helper command without executing the app.
  const hash = spawnSync('php', ['-r', 'echo password_hash("test-only-password", PASSWORD_DEFAULT);'], { encoding: 'utf8' });
  if (hash.status !== 0) throw new Error(hash.stderr);
  fs.writeFileSync(path.join(root, '.poff-auth.php'), `<?php return ['passwordHash' => '${hash.stdout}'];\n`);
  const probe = mode => {
    const result = spawnSync('php', [path.join(__dirname, 'php_auth_logout_lifecycle.php'), root, mode], { encoding: 'utf8' });
    if (result.status !== 0) throw new Error(result.stderr || result.stdout);
    expect(result.stderr).toBe('');
    return JSON.parse(result.stdout);
  };
  try {
    expect(probe('logout')).toEqual({
      before: true, afterLogout: false, canEditAfterLogout: false,
      grantRestored: false, directRestore: false, explicitLogin: true, afterExplicitLogin: true,
    });
    expect(probe('next-request')).toEqual({ legacyTokenStillValid: true });
  } finally {
    fs.rmSync(root, { recursive: true, force: true });
  }
});
