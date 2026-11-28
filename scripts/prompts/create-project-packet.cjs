#!/usr/bin/env node
'use strict';

const fs = require('fs');
const path = require('path');
const crypto = require('crypto');
const { execFileSync } = require('child_process');

// Pass the installed package directory, or install prompt-concator separately.
const packageDirectory = process.argv[2] || 'prompt-concator';
const packageEntry = require.resolve(packageDirectory);
const packageRoot = path.dirname(packageEntry);
const { promptConcator } = require(packageEntry);
const { getFilePaths } = require(path.join(packageRoot, 'src/fileUtils.js'));
const packageMetadata = require(path.join(packageRoot, 'package.json'));
if (packageMetadata.version !== '1.4.2') {
  throw new Error('This packet recipe expects prompt-concator@1.4.2.');
}

const root = path.resolve(__dirname, '../..');
process.chdir(root);
const options = JSON.parse(fs.readFileSync(path.join(__dirname, 'project-packet.config.json'), 'utf8'));
const prompt = fs.readFileSync(path.join(__dirname, 'project-packet-prompt.md'), 'utf8');
const files = getFilePaths(options.patterns, options).sort();
for (const file of files) {
  const relative = path.relative(root, file);
  if (relative.startsWith('..') || path.isAbsolute(relative)) {
    throw new Error(`Source outside project: ${relative}`);
  }
  let cursor = root;
  for (const segment of relative.split(path.sep)) {
    cursor = path.join(cursor, segment);
    if (fs.lstatSync(cursor).isSymbolicLink()) {
      throw new Error(`Symlink source refused: ${relative}`);
    }
  }
  if (!fs.statSync(file).isFile()) throw new Error(`Not a regular source: ${relative}`);
}
if (files.length === 0) throw new Error('No packet sources selected.');

const git = (...args) => execFileSync('git', args, { cwd: root, encoding: 'utf8' }).trimEnd();
const manifest = {
  generatedAt: new Date().toISOString(),
  generator: `prompt-concator@${packageMetadata.version}`,
  branch: git('branch', '--show-current'),
  head: git('rev-parse', 'HEAD'),
  snapshot: 'working tree including uncommitted source changes',
  validation: 'Packet generation only; no application tests, build or runtime entrypoints executed.',
  files: files.map(file => {
    const bytes = fs.readFileSync(file);
    return {
      path: path.relative(root, file).split(path.sep).join('/'),
      bytes: bytes.length,
      sha256: crypto.createHash('sha256').update(bytes).digest('hex'),
    };
  }),
};
manifest.fileCount = files.length;
manifest.sourceBytes = manifest.files.reduce((total, file) => total + file.bytes, 0);

promptConcator(`${prompt}\nSnapshot: ${manifest.generatedAt}; branch ${manifest.branch}; HEAD ${manifest.head}; ${files.length} source files.\n`, {
  ...options,
  onlyPaths: true,
  onlyPathsArgs: files,
});
const packet = fs.readFileSync(options.path);
manifest.packetBytes = packet.length;
manifest.packetSha256 = crypto.createHash('sha256').update(packet).digest('hex');
const manifestPath = options.path.replace(/\.txt$/, '.manifest.json');
fs.writeFileSync(manifestPath, `${JSON.stringify(manifest, null, 2)}\n`);
console.log(JSON.stringify({ packet: options.path, manifest: manifestPath, files: files.length, bytes: packet.length }));
