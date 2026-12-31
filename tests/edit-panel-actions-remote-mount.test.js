const fs = require('fs');
const path = require('path');
const vm = require('vm');

function loadPanelActions(overrides = {}) {
  const filePath = path.join(__dirname, '..', 'src', 'assets', 'js', 'edit', 'controller', 'panel-actions.js');
  const source = fs.readFileSync(filePath, 'utf8')
    .replace(/^import .*$/gm, '')
    .replace(/export function /g, 'function ');
  const module = { exports: {} };
  const context = vm.createContext({
    module,
    exports: module.exports,
    URL,
    requestEditAuth() {},
    requestEditReset: overrides.requestEditReset || (async () => ({})),
    requestEditUpload() {},
    requestMcpRoute: overrides.requestMcpRoute || (() => {}),
    buildConverterSaveAs() {},
    resolveConverterPayloadProvider() {},
    readMediaConfigFromElements() {},
    materializeWorkFields() {},
    setStatusMessage: overrides.setStatusMessage || (() => {}),
    window: overrides.window || { dispatchEvent() {} },
    document: overrides.document || { getElementById() { return null; } },
    CustomEvent: class CustomEvent {},
  });
  vm.runInContext(`${source}\nmodule.exports = { buildRemoteExportRequest, createPanelActions, formatUploadOutcome };`, context);
  return module.exports;
}

test.each([
  ['gallery', 'gallery', 'follow'],
  ['gallery/photo.jpg', 'gallery', 'mount'],
  ['gallery/photo.jpg/.layout', 'gallery', 'copy'],
  ['gallery/.layout', 'gallery', 'mount-node'],
  ['photo.jpg', '', 'mount'],
  ['', '', 'mount-node'],
])('Add Work uses the reviewed destination for %s (%s, %s)', async (selectionPath, folder, mode) => {
  const requestMcpRoute = jest.fn(async () => ({ allowed: true, saved: true }));
  const { createPanelActions } = loadPanelActions({ requestMcpRoute });
  let active = selectionPath;
  const actions = createPanelActions({
    importDestination: { selectionPath, path: folder, workId: 'folder-id' },
    getSelection: () => ({ path: active }),
    getEditConfig: () => ({ id: 'unrelated-subject' }),
    getFolderConfig: () => ({ id: 'previous-folder' }),
    getContentTargetPath: () => 'previous-folder',
    getAddWorkTargetPath: () => 'previous-folder',
    refreshCurrentEditState: async () => {},
  });
  const input = { sourceUrl: 'https://publisher.example/?view=1&file=cover.jpg', takeoverMode: mode };
  await actions.onImportRemote(input);
  expect(requestMcpRoute).toHaveBeenCalledWith('import-remote', expect.objectContaining({
    mode, path: folder, destinationWorkId: 'folder-id',
  }));
  active = 'other';
  await expect(actions.onImportRemote(input)).rejects.toThrow(/destination/i);
  expect(requestMcpRoute).toHaveBeenCalledTimes(1);
});

test('Add Work keeps a fresh parent path and ignores a late copy response after navigation', async () => {
  let active = 'fresh/note.txt';
  const requestMcpRoute = jest.fn(async () => {
    active = 'other';
    return { allowed: true, saved: true, destinationPath: 'fresh/copy' };
  });
  const refresh = jest.fn();
  const window = { location: { hash: '#/other' }, dispatchEvent: jest.fn() };
  const { createPanelActions } = loadPanelActions({ requestMcpRoute, window });
  const actions = createPanelActions({
    getSelection: () => ({ path: active }),
    importDestination: { selectionPath: active, path: 'fresh', workId: '' },
    refreshCurrentEditState: refresh,
  });
  await actions.onImportRemote({ sourceUrl: 'https://publisher.example/', takeoverMode: 'copy' });
  expect(requestMcpRoute.mock.calls[0][1].path).toBe('fresh');
  expect(requestMcpRoute.mock.calls[0][1]).not.toHaveProperty('destinationWorkId');
  expect(refresh).not.toHaveBeenCalled();
  expect(window.location.hash).toBe('#/other');
});

test('remote Folder Work URLs select the same path as the export root', () => {
  const { buildRemoteExportRequest } = loadPanelActions();
  const request = buildRemoteExportRequest('https://origin.example/index.php?view=1&path=gallery%2Fportraits');
  const exportUrl = new URL(request.exportUrl);

  expect(request.mountPath).toBe('gallery/portraits');
  expect(exportUrl.searchParams.get('route')).toBe('export-content');
  expect(exportUrl.searchParams.get('path')).toBe('gallery/portraits');
});

test('remote file URLs export the containing Folder and retain the selected file path', () => {
  const { buildRemoteExportRequest } = loadPanelActions();
  const request = buildRemoteExportRequest('https://origin.example/index.php?view=1&file=gallery%2Fportraits%2Fcover.jpg');
  const exportUrl = new URL(request.exportUrl);

  expect(request.mountPath).toBe('gallery/portraits/cover.jpg');
  expect(exportUrl.searchParams.get('path')).toBe('gallery/portraits');
});

test('existing export URLs retain their feed query and mount selection', () => {
  const { buildRemoteExportRequest } = loadPanelActions();
  const sourceUrl = 'https://origin.example/index.php?mcp=1&route=export-content&path=gallery&sourceId=portfolio';
  const request = buildRemoteExportRequest(sourceUrl);

  expect(request.exportUrl).toBe(sourceUrl);
  expect(request.mountPath).toBe('gallery');
});

test('upload result reports partial success and first per-file failure', () => {
  const { formatUploadOutcome } = loadPanelActions();

  expect(formatUploadOutcome({
    uploaded: [{ name: 'kept.txt' }],
    errors: ['Failed to store rejected.txt.'],
  }, 2, ' in gallery')).toEqual({
    message: 'Uploaded kept.txt in gallery. 1 upload failed: Failed to store rejected.txt.',
    success: false,
  });
});

test('upload result preserves full-success message', () => {
  const { formatUploadOutcome } = loadPanelActions();

  expect(formatUploadOutcome({ uploaded: [{ name: 'kept.txt' }], errors: [] }, 1)).toEqual({
    message: 'Uploaded kept.txt.',
    success: true,
  });
});

test('Folder reset submits containing Folder identity for a File preview selection', async () => {
  const requestEditReset = jest.fn(async () => ({ warnings: ['Cleanup pending.'] }));
  const setStatusMessage = jest.fn();
  const selection = { path: 'gallery/photo.jpg', previewPath: 'gallery/photo.jpg', previewIsFile: true };
  const { createPanelActions } = loadPanelActions({ requestEditReset, setStatusMessage });
  const actions = createPanelActions({
    getSelection: () => selection,
    getContentTargetPath: () => 'gallery',
    getEditConfig: () => ({ id: 'file-work-id' }),
    getFolderConfig: () => ({ id: 'folder-work-id' }),
    setDrawerOpen() {},
    syncDrawerVisibility() {},
    refreshCurrentEditState: async () => {},
  });

  await actions.onResetFolderWork({ statusEl: {} });

  expect(requestEditReset).toHaveBeenCalledWith({
    path: 'gallery',
    workId: 'folder-work-id',
    return: 'gallery/photo.jpg',
  });
  expect(setStatusMessage.mock.calls[0][1]).toContain('Cleanup pending.');
});
