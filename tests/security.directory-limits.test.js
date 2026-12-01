const { spawnSync } = require('child_process');
const fs = require('fs');
const os = require('os');
const path = require('path');

const ROOT = path.join(__dirname, '..');

function createOversizedFolder(folder) {
  fs.mkdirSync(folder, { recursive: true });
  for (let index = 0; index <= 5000; index += 1) {
    fs.writeFileSync(path.join(folder, `entry-${index}.txt`), 'x');
  }
}

test('navigation fails closed when a directory exceeds its entry limit', () => {
  const root = fs.mkdtempSync(path.join(os.tmpdir(), 'poff-nav-entry-limit-'));
  try {
    createOversizedFolder(root);
    const result = spawnSync('php', [path.join(ROOT, 'tests/php_render_nav_unconfigured_tree.php'), root], {
      cwd: ROOT,
      encoding: 'utf8',
    });
    if (result.status !== 0) throw new Error(result.stderr);
    expect(result.status).toBe(0, result.stderr);
    expect(result.stderr).toBe('');
    expect(result.stdout).toContain('Directory exceeds the navigation entry limit.');
    expect(result.stdout).not.toContain('entry-0.txt');
  } finally {
    fs.rmSync(root, { recursive: true, force: true });
  }
});

test('bulk conversion rejects oversized folders before converting entries', () => {
  const root = fs.mkdtempSync(path.join(os.tmpdir(), 'poff-bulk-entry-limit-'));
  const folder = path.join(root, 'album');
  try {
    fs.writeFileSync(path.join(root, '.edit.allow'), '');
    createOversizedFolder(folder);
    fs.writeFileSync(path.join(folder, 'poff.config.json'), JSON.stringify({ type: 'folder', folderName: 'album', tree: [] }));
    const result = spawnSync('php', [
      path.join(ROOT, 'tests/php_converter_routes.php'),
      'bulk-convert',
      root,
      JSON.stringify({ path: 'album', converter: { id: 'converter/convert-image' } }),
    ], { cwd: ROOT, encoding: 'utf8', env: { ...process.env, POFF_TEST_AUTH_BYPASS: '1' } });
    if (result.status !== 0) throw new Error(result.stderr);
    expect(result.status).toBe(0, result.stderr);
    expect(result.stderr).toBe('');
    expect(JSON.parse(result.stdout)).toEqual(expect.objectContaining({
      ok: false,
      error: 'Folder contains more entries than the export limit.',
    }));
    expect(fs.readdirSync(folder)).toHaveLength(5002);
  } finally {
    fs.rmSync(root, { recursive: true, force: true });
  }
});

test('recursive deletion refuses an oversized tree without deleting files', () => {
  const root = fs.mkdtempSync(path.join(os.tmpdir(), 'poff-delete-entry-limit-'));
  const folder = path.join(root, 'large-tree');
  try {
    createOversizedFolder(folder);
    const result = spawnSync('php', [path.join(ROOT, 'tests/php_delete_directory_limit.php'), folder], {
      cwd: ROOT,
      encoding: 'utf8',
    });
    expect(result.status).toBe(0);
    expect(result.stderr).toBe('');
    expect(JSON.parse(result.stdout)).toEqual({ deleted: false, exists: true, fileCount: 5001 });
  } finally {
    fs.rmSync(root, { recursive: true, force: true });
  }
});

test.each([4999, 5000])('delete preflight agrees with execution at %i children', count => {
  const root = fs.mkdtempSync(path.join(os.tmpdir(), 'poff-delete-exact-limit-'));
  const folder = path.join(root, 'tree');
  fs.mkdirSync(folder);
  try {
    for (let index = 0; index < count; index += 1) fs.writeFileSync(path.join(folder, `${index}.txt`), 'x');
    const result = spawnSync('php', [path.join(ROOT, 'tests/php_delete_directory_limit.php'), folder], { encoding: 'utf8' });
    expect(result.status).toBe(0);
    expect(result.stderr).toBe('');
    const expected = count === 4999
      ? { deleted: true, exists: false, fileCount: 0 }
      : { deleted: false, exists: true, fileCount: 5000 };
    expect(JSON.parse(result.stdout)).toEqual(expected);
  } finally {
    fs.rmSync(root, { recursive: true, force: true });
  }
});

test.each([24, 25])('delete preflight agrees with execution at depth %i', depth => {
  const root = fs.mkdtempSync(path.join(os.tmpdir(), 'poff-delete-depth-limit-'));
  const folder = path.join(root, 'tree');
  fs.mkdirSync(folder);
  fs.writeFileSync(path.join(folder, 'keep.txt'), 'keep unless entire tree is accepted');
  let cursor = folder;
  for (let index = 0; index < depth; index += 1) {
    cursor = path.join(cursor, 'child');
    fs.mkdirSync(cursor);
  }
  try {
    const result = spawnSync('php', [path.join(ROOT, 'tests/php_delete_directory_limit.php'), folder], { encoding: 'utf8' });
    expect(result.status).toBe(0);
    expect(result.stderr).toBe('');
    expect(JSON.parse(result.stdout)).toEqual(depth === 24
      ? { deleted: true, exists: false, fileCount: 0 }
      : { deleted: false, exists: true, fileCount: 2 });
    if (depth === 25) expect(fs.existsSync(path.join(folder, 'keep.txt'))).toBe(true);
  } finally {
    fs.rmSync(root, { recursive: true, force: true });
  }
});
