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

test.each(cases)('candidate runner reports %s without executing the input', (status, args) => {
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
      nodes: 2,
      status,
    });
    expect(fs.readFileSync(candidate, 'utf8')).toBe(content);
    expect(fs.existsSync(marker)).toBe(false);
  } finally {
    fs.rmSync(directory, { recursive: true, force: true });
  }
});
