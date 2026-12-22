const { execFileSync } = require('node:child_process');
const fs = require('node:fs');
const os = require('node:os');
const path = require('node:path');

const parent = 'https://example.org/mother/';
const id = 'poff_node_' + 'a'.repeat(32);
let root;

beforeEach(() => {
  root = fs.mkdtempSync(path.join(os.tmpdir(), 'poff-parent-'));
});
afterEach(() => fs.rmSync(root, { recursive: true, force: true }));

// Source helpers only. Every PHP invocation represents a new request.
function run(action, url = parent, nodeId = id) {
  return JSON.parse(execFileSync('php', ['-r', `
    require 'build/BuildMetadata.php';
    require 'src/includes/viewer/utils.php';
    require 'src/includes/MediaType.php';
    require 'src/includes/Worktype.php';
    require 'src/includes/PoffConfig.php';
    require 'src/includes/viewer/edit/delete.php';
    $root = realpath($argv[1]);
    define('POFF_BASE_DIR', $root);
    try {
        $parent = BuildMetadata::starterParent($argv[2], $argv[3]);
    } catch (InvalidArgumentException $e) {
        echo '"invalid"';
        exit;
    }
    if ($parent !== null) {
        define('POFF_STARTER_ROOT', $root);
        define('POFF_STARTER_PARENT', $parent);
    }
    echo json_encode(${action}, JSON_THROW_ON_ERROR);
  `, '--', root, url, nodeId], { cwd: path.join(__dirname, '..'), encoding: 'utf8' }));
}

const ensure = 'PoffConfig::ensure($root)["tree"]';

function renderFolder(tree) {
  return JSON.parse(execFileSync('php', [path.join(__dirname, 'php_mother_layout.php')], {
    input: JSON.stringify([root, '', 'folder', tree, null]), encoding: 'utf8',
  })).html;
}

test('the default folder separates the parent disclosure from ordinary Works', () => {
  const [link] = run(ensure);
  const item = { ...link, isParentLink: true, pageLink: link.linkUrl };
  const empty = renderFolder([item]);
  expect(empty).toContain('<details class="folder-parent-link" open>');
  expect(empty).toContain('href="' + parent + '" target="_blank" rel="noopener noreferrer"');
  expect(empty).toContain('<code>' + id + '</code>');
  expect(empty).toContain('0 entries');
  expect(empty).not.toContain('folder-view-card');

  const file = { name: 'note.txt', path: 'note.txt', type: 'file' };
  const mixed = renderFolder([file, item]);
  expect(mixed).toContain('<details class="folder-parent-link">');
  expect(mixed).toContain('1 entry');
  expect(mixed).toContain('note.txt');
  expect(mixed.split('href="' + parent + '"')).toHaveLength(2);
  expect(mixed).not.toContain('folder-view-card--parentlink');
  expect(renderFolder([file])).not.toContain('folder-parent-link');
});

test('a fresh starter has one persistent, removable parent and no implicit trust', () => {
  const tree = run(ensure);
  expect(tree).toEqual([expect.objectContaining({
    name: 'Mother', type: 'parentlink', kind: 'link', visible: true,
    linkUrl: parent, remoteNodeId: id, externalNode: true,
    poffNode: { protocol: 'poff-node/1', nodeId: id, baseUrl: parent },
  })]);
  expect(run(ensure)).toEqual(tree);
  expect(run('PoffConfig::read($root)["tree"]')).toEqual(tree);
  expect(run('PoffRemoteNodeAddresses::load($root)')).toEqual([]);
  expect(run('PoffNodeIdentity::read($root)')).toBeNull();
  expect(run('cmsResolveConfiguredRemoteTreeReference($root, "Mother")["hasStableNodeReference"]')).toBe(true);
  const nav = execFileSync('php', [path.join(__dirname, 'php_render_nav.php'), root, '', 'edit'], { encoding: 'utf8' });
  expect(nav).toContain('data-external-folder-url="' + parent + '"');
  expect(nav).toContain('data-nav-unmount="1"');
  expect(run('cmsDeleteTarget($root, "Mother", true)')).toMatchObject({ unmounted: true, errors: [] });
  expect(run(ensure)).toEqual([]);
});

test('confirmed addresses supersede the download URL, without rewriting the source', () => {
  expect(run('PoffRemoteNodeAddresses::parentLinkUrl([$argv[3] => "https://new.example.org/"], PoffConfig::ensure($root)["tree"][0])'))
    .toBe('https://new.example.org/');
  expect(run(ensure)[0].linkUrl).toBe(parent);
  expect(run('cmsConfiguredTreeDirectLinkTarget(PoffConfig::ensure($root)["tree"][0])')).toBe(parent);
});

test('existing configurations, ordinary builds and nested folders are left alone', () => {
  fs.mkdirSync(path.join(root, 'nested'));
  expect(run('PoffConfig::ensure($root . "/nested")["tree"]')).toEqual([]);
  expect(run(ensure, '', '').map(item => item.name)).toEqual(['nested']);
  expect(run(ensure).map(item => item.name)).toEqual(['nested']);
});

test('a Node with an existing identity does not acquire a parent', () => {
  run('PoffNodeIdentity::ensure($root)');
  expect(run(ensure)).toEqual([]);
});

test.each([true, false])('a physical Mother is kept separate, already present = %s', before => {
  if (!before) run(ensure);
  fs.writeFileSync(path.join(root, 'Mother'), 'local');
  const tree = run(ensure);
  expect(tree).toHaveLength(2);
  expect(tree.find(item => item.name === 'Mother')).not.toHaveProperty('linkUrl');
  expect(tree.find(item => item.type === 'parentlink').name).not.toBe('Mother');
  expect(run(ensure)).toEqual(tree);
});

test.each([
  ['', id], [parent, ''], [parent, id + '<br>'],
  ['http://example.org/', id], ['https://user:pass@example.org/', id],
  [parent + '?token=private', id], [parent + '#private', id],
])('rejects invalid or private starter metadata %s', (url, nodeId) => {
  expect(run(ensure, url, nodeId)).toBe('invalid');
});
