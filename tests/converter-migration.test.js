const path = require('path');
const { spawnSync } = require('child_process');
test('documented dry-run and explicit metadata transaction migration preserve identity/layout and confer no new authority', () => {
  const result = spawnSync('php', [path.join(__dirname, 'php_converter_migration.php')], { encoding: 'utf8' });
  expect(result.status).toBe(0);
  expect(result.stderr).toBe('');
  expect(JSON.parse(result.stdout)).toEqual({
    dryRunNoWrites: true, errors: [null, null], stableWorkId: 'old-work', legacyId: 'converter/old-text', engine: 'text-copy',
    published: false, idempotentBytes: true, customRetained: true, titleRetained: true,
    staleChangesRejected: true, rollbackPreservesLaterEdits: true,
    restoredEngine: 'remote-node', restoredPublished: false,
    layoutRetained: true, legacyDefinitionRetained: true, registryUnchanged: true, phpInstalled: false,
  });
});
