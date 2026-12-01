const path = require('path');
const { spawnSync } = require('child_process');

const ROOT = path.resolve(__dirname, '..');

test('build installs private Node access rules without replacing operator rules', () => {
  const result = spawnSync('php', [path.join(__dirname, 'php_build_node_access_policy.php')], {
    cwd: ROOT,
    encoding: 'utf8',
  });

  expect(result.status).toBe(0);
  expect(result.stderr).toBe('');
  expect(JSON.parse(result.stdout)).toEqual({
    customRulesPreserved: true,
    metadataDenied: true,
    privateWorksDenied: true,
    phpExecutionDenied: true,
    policyInstalledBeforeCustomRules: true,
    managedPolicyRepaired: true,
    policyInstallIdempotent: true,
    linkedPolicyRejected: true,
    outsidePolicyUnchanged: true,
    runtimePolicyUsesSharedRules: true,
  });
});
