const fs = require('fs');
const os = require('os');
const path = require('path');
const { spawn, spawnSync } = require('child_process');

const PROBE = path.join(__dirname, 'php_generated_metadata_transaction.php');
function run(root, mode) {
  const result = spawnSync('php', [PROBE, root, mode], { encoding: 'utf8' });
  if (result.status !== 0) throw new Error(result.stderr || result.stdout);
  expect(result.stderr).toBe('');
  return JSON.parse(result.stdout);
}

test('generated replacement preserves identity/layout and concurrent editor metadata', async () => {
  const root = fs.realpathSync(fs.mkdtempSync(path.join(os.tmpdir(), 'poff-generated-txn-')));
  let editor;
  try {
    const initial = run(root, 'init');
    editor = spawn('php', [PROBE, root, 'editor']);
    let stdout = '';
    let stderr = '';
    editor.stdout.on('data', chunk => { stdout += chunk; });
    editor.stderr.on('data', chunk => { stderr += chunk; });
    const exited = new Promise((resolve, reject) => {
      editor.on('error', reject);
      editor.on('close', code => code === 0 ? resolve() : reject(new Error(stderr)));
    });
    const deadline = Date.now() + 3000;
    while (!fs.existsSync(path.join(root, 'editor-holds-lock')) && Date.now() < deadline) {
      await new Promise(resolve => setTimeout(resolve, 10));
    }
    expect(fs.existsSync(path.join(root, 'editor-holds-lock'))).toBe(true);
    expect(run(root, 'generated')).toEqual({ ok: true });
    await exited;
    expect(stderr).toBe('');
    expect(JSON.parse(stdout)).toEqual({ ok: true });
    run(root, 'generated');
    expect(run(root, 'inspect')).toEqual(expect.objectContaining({
      id: initial.id,
      description: 'concurrent editor description',
      operatorExtension: { preserve: true },
      work: expect.objectContaining({ operatorField: 'preserve-layout-and-fields' }),
      generated: true,
      generatedBy: { converter: 'test-converter' },
    }));
  } finally {
    if (editor && editor.exitCode === null) editor.kill();
    fs.rmSync(root, { recursive: true, force: true });
  }
});
