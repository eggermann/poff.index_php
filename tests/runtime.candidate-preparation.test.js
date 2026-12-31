const crypto = require('crypto');
const fs = require('fs');
const os = require('os');
const path = require('path');
const { spawnSync } = require('child_process');

const runner = path.join(__dirname, '../scripts/runtime/verify-candidate.py');
const apache = process.env.POFF_APACHE_BIN || '/Applications/MAMP/Library/bin/httpd';
const cases = [
  ['prepared', []],
  ...(fs.existsSync(apache) ? [['apache-config-checked', ['--check-config', '--apache', apache]]] : []),
];

test.each(cases.flatMap(([status, args]) => [
  [status, 2, args], [status, 4, [...args, '--four-nodes']],
]))('candidate runner reports %s for %i Nodes without executing the input', (status, nodes, args) => {
  const directory = fs.mkdtempSync(path.join(os.tmpdir(), 'poff-candidate-preparation-'));
  const candidate = path.join(directory, 'index.php');
  const marker = path.join(directory, 'executed');
  const content = `<?php file_put_contents(${JSON.stringify(marker)}, "executed");\n`;

  try {
    fs.writeFileSync(candidate, content);
    const result = spawnSync('python3', [runner, '--candidate', candidate, ...args], { encoding: 'utf8' });
    if (result.status !== 0) throw new Error(result.stderr || String(result.error));
    expect(JSON.parse(result.stdout)).toEqual({
      candidateSha256: crypto.createHash('sha256').update(content).digest('hex'),
      nodes,
      status,
    });
    expect(fs.readFileSync(candidate, 'utf8')).toBe(content);
    expect(fs.existsSync(marker)).toBe(false);
  } finally {
    fs.rmSync(directory, { recursive: true, force: true });
  }
});

test.each([
  ['symlink', (candidate, directory) => {
    const target = path.join(directory, 'target.php');
    fs.writeFileSync(target, `<?php file_put_contents(${JSON.stringify(path.join(directory, 'executed'))}, "executed");\n`);
    fs.symlinkSync(target, candidate);
  }],
  ['directory', (candidate) => fs.mkdirSync(candidate)],
])('candidate runner rejects an index.php %s before preparation', (_name, create) => {
  const directory = fs.mkdtempSync(path.join(os.tmpdir(), 'poff-candidate-rejection-'));
  const candidate = path.join(directory, 'index.php');

  try {
    create(candidate, directory);
    const entries = fs.readdirSync(directory).sort();
    const result = spawnSync('python3', [runner, '--candidate', candidate], { encoding: 'utf8' });
    expect(result.status).toBe(2);
    expect(result.stdout).toBe('');
    expect(result.stderr).toContain('pass a regular, already built index.php');
    expect(fs.existsSync(path.join(directory, 'executed'))).toBe(false);
    expect(fs.readdirSync(directory).sort()).toEqual(entries);
  } finally {
    fs.rmSync(directory, { recursive: true, force: true });
  }
});

test('candidate digest and first-install expectations are checked before starting workers', () => {
  const directory = fs.mkdtempSync(path.join(os.tmpdir(), 'poff-candidate-pin-'));
  try {
    const candidate = path.join(directory, 'index.php');
    const content = 'inert fixture';
    fs.writeFileSync(candidate, content);
    const digest = crypto.createHash('sha256').update(content).digest('hex');
    const invoke = (...args) => spawnSync('python3', [runner, '--candidate', candidate, ...args], { encoding: 'utf8' });
    const prepared = invoke('--sha256', digest);
    expect(prepared.status).toBe(0);
    expect(JSON.parse(prepared.stdout).candidateSha256).toBe(digest);
    const wrong = invoke('--sha256', '0'.repeat(64), '--check-config', '--apache', process.execPath);
    expect(wrong.status).toBe(1);
    expect(wrong.stderr).toContain('does not match the expected SHA-256');
    expect(wrong.stdout).toBe('');
    for (const [args, reason] of [
      [['--sha256', 'abc'], '64 hexadecimal'],
      [['--check-install'], 'requires --execute'],
      [['--parent-id', 'poff_node_' + 'a'.repeat(32)], 'together with --check-install'],
      [['--execute', '--check-install', '--parent-url', 'https://example.org/'], 'together with --check-install'],
    ]) {
      const result = invoke(...args);
      expect(result.status).toBe(2);
      expect(result.stderr).toContain(reason);
    }
  } finally {
    fs.rmSync(directory, { recursive: true, force: true });
  }
});

const phpCgi = process.env.POFF_PHP_CGI_BIN || 'php-cgi';
const hasWorkers = fs.existsSync(apache) && process.getuid?.() !== 0
  && spawnSync(phpCgi, ['-n', '-m']).status === 0 && spawnSync('openssl', ['version']).status === 0;

(hasWorkers ? test : test.skip)('four-Node source fixtures verify signed HTTPS conversion and Host moderation', () => {
  const result = spawnSync('python3', [
    '-B', path.join(__dirname, 'runtime_candidate_source.py'), apache, phpCgi,
  ], { encoding: 'utf8', timeout: 30000 });
  if (result.status !== 0) throw new Error(result.stderr || String(result.error));
  expect(result.stdout).toBe('');
}, 35000);
