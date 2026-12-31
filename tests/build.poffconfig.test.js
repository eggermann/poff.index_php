const { spawnSync } = require('child_process');
const fs = require('fs');
const path = require('path');

const ROOT = path.join(__dirname, '..');

test('the standalone Work prompt has all five source sections and rejects invalid inputs', () => {
  const source = path.join(ROOT, 'src/assets/js/edit/prompt/shared-work-prompt.json');
  const prompt = JSON.parse(fs.readFileSync(source, 'utf8'));
  const read = file => spawnSync('php', [path.join(__dirname, 'php_build_poff_config.php'), '--shared-prompt', file],
    { cwd: ROOT, encoding: 'utf8' });
  const valid = read(source);
  expect(valid.status).toBe(0);
  expect(JSON.parse(valid.stdout)).toEqual({ embedded: prompt, source: prompt });
  const root = fs.mkdtempSync(path.join(require('os').tmpdir(), 'poff-prompt-source-'));
  const file = path.join(root, 'prompt.json');
  try {
    expect(read(file).status).toBe(1);
    for (const input of ['{', JSON.stringify({ ...prompt, lead: '' }), JSON.stringify({ ...prompt, lines: [] }),
      JSON.stringify({ ...prompt, fileLines: [false] }), JSON.stringify(prompt) + ' '.repeat(1048576)]) {
      fs.writeFileSync(file, input);
      expect(read(file).status).toBe(1);
    }
    fs.symlinkSync(source, file + '.link');
    expect(read(file + '.link').status).toBe(1);
  } finally {
    fs.rmSync(root, { recursive: true, force: true });
  }
});

test('single-file MCP recipe includes the config save helpers and dispatches remote layout requests', () => {
  const builder = fs.readFileSync(path.join(ROOT, 'build/build.php'), 'utf8');
  const modules = builder.match(/\$mcpParts = \[([\s\S]*?)\];/)[1];
  for (const file of ['edit-config/payload.php', 'edit-config/apply.php', 'remote-presentation.php']) {
    expect(modules).toContain(`'/mcp/routes/${file}'`);
  }
  const dispatcher = fs.readFileSync(path.join(ROOT, 'src/mcp/dispatcher.php'), 'utf8');
  expect(modules).toContain("'/mcp/dispatcher.php'");
  const dispatch = dispatcher.match(/case 'remote-work-presentation':([\s\S]*?)\n\s*case /);
  expect(dispatch).not.toBeNull();
  expect(dispatch[1]).toContain('return handleRemoteWorkPresentation(');
  expect(dispatch[1]).toContain("'rootDir' => $rootDir");
  expect(dispatch[1]).toContain("'input' => mcpReadRequestData()");
});

test('build flattens PoffConfig helper traits into a syntax-valid class', () => {
  const script = path.join(__dirname, 'php_build_poff_config.php');
  const result = spawnSync('php', [script], {
    cwd: path.join(__dirname, '..'),
    encoding: 'utf8',
  });

  expect(result.status).toBe(0);
  const payload = JSON.parse(result.stdout);

  expect(payload.containsTraitDefinition).toBe(false);
  expect(payload.containsHelperUseStatement).toBe(false);
  expect(payload.containsHydrateConfigLayout).toBe(true);
  expect(payload.containsPersistLayoutFiles).toBe(true);
  expect(payload.containsLayoutCollectionPackage).toBe(true);
  expect(payload.containsUniqueImportedName).toBe(true);
  expect(payload.lintExitCode).toBe(0);
});

test('Core imported-name allocation preserves the remote-import collision rules', () => {
  const result = spawnSync('php', [path.join(__dirname, 'php_poffconfig_unique_imported_name.php')], {
    cwd: path.join(__dirname, '..'),
    encoding: 'utf8',
  });

  expect(result.status).toBe(0);
  expect(JSON.parse(result.stdout)).toEqual([
    'Photo',
    'Photo (origin)',
    'Photo (origin) 2',
    'remote-node',
  ]);
});

test('build owns distribution copies while watcher only links the build output', () => {
  const result = spawnSync('php', [path.join(ROOT, 'build', 'export-config.php')], {
    cwd: ROOT,
    encoding: 'utf8',
  });

  expect(result.status).toBe(0);
  const config = JSON.parse(result.stdout);
  expect(config.standaloneCopyTargets).toEqual(expect.arrayContaining([
    'pageoff',
    'pageoff-artist',
    'pageoff-writer',
    'pageoff-curator',
    'pageoff-civic',
  ]));
  expect(config.additionalIndexCopyTargets).toContainEqual({
    name: 'dominikeggermann-project',
    cleanSubdirectories: false,
  });

  const buildSource = fs.readFileSync(path.join(ROOT, 'build', 'build.php'), 'utf8');
  const watcherSource = fs.readFileSync(path.join(ROOT, 'scripts', 'build', 'watch-build.js'), 'utf8');
  expect(buildSource).toContain("$config['standaloneCopyTargets']");
  expect(watcherSource).toContain('ensureSymlink(freshConfig.outputDir, freshConfig)');
  expect(watcherSource).not.toContain('ensureStandaloneCopies');
  expect(watcherSource).not.toContain('removeGeneratedEntrypointsFromSubdirectories');
  expect(buildSource).not.toContain('SSHUploader');
  expect(buildSource).not.toContain("glob($sourceDir . '/includes/worktypes/templates/*.tpl')");
  expect(buildSource).not.toMatch(/legacy/i);
  expect(buildSource).not.toContain('is_array($target)');
});
