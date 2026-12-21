const { execFileSync } = require('node:child_process');
const fs = require('node:fs');
const os = require('node:os');
const path = require('node:path');

let root;
beforeAll(() => {
  root = fs.mkdtempSync(path.join(os.tmpdir(), 'poff-mother-'));
  fs.cpSync(path.join(__dirname, '../src/mother'), root, { recursive: true });
  for (const dir of ['news', 'other', 'independent']) fs.mkdirSync(path.join(root, dir));
  fs.writeFileSync(path.join(root, 'independent/poff.node.json'), '{}');
});
afterAll(() => fs.rmSync(root, { recursive: true, force: true }));

function render(item, kind = 'folder', tree = [], shared = null) {
  return JSON.parse(execFileSync('php', [path.join(__dirname, 'php_mother_layout.php')], {
    input: JSON.stringify([root, item, kind, tree, shared]), encoding: 'utf8',
  }));
}

test.each([
  ['', 'news', 'press'],
  ['file-system', 'file-system/Archive', 'files'],
  ['bubble-world', 'bubble-world/Reef', 'bubbles'],
])('%s renders local, inherited and collection layouts', (folder, child, style) => {
  const directory = folder ? folder + '/.layout' : '.layout';
  const tree = [{ name: 'A & B.txt', path: 'A & B.txt' }];
  const local = render(folder, 'folder', tree);
  const nested = render(child, 'folder', tree);
  const file = render(child + '/note.txt', 'text');
  const shared = render('other', 'folder', tree, directory);
  expect(local.sectionBase).toBe(directory);
  expect(shared.storage).toBe('shared');
  expect(shared.choices).toContain(directory);
  for (const page of [local, nested, shared]) {
    expect(page.html).toContain('mother-' + style);
    expect(page.html).toContain('A &amp; B.txt');
    expect(page.html).toContain('A%20%26%20B.txt');
  }
  for (const page of [local, nested, file]) {
    expect(page.css).toBe(directory + '/style.css');
    expect(page.js).toBe(style === 'bubbles' ? directory + '/script.js' : '');
  }
  expect(file.html).toContain('mother-' + style);
  expect(file.html).toContain('File preview');
  expect(file.html).not.toContain('<canvas');
  expect(render(child).html).toMatch(/No entries|empty/);
});

test('root file returns to the front page', () => {
  expect(render('README.md', 'text').html.replaceAll('&#x3D;', '=')).toContain('href="?view=1&amp;path="');
});

test('Mother README offers the same starter and source as the repository', () => {
  const { html } = render('README.md', 'text');
  expect(html).toContain('data-file="README.md"');
  expect(html).toContain('download="index.php"');
  for (const url of [
    'https://eggman4.uber.space/pages/mother-test/actual/.layout/pageoff-starter.bin',
    'https://github.com/eggermann/poff.index_php/tree/dev',
  ]) {
    expect(html).toContain('href="' + url + '"');
    for (const file of ['../README.md', '../src/mother/README.md']) {
      expect(fs.readFileSync(path.join(__dirname, file), 'utf8')).toContain('](' + url + ')');
    }
  }
  expect(render('').html).not.toContain('download="index.php"');
  expect(render('news/README.md', 'text').html).not.toContain('data-file="README.md"');
});

test('a separate Node cannot inherit Mother or select its packages', () => {
  const page = render('independent');
  expect(page.choices).not.toContain('bubble-world/.layout');
  expect(page.html).not.toContain('mother-');
});
