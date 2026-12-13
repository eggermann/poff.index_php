const fs = require('fs');
const path = require('path');
const os = require('os');
const { spawn, spawnSync } = require('child_process');

const PROBE = path.join(__dirname, 'php_concurrent_move.php');
function run(root, mode) {
  const result = spawnSync('php', [PROBE, root, mode], { encoding: 'utf8' });
  if (result.status !== 0) throw new Error(result.stderr || result.stdout);
  expect(result.stderr).toBe('');
  return JSON.parse(result.stdout);
}

test('concurrent moves to one parent retain both Work identities and tree metadata', async () => {
  const root = fs.mkdtempSync(path.join(os.tmpdir(), 'poff-concurrent-move-'));
  const workers = [];
  try {
    const ids = run(root, 'prepare');
    const names = ['left.txt', 'right.txt'];
    const results = names.map(name => {
      const child = spawn('php', [PROBE, root, 'move', name]);
      workers.push(child);
      return new Promise((resolve, reject) => {
        let stdout = '';
        let stderr = '';
        child.stdout.on('data', chunk => { stdout += chunk; });
        child.stderr.on('data', chunk => { stderr += chunk; });
        child.on('error', reject);
        child.on('close', code => {
          if (code !== 0 || stderr) reject(new Error(stderr || stdout));
          else resolve(JSON.parse(stdout));
        });
      });
    });
    const deadline = Date.now() + 3000;
    while (names.some(name => !fs.existsSync(path.join(root, `.ready-${name}`))) && Date.now() < deadline) {
      await new Promise(resolve => setTimeout(resolve, 10));
    }
    expect(names.every(name => fs.existsSync(path.join(root, `.ready-${name}`)))).toBe(true);
    fs.writeFileSync(path.join(root, '.start'), 'go');
    const moved = await Promise.all(results);
    for (const result of moved) expect(result.errors).toEqual([]);
    const final = run(root, 'inspect');
    expect(final.ids).toEqual(ids);
    for (const name of names) {
      expect(final.tree).toContainEqual(expect.objectContaining({ name, title: `Custom ${name}` }));
      expect(fs.existsSync(path.join(root, name))).toBe(false);
      expect(fs.readFileSync(path.join(root, 'destination', name), 'utf8')).toBe(name);
    }
  } finally {
    for (const child of workers) if (child.exitCode === null) child.kill();
    fs.rmSync(root, { recursive: true, force: true });
  }
});

test('concurrent moves of one Work to different parents produce one stable placement', async () => {
  const root = fs.mkdtempSync(path.join(os.tmpdir(), 'poff-same-work-move-'));
  const workers = [];
  try {
    const { id } = run(root, 'prepare-same');
    const destinations = ['left', 'right'];
    const results = destinations.map(destination => {
      const child = spawn('php', [PROBE, root, 'move-same', destination]);
      workers.push(child);
      return new Promise((resolve, reject) => {
        let stdout = '';
        let stderr = '';
        child.stdout.on('data', chunk => { stdout += chunk; });
        child.stderr.on('data', chunk => { stderr += chunk; });
        child.on('error', reject);
        child.on('close', code => {
          if (code !== 0 || stderr) reject(new Error(stderr || stdout));
          else resolve(JSON.parse(stdout));
        });
      });
    });
    const deadline = Date.now() + 3000;
    while (destinations.some(name => !fs.existsSync(path.join(root, `.ready-same-${name}`))) && Date.now() < deadline) {
      await new Promise(resolve => setTimeout(resolve, 10));
    }
    expect(destinations.every(name => fs.existsSync(path.join(root, `.ready-same-${name}`)))).toBe(true);
    fs.writeFileSync(path.join(root, '.start-same'), 'go');
    const moved = await Promise.all(results);
    expect(moved.filter(result => result.errors.length === 0)).toHaveLength(1);
    expect(moved.filter(result => result.errors.length > 0)).toHaveLength(1);
    const final = run(root, 'inspect-same');
    const placedIn = Object.keys(final.placements);
    expect(placedIn).toHaveLength(1);
    expect(final.placements[placedIn[0]]).toBe(id);
    expect(fs.readFileSync(path.join(root, placedIn[0], 'race.txt'), 'utf8')).toBe('single source');
    expect(fs.existsSync(path.join(root, 'race.txt'))).toBe(false);
  } finally {
    for (const child of workers) if (child.exitCode === null) child.kill();
    fs.rmSync(root, { recursive: true, force: true });
  }
});
