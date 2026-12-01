const fs = require('fs');
const os = require('os');
const path = require('path');
const { spawnSync } = require('child_process');

let fixture;
beforeEach(() => { fixture = fs.mkdtempSync(path.join(os.tmpdir(), 'poff-discovery-bounds-')); });
afterEach(() => fs.rmSync(fixture, { recursive: true, force: true }));

function run(root, mode, relative) {
  const result = spawnSync('php', [path.join(__dirname, 'php_discovery_bounds.php'), root, mode, relative || 'converters'], { encoding: 'utf8' });
  if (result.status !== 0) throw new Error(result.stderr || result.stdout);
  expect(result.stderr).toBe('');
  return JSON.parse(result.stdout);
}

function entries(directory, count) {
  fs.mkdirSync(directory, { recursive: true });
  for (let index = 0; index < count; index += 1) fs.writeFileSync(path.join(directory, `item-${index}`), 'x');
}

test('dedicated discovery accepts exact limit, preserves order and rejects overflow without partial catalog', () => {
  const directory = path.join(fixture, 'converters');
  entries(directory, 4998);
  for (const [name, label] of [['a', 'First'], ['z', 'Last']]) {
    fs.mkdirSync(path.join(directory, name));
    fs.writeFileSync(path.join(directory, name, 'converter.json'), JSON.stringify({
      type: 'converter', name, stableId: 'converter/collision', label, engine: 'text-copy',
    }));
  }
  expect(run(fixture, 'directory')).toEqual({ limited: false, labels: ['Last'] });
  fs.writeFileSync(path.join(directory, 'overflow'), 'x');
  expect(run(fixture, 'directory')).toEqual({ limited: true, count: 0 });
  expect(run(fixture, 'catalog')).toEqual({ limited: true, count: 0 });
});

test('Work enumeration bounds raw entries including non-metadata sidecars', () => {
  entries(path.join(fixture, '.works'), 5001);
  expect(run(fixture, 'locations')).toEqual({ limited: true, count: 0 });
});

test('aggregate Work metadata budget rejects otherwise valid individual configs', () => {
  for (let index = 0; index < 5; index += 1) {
    const folder = path.join(fixture, `work-${index}`);
    fs.mkdirSync(folder);
    fs.writeFileSync(path.join(folder, 'poff.config.json'), JSON.stringify({ id: `id-${index}`, blob: 'x'.repeat(7 * 1024 * 1024) }));
  }
  expect(run(fixture, 'locations')).toEqual({ limited: true, count: 0 });
});

test('Work enumeration refuses depth overflow rather than silently missing identities', () => {
  let cursor = fixture;
  for (let depth = 0; depth < 25; depth += 1) {
    cursor = path.join(cursor, 'child');
    fs.mkdirSync(cursor);
  }
  expect(run(fixture, 'locations')).toEqual({ limited: true, count: 0 });
});

test('dedicated directory lookup rejects linked and traversing bases before enumeration', () => {
  const node = path.join(fixture, 'node');
  const outside = path.join(fixture, 'outside');
  fs.mkdirSync(node);
  entries(outside, 5001);
  fs.symlinkSync(outside, path.join(node, 'converters'));
  expect(run(node, 'directory')).toEqual({ limited: false, labels: [] });
  expect(run(node, 'directory', '../outside')).toEqual({ limited: false, labels: [] });
});

test('per-enumeration metadata reuse does not cache moves or visibility across operations', () => {
  fs.mkdirSync(path.join(fixture, 'first'));
  fs.writeFileSync(path.join(fixture, 'first', 'poff.config.json'), JSON.stringify({ id: 'same-work' }));
  expect(run(fixture, 'refresh')).toEqual({ before: ['first'], moved: ['moved'], hidden: [] });
});

test('standalone JSON adapter returns 413 without partial offers or metadata writes', () => {
  entries(path.join(fixture, 'converters'), 5001);
  const result = spawnSync('php', [path.join(__dirname, 'php_discovery_http_adapter.php'), fixture], { encoding: 'utf8' });
  expect(result.status).toBe(0);
  expect(result.stderr).toBe('413');
  expect(JSON.parse(result.stdout)).toEqual({ ok: false, error: 'Folder exceeds the safe tree limits.' });
  expect(fs.existsSync(path.join(fixture, 'poff.config.json'))).toBe(false);
  expect(fs.existsSync(path.join(fixture, 'poff.config.toon'))).toBe(false);
  expect(fs.existsSync(path.join(fixture, 'poff.node.json'))).toBe(false);
});


