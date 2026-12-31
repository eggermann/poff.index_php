const fs = require('fs');
const path = require('path');
const { spawnSync } = require('child_process');
const root = path.join(__dirname, '..');
const expected = require('./converter-api-contract.json');

function probe(mode) {
  const result = spawnSync('php', [path.join(__dirname, 'php_converter_composition.php'), mode], { encoding: 'utf8', cwd: root });
  expect(result.status).toBe(0);
  expect(result.stderr).toBe('');
  return JSON.parse(result.stdout);
}

test('modular Converter facade preserves public signatures, constants and legacy selection', () => {
  // The create-converter adapter rechecks access under the Node lock and
  // calls the lock-held variant with the same arguments as the original.
  expect(probe('source')).toEqual({
    ...expected,
    methods: {
      ...expected.methods,
      ensureVisibleConverterFolderLocked: expected.methods.ensureVisibleConverterFolder,
    },
  });
});

test('Builder-style declaration composition preserves the source facade contract', () => {
  expect(probe('embedded')).toEqual(probe('source'));
});

test('Builder embeds each explicitly required Converter trait once, before its facade', () => {
  const facade = fs.readFileSync(path.join(root, 'src/includes/Converter.php'), 'utf8');
  const builder = fs.readFileSync(path.join(root, 'build/build.php'), 'utf8');
  const files = [...facade.matchAll(/require_once __DIR__ \. '\/(Converter\/[^']+\.php)';/g)].map(match => `/includes/${match[1]}`);
  expect(files.length).toBeGreaterThan(0);
  const facadePosition = builder.indexOf("'/includes/Converter.php'");
  for (const file of files) {
    expect(fs.existsSync(path.join(root, 'src', file))).toBe(true);
    expect(builder.split(`'${file}'`)).toHaveLength(2);
    expect(builder.indexOf(`'${file}'`)).toBeLessThan(facadePosition);
  }
  expect(facade).toContain('private const SOURCE_DIRECTORY = __DIR__;');
});


test('Builder transform removes PHP delimiters/imports while preserving literal PHP tags used by trust validation', () => {
  expect(probe('literal-tags')).toEqual({ values: ['<?php', '?>'], requireRemains: false });
});

test('single-file Converter installation receives only the reviewed starter UI files', () => {
  const { missing, packages, customUsesDefault } = probe('starter');
  expect(missing).toBeNull();
  expect(customUsesDefault).toBe(true);
  expect(Object.keys(packages)).toEqual(['default', 'convert-pageoff-remote-image', 'convert-pageoff-remote-text', 'convert-text-editor']);
  for (const [name, files] of Object.entries(packages)) {
    expect(Object.keys(files)).toEqual(['template.hbs', 'work.hbs', 'external.hbs', 'style.css', 'script.js']);
    for (const [file, contents] of Object.entries(files)) {
      expect(contents).toBe(fs.readFileSync(path.join(root, 'src/includes/worktypes/templates/converter', name, file), 'utf8'));
    }
  }
});
