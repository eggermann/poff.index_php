const fs = require('fs');
const os = require('os');
const path = require('path');
const { spawnSync } = require('child_process');

test('local editor conversion shares process-wide slots and releases them for reuse', () => {
  const root = fs.mkdtempSync(path.join(os.tmpdir(), 'poff-editor-converter-slots-'));
  try {
    fs.writeFileSync(path.join(root, 'source.txt'), 'unchanged');
    const result = spawnSync('php', [path.join(__dirname, 'php_converter_editor_slots.php'), root], { encoding: 'utf8' });
    if (result.status !== 0) throw new Error(result.stderr || result.stdout);
    expect(result.stderr).toBe('');
    expect(JSON.parse(result.stdout)).toEqual({
      blocked: true, resumed: true, exactPixelBoundary: true, pixelOverflow: false, edgeOverflow: false,
    });
    expect(fs.readFileSync(path.join(root, 'source.txt'), 'utf8')).toBe('unchanged');
  } finally {
    fs.rmSync(root, { recursive: true, force: true });
  }
});