test('catalog shares one aggregate metadata budget across ordinary Works and excluded legacy directories', () => {
  for (let index = 0; index < 4; index += 1) {
    const folder = path.join(fixture, `work-${index}`);
    fs.mkdirSync(folder);
    fs.writeFileSync(path.join(folder, 'poff.config.json'), JSON.stringify({ id: `id-${index}`, blob: 'x'.repeat(7 * 1024 * 1024) }));
  }
  for (let index = 0; index < 5; index += 1) {
    const folder = path.join(fixture, 'poff', 'converters', `legacy-${index}`);
    fs.mkdirSync(folder, { recursive: true });
    fs.writeFileSync(path.join(folder, 'converter.json'), JSON.stringify({ type: 'converter', engine: 'text-copy', blob: 'x'.repeat(1024 * 1024 - 200) }));
  }
  expect(run(fixture, 'locations').limited).toBe(false);
  expect(run(fixture, 'catalog')).toEqual({ limited: true, count: 0 });
});

test('catalog enumerates Works once and reuses overlapping dedicated directories and metadata', () => {
  fs.writeFileSync(path.join(fixture, 'poff.node.json'), JSON.stringify({ schemaVersion: 1, id: `poff_node_${'a'.repeat(32)}` }));
  for (const name of ['a', 'b']) {
    const folder = path.join(fixture, 'converters', name);
    fs.mkdirSync(folder, { recursive: true });
    fs.writeFileSync(path.join(folder, 'poff.config.json'), JSON.stringify({ id: `work-${name}`, work: { type: 'converter', capabilities: { converter: { engine: 'text-copy' } } } }));
  }
  const result = spawnSync('php', [path.join(__dirname, 'php_converter_routes.php'), 'discovery-metrics', fixture, '{}'], { encoding: 'utf8' });
  expect(result.status).toBe(0);
  expect(result.stderr).toBe('');
  expect(JSON.parse(result.stdout)).toMatchObject({ workEnumerations: 1, directoryReads: 5, configReads: 7, nodeIdentityReads: 1 });
});

test('one discovery validates a repeated private binding once and reads Node identity once', () => {
  const node = path.join(fixture, 'node');
  fs.mkdirSync(node);
  const nodeId = `poff_node_${'b'.repeat(32)}`;
  fs.writeFileSync(path.join(node, 'poff.node.json'), JSON.stringify({ schemaVersion: 1, id: nodeId }));
  const code = "<?php return static fn(array $request): array => ['output' => ['mimeType' => 'text/plain', 'body' => 'ok']];";
  const privateFile = path.join(fixture, 'private-transform.php');
  fs.writeFileSync(privateFile, code);
  for (const name of ['a', 'b']) {
    fs.mkdirSync(path.join(node, name));
    fs.writeFileSync(path.join(node, name, 'poff.config.json'), JSON.stringify({
      id: 'duplicate-work', work: { type: 'converter', capabilities: { converter: {
        engine: 'trusted-php', execution: { file: 'private-transform.php' }, accepts: ['text/plain'], outputs: ['text/plain'], formats: ['txt'], formatMimeTypes: { txt: 'text/plain' },
      } } },
    }));
  }
  const registry = { [`${nodeId}:duplicate-work`]: { path: privateFile, sha256: require('crypto').createHash('sha256').update(code).digest('hex') } };
  const result = spawnSync('php', [path.join(__dirname, 'php_converter_routes.php'), 'discovery-metrics', node, '{}'], { encoding: 'utf8', env: { ...process.env, POFF_CONVERTER_TRUSTED_IMPLEMENTATIONS: JSON.stringify(registry) } });
  expect(result.status).toBe(0);
  expect(result.stderr).toBe('');
  expect(JSON.parse(result.stdout)).toMatchObject({ workEnumerations: 1, nodeIdentityReads: 1, trustedImplementationChecks: 1 });
});
