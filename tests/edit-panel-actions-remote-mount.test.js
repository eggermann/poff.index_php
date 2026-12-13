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
    requestMcpRoute() {},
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
