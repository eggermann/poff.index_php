const fs = require('fs');
const path = require('path');
const os = require('os');
const { spawn, execFileSync } = require('child_process');

test('recovery skips a lease being initialized but blocks an abandoned empty lease', () => {
  const root = fs.mkdtempSync(path.join(os.tmpdir(), 'poff-upload-init-'));
  try {
    const result = execFileSync('php', [
      path.join(__dirname, 'php_upload_atomic_writer.php'), root, '', 'initializing-lease',
    ], { cwd: root, encoding: 'utf8' });
    expect(JSON.parse(result)).toEqual({ active: true, abandoned: false });
    expect(fs.readdirSync(root).sort()).toEqual(['.poff-upload-abcdef123456', '.poff-upload-abcdef123456.lease']);
  } finally {
    fs.rmSync(root, { recursive: true, force: true });
  }
});

test('concurrent uploads publish complete files and preserve existing permissions', async () => {
  const root = fs.mkdtempSync(path.join(os.tmpdir(), 'poff-upload-atomic-'));
  const target = path.join(root, 'node');
  fs.mkdirSync(target);
  const versions = ['A', 'B', 'C'].map(value => Buffer.alloc(1024 * 1024, value));
  fs.writeFileSync(path.join(target, 'public.txt'), versions[2], { mode: 0o640 });
  const workers = [];
  try {
    for (let index = 0; index < 2; index += 1) {
      const source = path.join(root, `source-${index}.txt`);
      fs.writeFileSync(source, versions[index]);
      const process = spawn('php', [path.join(__dirname, 'php_upload_atomic_writer.php'), target, source]);
      let stdout = '';
      let stderr = '';
      process.stdout.on('data', chunk => { stdout += chunk; });
      process.stderr.on('data', chunk => { stderr += chunk; });
      const worker = { process, done: false, stderr: () => stderr, stdout: () => stdout };
      process.on('close', () => { worker.done = true; });
      workers.push(worker);
    }
    let reads = 0;
    const deadline = Date.now() + 5000;
    while (workers.some(worker => !worker.done) && Date.now() < deadline) {
      const observed = fs.readFileSync(path.join(target, 'public.txt'));
      expect(versions.some(version => observed.equals(version))).toBe(true);
      reads += 1;
      await new Promise(resolve => setImmediate(resolve));
    }
    expect(reads).toBeGreaterThan(0);
    for (const worker of workers) {
      expect(worker.done).toBe(true);
      expect(worker.stderr()).toBe('');
      expect(worker.process.exitCode).toBe(0);
      expect(JSON.parse(worker.stdout())).toEqual({ ok: true });
    }
    expect(fs.statSync(path.join(target, 'public.txt')).mode & 0o777).toBe(0o640);
    expect(fs.readdirSync(target)).toEqual(['public.txt']);
  } finally {
    for (const worker of workers) if (!worker.done) worker.process.kill();
    fs.rmSync(root, { recursive: true, force: true });
  }
}, 10000);

test('publication sees a new inode when the upload replaces an empty stage', () => {
  const dir = fs.mkdtempSync(path.join(os.tmpdir(), 'poff-stage-replaced-'));
  try {
    const source = path.join(dir, 'input.txt');
    fs.writeFileSync(source, 'published bytes');
    const result = execFileSync('php', [path.join(__dirname, 'php_upload_atomic_writer.php'),
      dir, source, 'stage-replaced'], { encoding: 'utf8' });
    expect(JSON.parse(result).errors).toEqual([]);
    expect(fs.readFileSync(path.join(dir, 'public.txt'), 'utf8')).toBe('published bytes');
  } finally {
    fs.rmSync(dir, { recursive: true, force: true });
  }
});
