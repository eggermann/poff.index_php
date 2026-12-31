const fs = require('fs');
const path = require('path');
const vm = require('vm');

function loadPromptHistoryHelpers() {
  const filePath = path.join(__dirname, '..', 'src/assets/js/edit/prompt/history.js');
  const source = fs.readFileSync(filePath, 'utf8')
    .replace(/export function /g, 'function ');

  const module = { exports: {} };
  const context = vm.createContext({
    module,
    exports: module.exports,
    console,
    require,
    __dirname: path.dirname(filePath),
    __filename: filePath,
  });

  vm.runInContext(`${source}
module.exports = {
  buildTemplateHistorySnapshot,
  cleanPersistedHistory,
  isPendingAssistantHistory,
  serializeHistoryForRequest,
  shouldUsePersistedPromptHistory,
  summarizeSerializedHistory,
};
`, context);

  return module.exports;
}

function loadPromptHistoryRenderer() {
  const filePath = path.join(__dirname, '..', 'src/assets/js/edit/prompt/render/history.js');
  const source = fs.readFileSync(filePath, 'utf8')
    .replace(/^import .*;\r?\n/gm, '')
    .replace(/export function /g, 'function ');

  const module = { exports: {} };
  const context = vm.createContext({
    module,
    exports: module.exports,
    console,
    require,
    __dirname: path.dirname(filePath),
    __filename: filePath,
    escapeHtml: (value) => String(value)
      .replace(/&/g, '&amp;')
      .replace(/</g, '&lt;')
      .replace(/>/g, '&gt;')
      .replace(/"/g, '&quot;')
      .replace(/'/g, '&#39;'),
    summarizeSerializedHistory: (history) => ({
      count: Array.isArray(history) ? history.length : 0,
      chars: Array.isArray(history) ? history.reduce((total, item) => total + String(item?.content || '').length, 0) : 0,
    }),
  });

  vm.runInContext(`${source}
module.exports = {
  renderPromptHistory,
};
`, context);

  return module.exports;
}

function loadPromptWorkflowHelpers(overrides = {}) {
  const filePath = path.join(__dirname, '..', 'src/assets/js/edit/prompt/workflows.js');
  const source = fs.readFileSync(filePath, 'utf8')
    .replace(/^import .*;\r?\n/gm, '')
    .replace(/export function /g, 'function ');

  const module = { exports: {} };
  const context = vm.createContext({
    module,
    exports: module.exports,
    console,
    require,
    __dirname: path.dirname(filePath),
    __filename: filePath,
    window: {
      setTimeout: () => 1,
      clearTimeout: () => {},
      confirm: () => true,
    },
    getLayoutState: () => ({}),
    requestPromptTemplate: async () => ({ template: '' }),
    requestPromptTemplateStream: async () => ({ template: '' }),
    requestMcpRoute: async () => ({ allowed: false }),
    confirmAndApplyPromptRelationshipProposals: async () => ({ status: 'none', message: '' }),
    filterAllowedWork: (work) => work,
    inferWorkChangesFromPrompt: () => null,
    buildTemplateHistorySnapshot: () => ({}),
    serializeHistoryForRequest: (history) => history,
    readPromptEditorDraft: () => null,
    summarizePromptError: () => ({}),
    summarizePromptRequest: () => ({}),
    summarizePromptResponse: () => ({}),
    debugPromptLog: () => {},
    materializeWorkFields: (work) => work,
    buildPromptLayoutPayload: () => ({ layoutPayload: {} }),
    separatePromptGeneratedScript: (_isLayoutTarget, script) => ({
      editorScript: script,
      saveScript: script,
      requiresReview: false,
    }),
    appendStreamingChunk: () => {},
    beginStreaming: () => {},
    finishStreaming: () => {},
    stopStreaming: () => {},
    ...overrides,
  });

  vm.runInContext(`${source}
module.exports = {
  buildPromptResetSavePayload,
  reviewPromptCapabilityChange,
  createPromptWindowWorkflows,
};
`, context);

  return module.exports;
}

function loadPromptRelationshipHelpers() {
  const filePath = path.join(__dirname, '..', 'src/assets/js/edit/prompt/relationships.js');
  const source = fs.readFileSync(filePath, 'utf8')
    .replace(/export function /g, 'function ')
    .replace(/export async function /g, 'async function ');
  const module = { exports: {} };
  const context = vm.createContext({ module, exports: module.exports, URL });
  vm.runInContext(`${source}
module.exports = {
  normalizePromptRelationshipProposals,
  confirmAndApplyPromptRelationshipProposals,
};
`, context);
  return module.exports;
}

describe('prompt history helpers', () => {
  const {
    buildTemplateHistorySnapshot,
    cleanPersistedHistory,
    isPendingAssistantHistory,
    serializeHistoryForRequest,
    shouldUsePersistedPromptHistory,
    summarizeSerializedHistory,
  } = loadPromptHistoryHelpers();

  test('builds a compact template snapshot for assistant turns', () => {
    const snapshot = buildTemplateHistorySnapshot({
      templateText: '<section class="card">{{title}}</section>',
      nextCss: '.card{display:grid;}',
      nextJs: 'document.body.dataset.card = "on";',
      nextTitle: 'Card view',
      nextDescription: 'Compact card layout',
      nextWork: {
        layout: 'poff-layout',
        featured: true,
      },
      isLayoutTarget: false,
    });

    expect(snapshot).toEqual(expect.objectContaining({
      targetType: 'partial',
      template: '<section class="card">{{title}}</section>',
      css: '.card{display:grid;}',
      js: 'document.body.dataset.card = "on";',
      title: 'Card view',
      description: 'Compact card layout',
      layoutName: 'poff-layout',
      workSnapshot: expect.objectContaining({
        layout: 'poff-layout',
        featured: true,
      }),
      workKeys: ['featured'],
    }));
  });

  test('preserves code whitespace and never offers shortened CSS or JS as code', () => {
    const code = { templateText: '<pre>A  B</pre>', nextCss: 'a {\n  color: red; }', nextJs: '// a\nshow("a  b");' };
    const saved = buildTemplateHistorySnapshot({ ...code, isLayoutTarget: true });
    expect(saved).toMatchObject({ template: code.templateText, css: code.nextCss, js: code.nextJs });
    const long = buildTemplateHistorySnapshot({
      templateText: 'a'.repeat(1001), nextCss: 'b'.repeat(401), nextJs: 'c'.repeat(321), isLayoutTarget: true,
    });
    expect(long).toMatchObject({ templateLength: 1001, cssLength: 401, jsLength: 321 });
    expect(long.template.length).toBe(1000);
    expect(long.css).toBeUndefined();
    expect(long.js).toBeUndefined();
  });

  test('rejects partial history and mismatched targets before touching fields or saving', async () => {
    const saveConfig = jest.fn();
    const updatePromptEditorFields = jest.fn();
    const setPromptStatus = jest.fn();
    const workflows = loadPromptWorkflowHelpers().createPromptWindowWorkflows({
      state: { activePath: 'example/.layout' },
      currentSelection: () => ({ path: 'example/.layout', isLayout: true }),
      setPromptStatus, saveConfig, updatePromptEditorFields,
    });
    for (const entry of [
      { targetType: 'partial' }, { templateLength: '1400' }, { cssLength: 401 },
      { jsLength: 321 }, { js: 'draft...', jsLength: '452' },
    ]) {
      expect(await workflows.restoreHistorySnapshot({ targetType: 'layout', template: '<main/>', ...entry })).toBe(false);
    }
    expect(setPromptStatus).toHaveBeenCalledTimes(5);
    expect(saveConfig).not.toHaveBeenCalled();
    expect(updatePromptEditorFields).not.toHaveBeenCalled();
  });

  test('serializes template snapshots back into request history', () => {
    const history = [
      { role: 'user', content: 'Make it tighter.' },
      {
        role: 'assistant',
        content: '<section class="card">{{title}}</section>',
        templateSnapshot: {
          targetType: 'partial',
          template: '<section class="card">{{title}}</section>',
          css: '.card{display:grid;}',
          layoutName: 'poff-layout',
          workKeys: ['featured'],
        },
      },
    ];

    const serialized = serializeHistoryForRequest(history);

    expect(serialized[0]).toEqual({
      role: 'user',
      content: 'Make it tighter.',
    });
    expect(serialized[1].role).toBe('assistant');
    expect(serialized[1].content).toContain('<section class="card">{{title}}</section>');
    expect(serialized[1].content).toContain('Template snapshot target: partial');
    expect(serialized[1].content).toContain('CSS snapshot:');
    expect(serialized[1].content).toContain('Layout name snapshot: poff-layout');
    expect(serialized[1].content).toContain('Work keys updated: featured');
  });

  test('seeds the first prompt request with the current template', () => {
    const serialized = serializeHistoryForRequest([
      { role: 'user', content: 'Make it tighter.' },
    ], {
      initialTemplateText: '<section class="card">{{title}}</section>',
    });

    expect(serialized[0]).toEqual({
      role: 'assistant',
      content: '<section class="card">{{title}}</section>',
    });
    expect(serialized[1]).toEqual({
      role: 'user',
      content: 'Make it tighter.',
    });
  });

  test('summarizes serialized history character totals', () => {
    const summary = summarizeSerializedHistory([
      { role: 'user', content: 'abc' },
      {
        role: 'assistant',
        content: 'done',
        templateSnapshot: {
          targetType: 'partial',
          template: '<div>{{title}}</div>',
        },
      },
    ]);

    expect(summary.count).toBe(2);
    expect(summary.chars).toBeGreaterThan(7);
  });

  test('drops transient pending assistant entries from persisted history', () => {
    const pending = { role: 'assistant', content: 'Generating answer...' };
    const final = {
      role: 'assistant',
      content: '<section>done</section>',
      templateSnapshot: {
        targetType: 'partial',
        template: '<section>done</section>',
      },
    };

    expect(isPendingAssistantHistory(pending)).toBe(true);
    expect(isPendingAssistantHistory(final)).toBe(false);
    expect(cleanPersistedHistory([
      { role: 'user', content: 'Make it red.' },
      pending,
      final,
    ])).toEqual([
      { role: 'user', content: 'Make it red.' },
      final,
    ]);
  });

  test('ignores stale work prompt history after template reset', () => {
    expect(shouldUsePersistedPromptHistory({
      work: {
        layout: {
          sectionTemplate: '',
        },
      },
    }, 'file')).toBe(false);

    expect(shouldUsePersistedPromptHistory({
      work: {
        layout: {
          sectionTemplate: '',
        },
      },
    }, 'layout')).toBe(true);

    expect(shouldUsePersistedPromptHistory({
      work: {
        layout: {
          sectionTemplate: '<article>{{title}}</article>',
        },
      },
    }, 'file')).toBe(true);
  });
});

describe('prompt history renderer', () => {
  const { renderPromptHistory } = loadPromptHistoryRenderer();

  test('shows a reset action for assistant snapshots', () => {
    const container = {
      innerHTML: '',
      scrollHeight: 0,
      clientHeight: 0,
      scrollTop: 0,
    };

    renderPromptHistory(container, [
      {
        role: 'assistant',
        content: 'ready',
        _index: 3,
        templateSnapshot: {
          targetType: 'partial',
          template: '<section>ready</section>',
        },
      },
    ], null);

    expect(container.innerHTML).toContain('data-history-reset-index="3"');
    expect(container.innerHTML).toContain('>reset<');
  });
});

describe('prompt workflows', () => {
  const { buildPromptResetSavePayload, reviewPromptCapabilityChange, createPromptWindowWorkflows } = loadPromptWorkflowHelpers();

  test('reset template save clears persisted prompt history', () => {
    expect(buildPromptResetSavePayload('folder/file.jpg', {
      sectionTemplate: '',
    })).toEqual({
      path: 'folder/file.jpg',
      layout: {
        sectionTemplate: '',
      },
      promptHistory: [],
    });
  });

  test('keeps AI-proposed capability changes behind explicit confirmation', () => {
    const current = { capabilities: { converter: { type: 'converter', engine: 'imagemagick' } } };
    const proposed = { capabilities: { converter: { type: 'converter', engine: 'trusted-php' } } };
    const confirm = jest.fn(() => false);

    const result = reviewPromptCapabilityChange(current, proposed, confirm);

    expect(confirm).toHaveBeenCalledWith(expect.stringContaining('trusted-php'));
    expect(result).toEqual({
      work: current,
      changed: true,
      approved: false,
    });
    expect(reviewPromptCapabilityChange(current, proposed, () => true)).toEqual({
      work: proposed,
      changed: true,
      approved: true,
    });
    expect(reviewPromptCapabilityChange(current, { capabilities: current.capabilities }, confirm).changed).toBe(false);
  });

  test('Host proposals and incomplete capability reviews cannot be approved through Prompt', () => {
    const host = { mode: 'CURATED', activation: 'local-only' };
    const converter = { type: 'converter', engine: 'imagemagick' };
    const current = { capabilities: { host, converter } };
    const approve = jest.fn(() => true);
    for (const capabilities of [{ host: { mode: 'OPEN' } }, { host: null }, { host, converter: null },
      null, 'invalid', [], { converter: { description: 'x'.repeat(2001) } }]) {
      const result = reviewPromptCapabilityChange(current, { autoplay: true, capabilities }, approve);
      expect(result.approved).toBe(false);
      expect(result.work.autoplay).toBe(true);
      expect(result.work.capabilities).toEqual(current.capabilities);
      expect(result.message).toBeTruthy();
    }
    expect(approve).not.toHaveBeenCalled();
    const disabled = reviewPromptCapabilityChange({}, { capabilities: { host: { mode: 'OPEN' } } }, approve);
    expect(disabled.work).not.toHaveProperty('capabilities');
    expect(disabled.message).toMatch(/Folder editor/);
    expect(approve).not.toHaveBeenCalled();
    const approved = reviewPromptCapabilityChange(current, { capabilities: { converter: { engine: 'other' } } }, approve);
    expect(approved.approved).toBe(true);
    expect(approve.mock.calls[0][0]).not.toContain('local-only');
    expect(approve.mock.calls[0][0]).toContain('\n\n{');
    expect(approved.work.capabilities.converter.engine).toBe('other');
  });

  test('saves ordinary Prompt edits while retaining capability settings when approval is declined', async () => {
    const currentCapabilities = { converter: { type: 'converter', engine: 'imagemagick' } };
    const config = {
      id: 'work-a',
      updatedAt: '2026-12-08T10:00:00Z',
      work: { capabilities: currentCapabilities },
    };
    const response = {
      template: '<div>Updated</div>',
      work: { capabilities: { converter: { type: 'converter', engine: 'trusted-php' } } },
    };
    const requestPromptTemplate = jest.fn(async () => response);
    const confirm = jest.fn(() => false);
    const saveConfig = jest.fn(async () => {});
    const state = { activePath: 'folder-a', promptHistory: [], imageAttachment: null, isSending: false };
    const workflows = loadPromptWorkflowHelpers({
      requestPromptTemplate,
      window: { setTimeout: () => 1, clearTimeout: () => {}, confirm },
    }).createPromptWindowWorkflows({
      state,
      promptInputEl: { value: 'Update the template', focus: jest.fn() },
      providerEl: { value: 'local' },
      modelEl: { value: 'test-model' },
      getConfig: () => config,
      currentSelection: () => ({ path: 'folder-a', previewPath: 'folder-a', previewIsFile: false, isLayout: false }),
      requestPromptTemplate,
      saveConfig,
      setHistory: value => { state.promptHistory = value; },
      setPromptStatus: () => {},
      setGeneratingState: () => {},
      writeHistoryForSelection: () => {},
      renderHistory: () => {},
      renderContext: () => {},
      renderSummary: () => {},
      getCurrentTemplateText: () => '<div>Before</div>',
      getLayoutPreset: () => 'actual',
      updatePromptEditorFields: () => {},
      syncWorkFieldEditors: () => {},
      focusPromptTemplateField: () => {},
      reloadViewer: () => {},
      clearAttachment: () => {},
      stream: { state: {} },
    });

    await workflows.onSendPrompt();

    expect(confirm).toHaveBeenCalledWith(expect.stringContaining('trusted-php'));
    expect(saveConfig).toHaveBeenCalledTimes(1);
    expect(saveConfig.mock.calls[0][0]).not.toHaveProperty('work.capabilities');
    expect(saveConfig.mock.calls[0][0].layout).toEqual({});
  });

  test('discards delayed AI edits when selection changes before response', async () => {
    let activeSelection = { path: 'folder-a', previewPath: 'folder-a', previewIsFile: false, isLayout: false };
    let config = { id: 'work-a', updatedAt: '2026-12-08T10:00:00Z' };
    let resolvePrompt;
    const promptRequest = new Promise(resolve => { resolvePrompt = resolve; });
    const requestPromptTemplate = jest.fn(() => promptRequest);
    const { createPromptWindowWorkflows: createWorkflows } = loadPromptWorkflowHelpers({ requestPromptTemplate });
    const saveConfig = jest.fn(async () => {});
    const messages = [];
    const statuses = [];
    const state = { activePath: 'folder-a', promptHistory: [], imageAttachment: null, isSending: false };
    const promptInputEl = { value: 'Change this Work', focus: jest.fn() };
    const workflows = createWorkflows({
      state,
      promptInputEl,
      providerEl: { value: 'local' },
      modelEl: { value: 'test-model' },
      getConfig: () => config,
      currentSelection: () => activeSelection,
      requestPromptTemplate,
      saveConfig,
      setHistory: value => { state.promptHistory = value; },
      setPromptStatus: message => statuses.push(message),
      setGeneratingState: () => {},
      writeHistoryForSelection: () => {},
      renderHistory: () => {},
      renderContext: () => {},
      renderSummary: message => messages.push(message),
      getCurrentTemplateText: () => '<div>{{title}}</div>',
      getLayoutPreset: () => 'actual',
      updatePromptEditorFields: () => {},
      syncWorkFieldEditors: () => {},
      focusPromptTemplateField: () => {},
      reloadViewer: () => {},
      clearAttachment: () => {},
      stream: { state: {} },
    });

    const pending = workflows.onSendPrompt();
    expect(requestPromptTemplate).toHaveBeenCalledWith(expect.objectContaining({ path: 'folder-a' }));
    activeSelection = { path: 'folder-b', previewPath: 'folder-b', previewIsFile: false, isLayout: false };
    config = { id: 'work-b', updatedAt: '2026-12-08T10:01:00Z' };
    state.activePath = 'folder-b';
    resolvePrompt({ template: '<div>AI result from A</div>' });
    await pending;

    expect(saveConfig).not.toHaveBeenCalled();
    expect(statuses.at(-1)).toContain('selected Work changed');
    expect(messages.at(-1)).toContain('Nothing was saved');
    expect(state.isSending).toBe(false);
    expect(promptInputEl.focus).toHaveBeenCalled();
  });
});

describe('prompt Graph relationship proposals', () => {
  const {
    normalizePromptRelationshipProposals,
    confirmAndApplyPromptRelationshipProposals,
  } = loadPromptRelationshipHelpers();

  test('keeps only bounded, supported, non-credentialed proposal fields', () => {
    expect(normalizePromptRelationshipProposals([
      { mode: 'mount', url: 'https://origin.example/export', mountPath: 'images/cover.jpg', replace: true },
      { mode: 'follow', url: 'https://user:secret@origin.example/export' },
      { mode: 'mount-node', url: 'file:///etc/passwd' },
      { mode: 'follow', url: 'https://fourth.example/export' },
    ])).toEqual([
      { mode: 'mount', url: 'https://origin.example/export', mountPath: 'images/cover.jpg' },
    ]);
    expect(normalizePromptRelationshipProposals([
      { mode: 'follow', url: 'https://origin.example/export\n' },
    ])).toEqual([]);
  });

  test('requires a Folder Work and explicit confirmation before authenticated route calls', async () => {
    const request = jest.fn();
    const proposal = [{ mode: 'mount-node', url: 'https://origin.example/export' }];
    const fileResult = await confirmAndApplyPromptRelationshipProposals(
      proposal,
      { path: 'note.txt', previewPath: 'note.txt', previewIsFile: true },
      request,
      jest.fn(() => true),
    );
    const declined = await confirmAndApplyPromptRelationshipProposals(
      proposal,
      { path: 'gallery', previewPath: 'gallery', previewIsFile: false, destinationWorkId: 'gallery-id' },
      request,
      jest.fn(() => false),
    );

    expect(fileResult.status).toBe('skipped');
    expect(declined.status).toBe('declined');
    expect(request).not.toHaveBeenCalled();
  });

  test('applies each confirmed proposal only through import-remote and reports partial failure', async () => {
    const request = jest.fn()
      .mockResolvedValueOnce({ allowed: true, saved: true })
      .mockResolvedValueOnce({ allowed: false, error: 'Remote export unavailable.' });
    const proposals = [
      { mode: 'mount', url: 'https://origin.example/export', mountPath: 'images/cover.jpg' },
      { mode: 'follow', url: 'https://other.example/export' },
    ];
    const confirm = jest.fn(() => true);

    const result = await confirmAndApplyPromptRelationshipProposals(
      proposals,
      { path: 'gallery', previewPath: 'gallery', previewIsFile: false, destinationWorkId: 'gallery-id' },
      request,
      confirm,
    );

    expect(confirm).toHaveBeenCalledWith(expect.stringContaining('gallery'));
    expect(request).toHaveBeenNthCalledWith(1, 'import-remote', {
      path: 'gallery',
      destinationWorkId: 'gallery-id',
      url: 'https://origin.example/export',
      mode: 'mount',
      mountPath: 'images/cover.jpg',
    });
    expect(request).toHaveBeenNthCalledWith(2, 'import-remote', {
      path: 'gallery',
      destinationWorkId: 'gallery-id',
      url: 'https://other.example/export',
      mode: 'follow',
    });
    expect(result).toEqual(expect.objectContaining({ status: 'partial', applied: 1, failed: 1, total: 2 }));
  });
});
