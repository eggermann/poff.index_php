const { execFile } = require('node:child_process');
const fs = require('node:fs');
const os = require('node:os');
const path = require('node:path');

const helper = path.resolve(__dirname, '../scripts/runtime/setup-editor.php');
let root;

beforeEach(() => {
  root = fs.mkdtempSync(path.join(os.tmpdir(), 'pageoff-editor-setup-'));
  fs.writeFileSync(path.join(root, 'index.php'), 'inert fixture');
});
afterEach(() => fs.rmSync(root, { recursive: true, force: true }));

// Keep the one-time password out of assertion output, including failure reports.
function install() {
  return new Promise((resolve) => {
    execFile('php', ['-n', helper, root], { timeout: 10000 }, (error, stdout, stderr) => {
      resolve({
        status: error ? error.code : 0,
        silent: stdout === '',
        issuedOnce: /^[a-f0-9]{40}\n$/.test(stdout) && !stderr.includes(stdout.trim()),
      });
    });
  });
}

test.each(['.poff-auth.php', 'auth.config.php'])('setup preserves existing %s and dangling links', async name => {
  const config = path.join(root, name);
  fs.writeFileSync(config, 'existing');
  expect(await install()).toMatchObject({ status: 1, silent: true });
  expect(fs.readFileSync(config, 'utf8')).toBe('existing');
  fs.unlinkSync(config);
  fs.symlinkSync('absent', config);
  expect(await install()).toMatchObject({ status: 1, silent: true });
  expect(fs.readlinkSync(config)).toBe('absent');
  expect(fs.readdirSync(root).sort()).toEqual([name, 'index.php']);
});

test('setup requires a regular entrypoint in the requested directory', async () => {
  const entry = path.join(root, 'index.php');
  fs.renameSync(entry, path.join(root, 'target'));
  expect(await install()).toMatchObject({ status: 2, silent: true });
  fs.symlinkSync('target', entry);
  expect(await install()).toMatchObject({ status: 2, silent: true });
  expect(fs.readdirSync(root).sort()).toEqual(['index.php', 'target']);
});

test('concurrent initial setup publishes one private configuration and issues one password', async () => {
  const runs = await Promise.all(Array.from({ length: 4 }, install));
  expect(runs.filter(run => run.status === 0 && run.issuedOnce)).toHaveLength(1);
  expect(runs.filter(run => run.status === 1 && run.silent)).toHaveLength(3);
  expect(fs.readdirSync(root).sort()).toEqual(['.poff-auth.php', 'index.php']);
  const config = fs.lstatSync(path.join(root, '.poff-auth.php'));
  expect(config.isFile()).toBe(true);
  expect(config.mode & 0o777).toBe(0o600);
  expect(config.nlink).toBe(1);
});
