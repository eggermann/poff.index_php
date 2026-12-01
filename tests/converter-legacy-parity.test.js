const path = require('path');
const { spawnSync } = require('child_process');
const expected = require('./legacy-transform-contract.json');
function probe(mode) {
  const result = spawnSync('php', [path.join(__dirname, 'php_legacy_transformations.php'), mode], { encoding: 'utf8' });
  expect(result.status).toBe(0);
  expect(result.stderr).toBe('');
  return JSON.parse(result.stdout);
}
test('legacy text/editor output bytes, MIME, names, draft and sanitized typography remain unchanged', () => {
  expect(probe('legacy')).toEqual(expected);
});
test('canonical local and offered text profiles preserve the corresponding legacy transformation', () => {
  for (const [index, row] of probe('canonical').entries()) {
    expect(row.legacy).toEqual(expected[index].legacy);
    expect(row.local).toEqual(row.legacy);
    expect(row.offered).toEqual(row.legacy);
  }
});


test('legacy and canonical CLI image operations match PNG/JPEG/WebP bytes at all quality settings', () => {
  const result = spawnSync('php', ['-n', path.join(__dirname, 'php_legacy_transformations.php'), 'image'], { encoding: 'utf8', env: { ...process.env, POFF_ENABLE_IMAGEMAGICK_CLI: '1' } });
  expect(result.status).toBe(0);
  expect(result.stderr).toBe('');
  const rows = JSON.parse(result.stdout);
  expect(rows).toHaveLength(12);
  for (const row of rows) {
    expect(row.legacy.bodyBase64).toBeTruthy();
    expect(row.local).toEqual(row.legacy);
    expect(row.offered).toEqual(row.legacy);
  }
});
