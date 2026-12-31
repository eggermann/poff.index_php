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
      unknownDimensionsRejected: true,
    });
    expect(fs.readFileSync(path.join(root, 'source.txt'), 'utf8')).toBe('unchanged');
  } finally {
    fs.rmSync(root, { recursive: true, force: true });
  }
});

test('ImageMagick output reader caps growth after initial size check and rejects links', () => {
  const result = spawnSync('php', [path.join(__dirname, 'php_image_output_limit.php')], { encoding: 'utf8' });
  if (result.status !== 0) throw new Error(result.stderr || result.stdout);
  expect(result.stderr).toBe('');
  expect(JSON.parse(result.stdout)).toEqual({
    exactBoundaryAccepted: true,
    linkedOutputRejected: true,
    growthRejected: true,
    growthBytesRead: 17,
    growthBytesServed: 17,
  });
});

test('native ImageMagick refuses resource limits that report success but do not take effect', () => {
  const result = spawnSync('php', ['-n', path.join(__dirname, 'php_converter_imagick_limits.php')], { encoding: 'utf8' });
  if (result.status !== 0) throw new Error(result.stderr || result.stdout);
  expect(result.stderr).toBe('');
  expect(JSON.parse(result.stdout)).toEqual({
    acceptedAndRestored: true,
    sequenceLimitApplied: true,
    ignoredLimitRejected: true,
  });
});

test('ImageMagick CLI receives the bounded sequence limit', () => {
  const root = fs.mkdtempSync(path.join(os.tmpdir(), 'poff-image-sequence-limit-'));
  try {
    const result = spawnSync('php', [path.join(__dirname, 'php_image_sequence_limit.php'), root], { encoding: 'utf8' });
    if (result.status !== 0) throw new Error(result.stderr || result.stdout);
    expect(result.stderr).toBe('');
  expect(JSON.parse(result.stdout)).toEqual({
    outputCreated: true,
    sequenceLimit: '17',
    temporaryDirectoryPrivate: true,
    temporaryDirectoryRemoved: true,
  });
  } finally {
    fs.rmSync(root, { recursive: true, force: true });
  }
});

// Opt in with a matching PHP CLI and extension. Never change the installed php.ini or server.
const nativePhp = process.env.POFF_TEST_IMAGICK_PHP;
(nativePhp ? test : test.skip)('native Imagick restores resource limits on success and failure', () => {
  const root = fs.mkdtempSync(path.join(os.tmpdir(), 'poff-native-imagick-'));
  try {
    const extension = process.env.POFF_TEST_IMAGICK_EXTENSION || 'imagick';
    const result = spawnSync(nativePhp, ['-n', '-d', 'extension=' + extension, path.join(__dirname, 'php_native_imagick.php')], {
      cwd: root, timeout: 10000, encoding: 'utf8',
      env: { PATH: process.env.PATH, HOME: root, TMPDIR: root, MAGICK_TEMPORARY_PATH: root },
    });
    if (result.status !== 0) throw new Error(result.stderr || result.stdout || String(result.error));
    expect(result.stderr).toBe('');
    expect(JSON.parse(result.stdout)).toEqual({
      converted: true, restored: true, missingRejected: true, restoredOnFailure: true,
      stricterCeiling: true, convertedAgain: true, restrictedRestored: true, temporaryRegistryUnchanged: true,
    });
    expect(fs.readdirSync(root)).toEqual([]);
  } finally {
    fs.rmSync(root, { recursive: true, force: true });
  }
});
