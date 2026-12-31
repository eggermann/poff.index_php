const { spawnSync } = require('child_process');
const fs = require('fs');
const os = require('os');
const path = require('path');
const crypto = require('crypto');

const ROOT = path.resolve(__dirname, '..');
let fixture;
let nodeA;
let nodeB;
let outside;

beforeEach(() => {
  fixture = fs.realpathSync(fs.mkdtempSync(path.join(os.tmpdir(), 'poff-node-root-')));
  [nodeA, nodeB, outside] = ['node-a', 'node-b', 'server-private'].map(name => path.join(fixture, name));
  for (const [directory, marker] of [[nodeA, 'Node A'], [nodeB, 'Node B private'], [outside, 'Server private']]) {
    fs.mkdirSync(directory);
    fs.writeFileSync(path.join(directory, 'marker.txt'), marker);
  }
});

afterEach(() => fs.rmSync(fixture, { recursive: true, force: true }));

function probe(base, operator = '') {
  const result = spawnSync('php', [path.join(__dirname, 'php_node_root_boundary.php'), nodeA, base, operator], {
    cwd: outside,
    encoding: 'utf8',
  });
  if (result.status !== 0) throw new Error(result.stderr || result.stdout);
  expect(result.stderr).toBe('');
  return JSON.parse(result.stdout);
}

test.each(['sibling', 'server', 'relative', 'missing'])(
  'HTTP base cannot switch viewer, MCP or auth root: %s', variant => {
    const query = { sibling: nodeB, server: outside, relative: '../node-b', missing: '/no-such-node' }[variant];
    const snapshots = [nodeB, outside].map(directory => fs.readFileSync(path.join(directory, 'marker.txt'), 'utf8'));
    expect(probe(query)).toEqual({
      root: nodeA,
      viewerMarker: 'Node A',
      mcpMarker: 'Node A',
      authScope: crypto.createHash('sha1').update(nodeA).digest('hex'),
    });
    expect([nodeB, outside].map(directory => fs.readFileSync(path.join(directory, 'marker.txt'), 'utf8'))).toEqual(snapshots);
  },
);

test('trusted operator constant selects a Node and takes precedence over HTTP base', () => {
  expect(probe(outside, nodeB)).toEqual({
    root: nodeB,
    viewerMarker: 'Node B private',
    mcpMarker: 'Node B private',
    authScope: crypto.createHash('sha1').update(nodeB).digest('hex'),
  });
});

test.each([false, true])('editor metadata stays on the selected root with a different working directory (override %s)', override => {
  const expected = override ? nodeB : nodeA;
  const other = override ? nodeA : nodeB;
  const result = spawnSync('php', [
    path.join(__dirname, 'php_node_root_boundary.php'), nodeA, other, override ? nodeB : '', 'config',
  ], { cwd: outside, env: { ...process.env, POFF_TEST_AUTH_BYPASS: '1' }, encoding: 'utf8' });
  if (result.status !== 0) throw new Error(result.stderr || result.stdout);
  expect(result.stderr).toBe('');
  const { config } = JSON.parse(result.stdout);
  const metadata = path.join(expected, '.works', 'marker.txt.config.json');
  expect(fs.existsSync(metadata)).toBe(true);
  expect(JSON.parse(fs.readFileSync(metadata, 'utf8')).id).toBe(config.id);
  for (const dir of [other, outside]) expect(fs.readdirSync(dir)).toEqual(['marker.txt']);
});

test.each(['default', 'operator', 'missing'])('standalone layout helpers stay on the selected root (%s)', mode => {
  for (const dir of [nodeA, nodeB, fixture]) {
    fs.mkdirSync(path.join(dir, 'album/.layout'), { recursive: true });
    fs.mkdirSync(path.join(dir, 'album/room'));
    fs.writeFileSync(path.join(dir, 'album/.layout/style.css'), 'body{}');
    fs.writeFileSync(path.join(dir, 'album/poff.config.json'), JSON.stringify({ categories: [path.basename(dir)] }));
  }
  fs.mkdirSync(path.join(fixture, 'src'));
  fs.mkdirSync(path.join(fixture, 'build'));
  fs.writeFileSync(path.join(fixture, 'build/BuildConfig.php'), '');
  const expected = mode === 'operator' ? nodeB : nodeA;
  fs.mkdirSync(path.join(expected, 'child/album/.layout'), { recursive: true });
  fs.writeFileSync(path.join(expected, 'child/poff.node.json'), '{}');
  fs.writeFileSync(path.join(expected, 'child/poff.config.json'), JSON.stringify({ categories: ['child'] }));
  const override = mode === 'missing' ? path.join(fixture, 'missing') : mode === 'operator' ? nodeB : '';
  const result = spawnSync('php', [
    path.join(__dirname, 'php_node_root_boundary.php'), nodeA, outside, override, 'layout',
  ], { cwd: outside, encoding: 'utf8' });
  expect(result.status).toBe(0);
  expect(result.stderr).toBe('');
  expect(JSON.parse(result.stdout)).toEqual({
    root: expected, hint: expected, layout: path.join(expected, 'album/.layout'), child: null,
    categories: [path.basename(expected)], inherited: 'album/.layout',
  });
});

test('the single-file adapter resolves one operator root before editor dispatch', () => {
  const builder = fs.readFileSync(path.join(ROOT, 'build/build.php'), 'utf8');
  expect(builder.match(/cmsHandleEditAction\([^)]*\);/g)).toEqual(['cmsHandleEditAction($baseDir);']);
  expect(builder.indexOf('cmsHandleEditAction($baseDir);')).toBeGreaterThan(builder.indexOf('$baseDir = ($resolvedBaseDir'));
});

test('a valid editor token in the working directory cannot edit the operator-selected Node', () => {
  const env = { ...process.env, POFF_TEST_AUTH_BYPASS: '0', POFF_AUTH_STATE_DIR: path.join(fixture, 'registry') };
  function issue(dir) {
    fs.writeFileSync(path.join(dir, '.poff-auth.php'), "<?php return ['passwordHash'=>'fixture-only'];");
    const result = spawnSync('php', [path.join(__dirname, 'php_host.php'), dir], {
      cwd: dir, input: JSON.stringify({ fixture: 'owner' }), env, encoding: 'utf8',
    });
    if (result.status !== 0) throw new Error(result.stderr);
    return JSON.parse(result.stdout);
  }
  const foreign = issue(outside);
  const owner = issue(nodeB);
  function readConfig(token) {
    const result = spawnSync('php', [
      path.join(__dirname, 'php_node_root_boundary.php'), nodeA, outside, nodeB, 'config',
    ], { cwd: outside, input: token, env, encoding: 'utf8' });
    if (result.status !== 0) throw new Error(result.stderr);
    return JSON.parse(result.stdout);
  }
  expect(readConfig(foreign).allowed).toBe(false);
  expect(fs.existsSync(path.join(nodeB, '.works'))).toBe(false);
  expect(readConfig(owner).allowed).toBe(true);
  expect(fs.existsSync(path.join(nodeB, '.works', 'marker.txt.config.json'))).toBe(true);
  expect(fs.existsSync(path.join(outside, '.works'))).toBe(false);
});
