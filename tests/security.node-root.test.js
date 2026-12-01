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
