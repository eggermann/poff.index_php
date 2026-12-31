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
    'https://github.com/eggermann/poff.index_php/releases/download/v1.0.1/index.php',
    'https://github.com/eggermann/poff.index_php/tree/v1.0.1',
  ]) {
    expect(html).toContain('href="' + url + '"');
    for (const file of ['../README.md', '../src/mother/README.md']) {
      expect(fs.readFileSync(path.join(__dirname, file), 'utf8')).toContain('](' + url + ')');
    }
  }
  expect(render('').html).toContain('download="index.php"');
  expect(render('news').html).not.toContain('download="index.php"');
  expect(render('news/README.md', 'text').html).not.toContain('data-file="README.md"');
});

test('a separate Node cannot inherit Mother or select its packages', () => {
  const page = render('independent');
  expect(page.choices).not.toContain('bubble-world/.layout');
  expect(page.html).not.toContain('mother-');
});

test('German guide is accessible from the README and keeps the same download and source', () => {
  const markdown = fs.readFileSync(path.join(root, 'README.de.md'), 'utf8');
  const snapshot = (file) => execFileSync('php', [
    path.join(__dirname, 'php_render_viewer.php'), root, file, JSON.stringify({ mode: 'snapshot' }),
  ], { encoding: 'utf8', cwd: root });
  const english = snapshot('README.md');
  expect(english).toContain('href="?view=1&amp;file=README.de.md"');
  const html = snapshot('README.de.md');
  expect(html).toContain('mother-press');
  expect(html).toContain('<h1>PageOff mit einer Datei starten</h1>');
  expect(html).toContain('<strong>Live preview</strong>');
  expect(fs.existsSync(path.join(root, '.layout/README.de.html'))).toBe(false);
  for (const url of [
    'https://github.com/eggermann/poff.index_php/releases/download/v1.0.1/index.php',
    'https://github.com/eggermann/poff.index_php/tree/v1.0.1',
    'http://localhost:8888/mein-pageoff/',
    'http://127.0.0.1:8080/',
  ]) {
    expect(html).toContain('href="' + url + '"');
    expect(markdown).toContain('](' + url + ')');
  }
});
