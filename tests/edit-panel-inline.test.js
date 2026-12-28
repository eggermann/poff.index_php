const fs = require('fs');
const path = require('path');
const vm = require('vm');

function loadRenderEditPanel(overrides = {}) {
  const filePath = path.join(__dirname, '..', 'src', 'assets', 'js', 'edit', 'panel', 'inline.js');
  const source = fs.readFileSync(filePath, 'utf8')
    .replace(/import[\s\S]*?from\s+['"][^'"]+['"];\n/g, '')
    .replace(/export function /g, 'function ');

  const module = { exports: {} };
  const reservedKeys = new Set(['type', 'template', 'templateMap', 'layout', 'fields', 'categories', 'category', 'kind', 'converter', 'presentationSource']);
  const context = vm.createContext({
    module,
    exports: module.exports,
    console,
    window: overrides.window || {
      location: { href: 'http://example.test/?edit=true' },
      prompt() { return null; },
      confirm() { return false; },
    },
    HTMLButtonElement: function HTMLButtonElement() {},
    HTMLInputElement: function HTMLInputElement() {},
    HTMLTextAreaElement: function HTMLTextAreaElement() {},
    HTMLSelectElement: function HTMLSelectElement() {},
    escapeHtml(value) {
      return String(value ?? '')
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;')
        .replace(/'/g, '&#39;');
    },
    loadPromptSettings() {
      return {};
    },
    renderPromptWindow() {
      return '';
    },
    PASSWORD_DETAILS_STORAGE_KEY: 'password-details',
    RESERVED_WORK_CONFIG_KEYS: reservedKeys,
    applyWorkFieldTypeDefaults(value) {
      return value;
    },
    createDefaultWorkField() {
      return {};
    },
    extractWorkFields() {
      return [];
    },
    getWorkFieldSchemaProfile() {
      return { visibleControls: new Set() };
    },
    materializeWorkFields(value) {
      return value;
    },
    normalizeWorkField(value) {
      return value;
    },
    normalizeWorkCategories(value) {
      return Array.isArray(value) ? value : [];
    },
    schemaFieldTypeOptions() {
      return [];
    },
    bindWorkCategoryControls() {},
    getWorkCategoryOptions() {
      return [];
    },
    normalizeWorkCategories(value = []) {
      return value;
    },
    renderWorkCategorySection() {
      return '';
    },
    bindStoredDetailsState() {},
    createWorkFieldEditor() {
      return {
        renderRows() { return ''; },
        syncWorkFieldsFromDom() {},
        addWorkField() {},
      };
    },
    layoutOverlayState() {
      return {
        wrapperSourceLabel: 'PHP built-in poff-layout',
        inheritedLayoutLabel: '.layout',
        displayMode: 'poff-layout',
      };
    },
    renderPersistentDetailsSection(options = {}) {
      return `${options.titleHtml || ''}${options.noteHtml || ''}${options.bodyHtml || ''}`;
    },
    readMediaConfigFromForm(form, currentWork = {}) {
      return currentWork;
    },
    converterFormatOptions(formats, ui) {
      return formats.length ? formats : (ui?.format?.options || ['source']);
    },
    renderWorkConfigFieldsSection() {
      return '';
    },
    renderRemoteWorkPresentationSection() {
      return '<div class="edit-remote-presentation">Reuse complete work presentation</div>';
    },
    renderConverterSection(config = {}) {
      const available = Array.isArray(config?.converterCatalog?.available) ? config.converterCatalog.available : [];
      const selected = String(config?.work?.converter?.id || '').trim();
      const sourceUrl = String(config?.work?.converter?.sourceUrl || config?.srcUrl || '').trim();
      const disabled = selected === '';
      const options = ['<option value="">none</option>']
        .concat(available.map((item) => `<option value="${item.id || ''}"${item.id === selected ? ' selected' : ''}>${item.label || item.id || ''}</option>`))
        .join('');
      return `
        <div class="edit-work-fields edit-work-converter">
          <select id="edit-converter-id" name="converter_id" form="inlineEditForm">${options}</select>
          <select id="edit-converter-quality" name="converter_quality" form="inlineEditForm"></select>
          <select id="edit-converter-format" name="converter_format" form="inlineEditForm"></select>
          <select id="edit-converter-save-mode" name="converter_save_mode" form="inlineEditForm"></select>
          <button id="editConvertWork"${disabled ? ' disabled' : ''}>Convert</button>
          <button id="editCreateConverter">New converter</button>
        </div>
      `;
    },
    renderDirectFileLink(config = {}, status = {}) {
      if (status?.target !== 'file' || !config?.srcUrl) {
        return '';
      }
      return `<div class="small-note"><a href="${config.srcUrl}" target="_blank" rel="noopener noreferrer">Open original file</a></div>`;
    },
    renderPasswordChangeSection(status = {}) {
      if (!status?.auth?.canEdit || status?.target !== 'folder') {
        return '';
      }
      const relativePath = String(status?.relativePath || '').trim();
      if (relativePath !== '') {
        return '';
      }
      const pathname = typeof context.window?.location?.pathname === 'string' ? context.window.location.pathname.trim() : '';
      const normalizedPathname = pathname.replace(/\/+$/, '') || '/';
      if (normalizedPathname === '/') {
        return '';
      }
      return '<div>Change password</div><form id="editPasswordForm" class="edit-inline"><label>Current password</label><input id="edit-current-password" type="password"></form>';
    },
    syncPromptDock() {},
    bindUploadDialog() {},
    renderUploadSectionHtml() {
      return '';
    },
    renderEditLayoutPanel() {
      return { statusEl: null, promptRoot: null };
    },
  });

  vm.runInContext(`${source}
module.exports = { renderEditPanel };
`, context);

  return module.exports.renderEditPanel;
}

function loadRenderEditPanelWithHooks(overrides = {}) {
  const filePath = path.join(__dirname, '..', 'src', 'assets', 'js', 'edit', 'panel', 'inline.js');
  const source = fs.readFileSync(filePath, 'utf8')
    .replace(/import[\s\S]*?from\s+['"][^'"]+['"];\n/g, '')
    .replace(/export function /g, 'function ');

  const module = { exports: {} };
  const reservedKeys = new Set(['type', 'template', 'templateMap', 'layout', 'fields', 'categories', 'category', 'kind', 'converter', 'presentationSource']);
  const context = vm.createContext({
    module,
    exports: module.exports,
    console,
    window: overrides.window || {
      location: { href: 'http://example.test/?edit=true' },
      prompt() { return null; },
      confirm() { return false; },
    },
    HTMLButtonElement: function HTMLButtonElement() {},
    HTMLInputElement: function HTMLInputElement() {},
    HTMLTextAreaElement: function HTMLTextAreaElement() {},
    HTMLSelectElement: function HTMLSelectElement() {},
    escapeHtml(value) {
      return String(value ?? '')
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;')
        .replace(/'/g, '&#39;');
    },
    loadPromptSettings() {
      return {};
    },
    renderPromptWindow() {
      return '';
    },
    PASSWORD_DETAILS_STORAGE_KEY: 'password-details',
    RESERVED_WORK_CONFIG_KEYS: reservedKeys,
    applyWorkFieldTypeDefaults(value) {
      return value;
    },
    createDefaultWorkField() {
      return {};
    },
    extractWorkFields() {
      return [];
    },
    getWorkFieldSchemaProfile() {
      return { visibleControls: new Set() };
    },
    materializeWorkFields(value) {
      return value;
    },
    normalizeWorkField(value) {
      return value;
    },
    normalizeWorkCategories(value) {
      return Array.isArray(value) ? value : [];
    },
    schemaFieldTypeOptions() {
      return [];
    },
    bindWorkCategoryControls() {},
    getWorkCategoryOptions() {
      return [];
    },
    normalizeWorkCategories(value = []) {
      return value;
    },
    renderWorkCategorySection() {
      return '';
    },
    bindStoredDetailsState() {},
    createWorkFieldEditor() {
      return {
        renderRows() { return ''; },
        syncWorkFieldsFromDom() {},
        addWorkField() {},
      };
    },
    layoutOverlayState() {
      return {
        wrapperSourceLabel: 'PHP built-in poff-layout',
        inheritedLayoutLabel: '.layout',
        displayMode: 'poff-layout',
      };
    },
    renderPersistentDetailsSection(options = {}) {
      return `${options.titleHtml || ''}${options.noteHtml || ''}${options.bodyHtml || ''}`;
    },
    readMediaConfigFromForm(form, currentWork = {}) {
      return currentWork;
    },
    renderWorkConfigFieldsSection() {
      return '';
    },
    renderRemoteWorkPresentationSection() {
      return '<div class="edit-remote-presentation">Reuse complete work presentation</div>';
    },
    renderConverterSection(config = {}) {
      const available = Array.isArray(config?.converterCatalog?.available) ? config.converterCatalog.available : [];
      const selected = String(config?.work?.converter?.id || '').trim();
      const sourceUrl = String(config?.work?.converter?.sourceUrl || config?.srcUrl || '').trim();
      const disabled = selected === '';
      const options = ['<option value="">none</option>']
        .concat(available.map((item) => `<option value="${item.id || ''}"${item.id === selected ? ' selected' : ''}>${item.label || item.id || ''}</option>`))
        .join('');
      return `
        <div class="edit-work-fields edit-work-converter">
          <select id="edit-converter-id" name="converter_id" form="inlineEditForm">${options}</select>
          <select id="edit-converter-quality" name="converter_quality" form="inlineEditForm"></select>
          <select id="edit-converter-format" name="converter_format" form="inlineEditForm"></select>
          <select id="edit-converter-save-mode" name="converter_save_mode" form="inlineEditForm"></select>
          <button id="editConvertWork"${disabled ? ' disabled' : ''}>Convert</button>
          <button id="editCreateConverter">New converter</button>
        </div>
      `;
    },
    renderDirectFileLink(config = {}, status = {}) {
      if (status?.target !== 'file' || !config?.srcUrl) {
        return '';
      }
      return `<div class="small-note"><a href="${config.srcUrl}" target="_blank" rel="noopener noreferrer">Open original file</a></div>`;
    },
    renderPasswordChangeSection(status = {}) {
      if (!status?.auth?.canEdit || status?.target !== 'folder') {
        return '';
      }
      const relativePath = String(status?.relativePath || '').trim();
      if (relativePath !== '') {
        return '';
      }
      const pathname = typeof context.window?.location?.pathname === 'string' ? context.window.location.pathname.trim() : '';
      const normalizedPathname = pathname.replace(/\/+$/, '') || '/';
      if (normalizedPathname === '/') {
        return '';
      }
      return '<div>Change password</div><form id="editPasswordForm" class="edit-inline"><label>Current password</label><input id="edit-current-password" type="password"></form>';
    },
    syncPromptDock() {},
    bindUploadDialog: overrides.bindUploadDialog || (() => {}),
    renderUploadSectionHtml: overrides.renderUploadSectionHtml || (() => ''),
    renderEditLayoutPanel() {
      return { statusEl: null, promptRoot: null };
    },
  });

  vm.runInContext(`${source}
module.exports = { renderEditPanel };
`, context);

  return module.exports.renderEditPanel;
}

function createEditPanel() {
  return {
    innerHTML: '',
    querySelector() {
      return null;
    },
    querySelectorAll() {
      return [];
    },
  };
}

test('guest host with external submissions enabled renders URL-only submission flow', () => {
  const renderEditPanel = loadRenderEditPanelWithHooks({
    renderUploadSectionHtml(options) {
      return options.externalOnly ? '<div id="publicExternalUpload">URL submission</div>' : '';
    },
  });
  const editPanel = createEditPanel();

  renderEditPanel({
    editPanel,
    editRequested: true,
    config: { tree: [], externalSubmissions: { enabled: true } },
    status: { target: 'folder', auth: { canEdit: false, editModeAllowed: true } },
    onUploadFiles() {}, onCreateBlankFile() {}, onCreateFolder() {}, onCreateLink() {}, onImportRemote() {},
  });

  expect(editPanel.innerHTML).toContain('Submit external work');
  expect(editPanel.innerHTML).toContain('publicExternalUpload');
});

test('guest host without opt-in keeps editor login flow', () => {
  const renderEditPanel = loadRenderEditPanel();
  const editPanel = createEditPanel();

  renderEditPanel({
    editPanel,
    editRequested: true,
    config: { tree: [] },
    status: { target: 'folder', auth: { canEdit: false, editModeAllowed: true } },
  });

  expect(editPanel.innerHTML).toContain('Enter the editor password to unlock editing.');
  expect(editPanel.innerHTML).not.toContain('Submit external work');
});

test('guest add=url intent cannot bypass host opt-in', () => {
  let bindUploadDialogArgs = null;
  const renderEditPanel = loadRenderEditPanelWithHooks({
    window: {
      location: { href: 'http://example.test/?edit=true&add=url' },
      prompt() { return null; },
      confirm() { return false; },
    },
    renderUploadSectionHtml(options) {
      return options.externalOnly ? '<div id="directExternalUpload">URL submission</div>' : '';
    },
    bindUploadDialog(args) {
      bindUploadDialogArgs = args;
    },
  });
  const editPanel = createEditPanel();

  renderEditPanel({
    editPanel,
    editRequested: true,
    config: { tree: [] },
    status: { target: 'folder', auth: { canEdit: false, editModeAllowed: true } },
    onUploadFiles() {}, onCreateBlankFile() {}, onCreateFolder() {}, onCreateLink() {}, onImportRemote() {},
  });

  expect(editPanel.innerHTML).toContain('Enter the editor password to unlock editing.');
  expect(editPanel.innerHTML).not.toContain('Submit external work');
  expect(editPanel.innerHTML).not.toContain('directExternalUpload');
  expect(bindUploadDialogArgs).toBeNull();
});

test('editor configures external work opt-in, whitelist, and pending limit', () => {
  const renderEditPanel = loadRenderEditPanel();
  const editPanel = createEditPanel();

  renderEditPanel({
    editPanel,
    editRequested: true,
    config: {
      title: 'Host node',
      tree: [],
      externalSubmissions: {
        enabled: true,
        whitelistEnabled: true,
        whitelist: ['artist.example'],
        maxPending: 4,
      },
    },
    status: { allowed: true, target: 'folder', auth: { canEdit: true, editModeAllowed: true } },
    onUploadFiles() {}, onCreateBlankFile() {}, onCreateFolder() {}, onCreateLink() {}, onImportRemote() {},
  });

  expect(editPanel.innerHTML).toContain('Allow external work');
  expect(editPanel.innerHTML).toContain('Use host whitelist');
  expect(editPanel.innerHTML).toContain('artist.example');
  expect(editPanel.innerHTML).toContain('value="4"');
});

function converterSelectionSource() {
  return fs.readFileSync(path.join(__dirname, '..', 'src/assets/js/edit/converter-selection.js'), 'utf8').replace(/export function /g, 'function ');
}

function loadConverterSectionHelpers() {
  const filePath = path.join(__dirname, '..', 'src', 'assets', 'js', 'edit', 'panel', 'inline-sections.js');
  const source = fs.readFileSync(filePath, 'utf8')
    .replace(/import[\s\S]*?from\s+['"][^'"]+['"];\n/g, '')
    .replace(/export const /g, 'const ')
    .replace(/export function /g, 'function ');
  const module = { exports: {} };
  const HtmlInput = function HtmlInput() {};
  const HtmlTextarea = function HtmlTextarea() {};
  const HtmlSelect = function HtmlSelect() {};
  const context = vm.createContext({
    module,
    exports: module.exports,
    URL,
    window: {
      location: {
        href: 'https://consumer.example/index.php?edit=true',
      },
    },
    HTMLInputElement: HtmlInput,
    HTMLTextAreaElement: HtmlTextarea,
    HTMLSelectElement: HtmlSelect,
    escapeHtml(value) {
      return String(value ?? '')
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;')
        .replace(/'/g, '&#39;');
    },
    extractWorkFields() {
      return [];
    },
    normalizeWorkField(value) {
      return value;
    },
    getWorkCategoryOptions() {
      return [];
    },
    normalizeWorkCategories(value = []) {
      return Array.isArray(value) ? value : [];
    },
    renderWorkCategorySection() {
      return '';
    },
    renderPersistentDetailsSection() {
      return '';
    },
  });

  vm.runInContext(`${converterSelectionSource()}\n${source}
module.exports = { converterFormatOptions, readMediaConfigFromForm, renderConverterSection, renderRemoteWorkPresentationSection, renderWorkConfigFieldsSection };
`, context);
  return { ...module.exports, HtmlInput, HtmlTextarea, HtmlSelect };
}

function loadMediaConfigHelpers() {
  const filePath = path.join(__dirname, '..', 'src', 'assets', 'js', 'edit', 'controller', 'media-config.js');
  const source = fs.readFileSync(filePath, 'utf8')
    .replace(/import[\s\S]*?from\s+['"][^'"]+['"];\n/g, '')
    .replace(/export function /g, 'function ');
  const module = { exports: {} };
  const HtmlInput = function HtmlInput() {};
  const HtmlTextarea = function HtmlTextarea() {};
  const HtmlSelect = function HtmlSelect() {};
  const context = vm.createContext({
    module,
    exports: module.exports,
    URL,
    window: { location: { href: 'https://consumer.example/index.php?edit=true' } },
    HTMLInputElement: HtmlInput,
    HTMLTextAreaElement: HtmlTextarea,
    HTMLSelectElement: HtmlSelect,
  });
  vm.runInContext(`${converterSelectionSource()}\n${source}\nmodule.exports = { readMediaConfigFromElements };`, context);
  return { ...module.exports, HtmlInput, HtmlTextarea, HtmlSelect };
}

test('converter section loads offers from an external Poff node', () => {
  const { renderConverterSection } = loadConverterSectionHelpers();
  const html = renderConverterSection({
    srcUrl: '/photo.heic',
    work: {
      converter: {
        id: 'converter/remote-provider-convert-image',
        node: {
          baseUrl: 'https://provider.example/index.php',
        },
      },
    },
    converterCatalog: {
      available: [
        {
          id: 'converter/remote-provider-convert-image',
          name: 'remote-provider-convert-image',
          label: 'Convert Image · provider',
          engine: 'remote-node',
          accepts: ['image/*'],
          outputs: ['image/png'],
          formats: ['png'],
          defaults: { format: 'png' },
          ui: { format: { options: ['png'] } },
          node: {
            id: 'provider',
            baseUrl: 'https://provider.example/index.php',
            endpoint: 'https://provider.example/index.php?mcp=1&route=convert-offered',
            converterId: 'converter/convert-image',
          },
        },
      ],
    },
  });

  expect(html).toContain('id="edit-converter-node-url"');
  expect(html).toContain('value="https://provider.example/index.php"');
  expect(html).not.toContain('id="editLoadConverterNode"');
  expect(html).toContain('Offers load automatically when URL changes.');
  expect(html).toContain('data-converter-engine="remote-node"');
  expect(html).toContain('data-converter-node="{&quot;id&quot;:&quot;provider&quot;');
});

test('remote work presentation section explains atomic HBS CSS and JS replacement', () => {
  const { renderRemoteWorkPresentationSection } = loadConverterSectionHelpers();
  const html = renderRemoteWorkPresentationSection({
    name: 'local-image.jpg',
    work: {
      type: 'image',
      layout: {
        sectionDirectory: '.works/local-image.jpg.layout',
      },
      presentationSource: {
        url: 'https://artist.example/?view=1&file=fullscreen.jpg',
        title: 'Fullscreen image',
      },
    },
  });

  expect(html).toContain('Reuse complete work presentation');
  expect(html).toContain('<code>work.hbs</code>, <code>style.css</code>, and <code>script.js</code>');
  expect(html).toContain('Your local media stays unchanged.');
  expect(html).toContain('id="editCheckRemotePresentation"');
  expect(html).toContain('id="editRemotePresentationScriptTrust" hidden');
  expect(html).toContain('id="editRemotePresentationTrustScript"');
  expect(html).toContain('approve running it with this Node\'s page access');
  expect(html).toContain('id="editApplyRemotePresentation" disabled>Replace complete presentation</button>');
  expect(html).toContain('Current presentation source:');
  expect(html).toContain('Fullscreen image');
});

test('remote converter selection preserves provider routing metadata', () => {
  const { readMediaConfigFromForm } = loadConverterSectionHelpers();
  const node = {
    id: 'provider',
    baseUrl: 'https://provider.example/index.php',
    endpoint: 'https://provider.example/index.php?mcp=1&route=convert-offered',
    converterId: 'converter/convert-image',
  };
  const workIdentity = { nodeId: 'poff_node_provider', workId: 'poff_converter_work' };
  const selectedOption = {
    dataset: {
      converterName: 'remote-provider-convert-image',
      converterType: 'converter',
      converterLabel: 'Convert Image · provider',
      converterDescription: 'Remote image conversion',
      converterEngine: 'remote-node',
      converterFormats: 'pageofftext',
      converterAccepts: JSON.stringify(['image/*']),
      converterOutputs: JSON.stringify(['text/plain']),
      converterFormatMimeTypes: JSON.stringify({ pageofftext: 'text/plain' }),
      converterDefaults: JSON.stringify({ format: 'pageofftext' }),
      converterUi: JSON.stringify({ format: { options: ['pageofftext'] } }),
      converterNode: JSON.stringify(node),
      converterWorkIdentity: JSON.stringify(workIdentity),
    },
  };
  const form = {
    elements: {
      converter_id: {
        value: 'converter/remote-provider-convert-image',
        selectedOptions: [selectedOption],
      },
      converter_quality: { value: 'default' },
      converter_format: { value: 'pageofftext' },
      converter_save_mode: { value: 'new-hidden-work' },
    },
    querySelectorAll() {
      return [];
    },
  };

  const capability = {
    converter: {
      stableId: 'converter/provider-work',
      engine: 'trusted-php',
      accepts: ['text/plain'],
    },
  };
  const work = readMediaConfigFromForm(form, { capabilities: capability });
  expect(work.converter).toEqual(expect.objectContaining({
    id: 'converter/remote-provider-convert-image',
    label: 'Convert Image · provider',
      accepts: ['image/*'],
      outputs: ['text/plain'],
      formats: ['pageofftext'],
      formatMimeTypes: { pageofftext: 'text/plain' },
    node,
    workIdentity,
  }));
  expect(work.capabilities).toEqual(capability);
});

test('switching converters does not reuse the previous Work identity or provider', () => {
  const { readMediaConfigFromForm } = loadConverterSectionHelpers();
  const { readMediaConfigFromElements } = loadMediaConfigHelpers();
  const elements = {
    converter_id: { value: 'converter/new', selectedOptions: [{ dataset: { converterName: 'new', converterEngine: 'remote-node', converterWorkIdentity: 'null' } }] },
    converter_format: { value: 'txt' },
  };
  const form = { elements, querySelectorAll: () => [] };
  const oldWork = { converter: { id: 'converter/old', workIdentity: { nodeId: 'old', workId: 'old-work' }, node: { id: 'old', endpoint: 'https://old.example/' }, custom: 'old' } };
  for (const work of [readMediaConfigFromForm(form, oldWork), readMediaConfigFromElements(elements, form, oldWork)]) {
    expect(work.converter.workIdentity).toBeNull();
    expect(work.converter.node.id).toBe('');
    expect(work.converter.custom).toBeUndefined();
  }
});

test('same-ID converter Works keep distinct option values, exact reload and no inherited provider/options on switch', () => {
  const { renderConverterSection, readMediaConfigFromForm } = loadConverterSectionHelpers();
  const { readMediaConfigFromElements } = loadMediaConfigHelpers();
  const first = { id: 'converter/same', label: 'First', engine: 'remote-node', workIdentity: { nodeId: 'provider', workId: 'first' }, node: { id: 'provider', endpoint: 'https://first.example/index.php' }, formats: ['txt'] };
  const second = { ...first, label: 'Second', workIdentity: { nodeId: 'provider', workId: 'second' }, node: { id: 'provider', endpoint: 'https://second.example/index.php' } };
  const html = renderConverterSection({ work: { converter: second }, converterCatalog: { available: [first, second] } });
  const options = [...html.matchAll(/<option value="([^"]+)"[^>]*data-converter-type[^>]*>/g)].map(match => ({ value: match[1], selected: / selected(?: |>|$)/.test(match[0]) }));
  expect(options).toHaveLength(2);
  expect(options[0].value).not.toBe(options[1].value);
  expect(options.map(option => option.selected)).toEqual([false, true]);
  const elements = {
    converter_id: { value: options[1].value, selectedOptions: [{ dataset: { converterId: second.id, converterName: 'same', converterEngine: 'remote-node', converterWorkIdentity: JSON.stringify(second.workIdentity), converterNode: JSON.stringify(second.node), converterFormats: 'txt' } }] },
    converter_format: { value: 'txt' },
  };
  const form = { elements, querySelectorAll: () => [] };
  const previous = { converter: { ...first, custom: 'old-option', sourceUrl: 'https://old-source.example/' } };
  for (const work of [readMediaConfigFromForm(form, previous), readMediaConfigFromElements(elements, form, previous)]) {
    expect(work.converter.id).toBe('converter/same');
    expect(work.converter.workIdentity).toEqual(second.workIdentity);
    expect(work.converter.node).toEqual(second.node);
    expect(work.converter.custom).toBeUndefined();
    expect(work.converter.sourceUrl).toBeUndefined();
  }
  const unavailable = renderConverterSection({ work: { converter: second }, converterCatalog: { available: [first] } });
  expect(unavailable).toContain('Selected converter unavailable');
  expect(unavailable).not.toMatch(/data-converter-label="First"[^>]* selected/);
});

test('converter format controls use capability formats when UI defaults are stale', () => {
  const { converterFormatOptions, renderConverterSection } = loadConverterSectionHelpers();
  const ui = { format: { options: ['webp', 'jpeg', 'png'] } };
  expect(Array.from(converterFormatOptions(['pageofftext'], ui))).toEqual(['pageofftext']);
  expect(Array.from(converterFormatOptions(['pageofftext'], { format: { options: ['source', 'pageofftext'] } }))).toEqual(['source', 'pageofftext']);
  const html = renderConverterSection({
    work: { converter: { id: 'converter/text' } },
    converterCatalog: { available: [{ id: 'converter/text', enabled: true, formats: ['pageofftext'], ui }] },
  });
  const formatSelect = html.match(/<select[^>]*name="converter_format"[^>]*>([\s\S]*?)<\/select>/)[1];
  expect(formatSelect).toContain('value="pageofftext"');
  expect(formatSelect).not.toContain('value="webp"');
});

test('Converter Work settings expose a typed capability form', () => {
  const { renderWorkConfigFieldsSection } = loadConverterSectionHelpers();
  const html = renderWorkConfigFieldsSection({
    work: {
      type: 'converter',
      capabilities: {
        converter: {
          stableId: 'converter/convert-image',
          engine: 'imagemagick',
          accepts: ['image/tiff'],
          outputs: ['image/png'],
          formats: ['png'],
          defaults: { format: 'png', quality: 'default' },
          network: { publish: false },
        },
      },
    },
  });
  expect(html).toContain('Converter capability');
  expect(html).toContain('Accepted MIME types');
  expect(html).toContain('data-work-config-path="capabilities.converter.accepts"');
  expect(html).toContain('data-work-config-path="capabilities.converter.network.publish"');
  expect(html).not.toContain('edit-work-config-capabilities');
});

test('Converter Work capability fields save as nested Work metadata', () => {
  const { readMediaConfigFromForm, HtmlTextarea, HtmlSelect, HtmlInput } = loadConverterSectionHelpers();
  const fields = [
    Object.assign(new HtmlInput(), {
      value: 'converter',
      dataset: { workConfigPath: 'capabilities.converter.type', workConfigKind: 'text' },
    }),
    Object.assign(new HtmlTextarea(), {
      dataset: { workConfigPath: 'capabilities.converter.accepts', workConfigKind: 'list' },
      value: 'text/plain\ntext/markdown',
    }),
    Object.assign(new HtmlSelect(), {
      dataset: { workConfigPath: 'capabilities.converter.engine', workConfigKind: 'text' },
      value: 'text-copy',
    }),
    Object.assign(new HtmlInput(), {
      type: 'checkbox',
      checked: true,
      dataset: { workConfigPath: 'capabilities.converter.network.publish', workConfigKind: 'boolean' },
    }),
  ];
  const form = {
    elements: {
      work_type: { value: 'converter' },
      converter_id: { value: 'converter/convert-source-text', selectedOptions: [{ dataset: { converterName: 'convert-source-text', converterType: 'converter' } }] },
      converter_quality: { value: 'default' },
      converter_format: { value: 'txt' },
      converter_save_mode: { value: 'new-hidden-work' },
    },
    querySelectorAll(selector) {
      return selector === '[data-work-config-field]' ? fields : [];
    },
  };
  const work = readMediaConfigFromForm(form, { converter: { id: 'selected-on-source' }, capabilities: { other: { retained: true } } });
  expect(work.capabilities).toEqual({
    other: { retained: true },
    converter: {
      type: 'converter',
      accepts: ['text/plain', 'text/markdown'],
      engine: 'text-copy',
      network: { publish: true },
    },
  });
  expect(work.converter.id).toBe('converter/convert-source-text');
});

test('edit controller persists typed Converter capability fields on Work metadata', () => {
  const { readMediaConfigFromElements, HtmlTextarea, HtmlSelect, HtmlInput } = loadMediaConfigHelpers();
  const fields = [
    Object.assign(new HtmlInput(), {
      value: 'converter',
      dataset: { workConfigPath: 'capabilities.converter.type', workConfigKind: 'text' },
    }),
    Object.assign(new HtmlTextarea(), {
      dataset: { workConfigPath: 'capabilities.converter.outputs', workConfigKind: 'list' },
      value: 'text/plain\ntext/html',
    }),
    Object.assign(new HtmlSelect(), {
      dataset: { workConfigPath: 'capabilities.converter.defaults.format', workConfigKind: 'text' },
      value: 'html',
    }),
    Object.assign(new HtmlInput(), {
      type: 'checkbox',
      checked: true,
      dataset: { workConfigPath: 'capabilities.converter.network.publish', workConfigKind: 'boolean' },
    }),
  ];
  const form = { querySelectorAll: () => fields };
  const elements = {
    work_type: { value: 'converter' },
    converter_id: { value: 'converter/convert-source-text', selectedOptions: [{ dataset: { converterName: 'convert-source-text' } }] },
    converter_quality: { value: 'default' },
    converter_format: { value: 'txt' },
    converter_save_mode: { value: 'new-hidden-work' },
  };
  const work = readMediaConfigFromElements(elements, form, { capabilities: { other: true }, converter: { id: 'before' } });
  expect(work.capabilities).toEqual({
    other: true,
    converter: {
      outputs: ['text/plain', 'text/html'],
      defaults: { format: 'html' },
      network: { publish: true },
      type: 'converter',
    },
  });
  expect(work.converter.id).toBe('converter/convert-source-text');
});

test('Markdown starts in single-file mode even when multiple documents match', () => {
  const { renderConverterSection } = loadConverterSectionHelpers();
  const html = renderConverterSection({
    conversionScope: { mimeType: 'text/markdown', sameTypeCount: 2 },
  });
  expect(html).toContain('id="edit-converter-all-of-type" type="checkbox">');
  expect(html).toMatch(/id="editConvertWork"[^>]*>Convert<\/button>/);
  expect(html).toContain('Convert all 2 <strong>text/markdown</strong>');
});

test('file converter does not assume a remote provider and offers same-type bulk conversion', () => {
  const { renderConverterSection } = loadConverterSectionHelpers();
  const html = renderConverterSection({
    mimeType: 'image/heic',
    conversionScope: {
      mimeType: 'image/heic',
      sameTypeCount: 16,
    },
    converterCatalog: {
      available: [],
      remoteNodeUrl: '',
      autoLoadRemote: false,
    },
  });

  expect(html).toContain('id="edit-converter-node-url" name="converter_node_url" type="url" value=""');
  expect(html).toContain('id="edit-converter-all-of-type" type="checkbox" checked');
  expect(html).toContain('Convert all 16 <strong>image/heic</strong> files in this folder');
  expect(html).toContain('id="edit-converter-hide-originals" type="checkbox" checked');
  expect(html).toContain('id="edit-converter-hide-thumbnails" type="checkbox" checked');
  expect(html).toContain('Hide matching <strong>thumb*</strong> files');
  expect(html).toContain('<summary>Output and visibility</summary>');
  expect(html).toContain('<summary>Converter node</summary>');
  expect(html).toContain('Offer your own converter');
  expect(html).toContain('No converted files yet.');
  expect(html).not.toContain('[show]');
  expect(html).not.toContain('Reload converter');
  expect(html).not.toContain('Convert folder images');
  expect(html).not.toContain('This node');
});

test('converter editor loads a remote catalog only after URL change or explicit opt-in', async () => {
  const renderEditPanel = loadRenderEditPanelWithHooks();
  const calls = [];
  const listeners = {};
  const nodeUrlInput = {
    value: '',
    addEventListener(name, listener) {
      listeners[name] = listener;
    },
  };
  const editPanel = {
    hidden: false,
    innerHTML: '',
    querySelector(selector) {
      return selector === '#edit-converter-node-url' ? nodeUrlInput : null;
    },
    querySelectorAll() {
      return [];
    },
  };
  const onLoadConverterNode = async ({ nodeUrl }) => calls.push(nodeUrl);

  renderEditPanel({
    editPanel,
    editRequested: true,
    config: { converterCatalog: { available: [], remoteNodeUrl: '', autoLoadRemote: false } },
    status: { allowed: true, target: 'file', auth: { canEdit: true } },
    onLoadConverterNode,
  });
  await Promise.resolve();
  expect(calls).toEqual([]);

  nodeUrlInput.value = 'https://provider.example/index.php';
  await listeners.change();
  expect(calls).toEqual(['https://provider.example/index.php']);

  calls.length = 0;
  renderEditPanel({
    editPanel,
    editRequested: true,
    config: { converterCatalog: { available: [], remoteNodeUrl: 'https://provider.example/index.php', autoLoadRemote: true } },
    status: { allowed: true, target: 'file', auth: { canEdit: true } },
    onLoadConverterNode,
  });
  await Promise.resolve();
  expect(calls).toEqual(['https://provider.example/index.php']);
});

test('converter selector carries stable Work identity into its selected option', () => {
  const { renderConverterSection } = loadConverterSectionHelpers();
  const html = renderConverterSection({
    mimeType: 'text/plain',
    converterCatalog: {
      available: [{
        id: 'converter/remote-text',
        label: 'Remote text',
        engine: 'remote-node',
        workIdentity: { nodeId: 'poff_node_provider', workId: 'poff_converter_work' },
        node: { id: 'provider' },
      }],
    },
  });

  expect(html).toContain('data-converter-work-identity=');
  expect(html).toContain('poff_node_provider');
  expect(html).toContain('poff_converter_work');
});

test('file edit mode shows a direct link to the original file in a new tab', () => {
  const renderEditPanel = loadRenderEditPanel();
  const editPanel = createEditPanel();

  renderEditPanel({
    editPanel,
    editRequested: true,
    config: {
      title: 'Example',
      description: '',
      srcUrl: '/MAUSMAUS/files/example.json',
      work: {
        type: 'text',
      },
    },
    status: {
      allowed: true,
      target: 'file',
      auth: {
        canEdit: true,
      },
    },
  });

  expect(editPanel.innerHTML).toContain('Edit mode (file)');
  expect(editPanel.innerHTML).toContain('Open original file');
  expect(editPanel.innerHTML).toContain('href="/MAUSMAUS/files/example.json"');
  expect(editPanel.innerHTML).toContain('target="_blank"');
  expect(editPanel.innerHTML).toContain('rel="noopener noreferrer"');
});

test('primary edit actions avoid duplicate destructive controls and hide layout diagnostics', () => {
  const renderEditPanel = loadRenderEditPanel();
  const editPanel = createEditPanel();

  renderEditPanel({
    editPanel,
    editRequested: true,
    config: {
      title: 'Collection',
      description: '',
      work: {
        type: 'folder',
        categories: ['folder', 'collection'],
      },
    },
    status: {
      allowed: true,
      target: 'folder',
      relativePath: 'collection',
      auth: {
        canEdit: true,
      },
    },
    onResetFolderWork() {},
    onDeleteTarget() {},
  });

  expect(editPanel.innerHTML).toContain('id="editMoreToggle">Settings</button>');
  expect(editPanel.innerHTML).toContain('id="editChangeLayout">Layout</button>');
  expect(editPanel.innerHTML).toContain('<summary>Layout source</summary>');
  expect(editPanel.innerHTML).toContain('id="editRegisterPoff"');
  expect(editPanel.innerHTML).toContain('Filters: folder · collection.');
  expect(editPanel.innerHTML).not.toContain('id="editDeleteTarget"');
  expect(editPanel.innerHTML).not.toContain('id="editResetFolderWork"');
  expect(editPanel.innerHTML).not.toContain('More...');
});

test('convert button renders disabled when no converter is selected', () => {
  const renderEditPanel = loadRenderEditPanel();
  const editPanel = createEditPanel();

  renderEditPanel({
    editPanel,
    editRequested: true,
    config: {
      title: 'Example',
      description: '',
      work: {
        type: 'text',
      },
      converterCatalog: {
        available: [],
      },
    },
    status: {
      allowed: true,
      target: 'file',
      auth: {
        canEdit: true,
      },
    },
  });

  expect(editPanel.innerHTML).toContain('id="editConvertWork" disabled');
});

test('converter controls stay attached to inline edit form after being moved below it', () => {
  const renderEditPanel = loadRenderEditPanel();
  const editPanel = createEditPanel();

  renderEditPanel({
    editPanel,
    editRequested: true,
    config: {
      title: 'Example',
      description: '',
      srcUrl: '/MAUSMAUS/files/example.tiff',
      work: {
        type: 'text',
      },
      converterCatalog: {
        available: [
          {
            id: 'converter/convert-text-editor',
            label: 'Convert Text Editor',
          },
        ],
      },
    },
    status: {
      allowed: true,
      target: 'file',
      auth: {
        canEdit: true,
      },
    },
  });

  expect(editPanel.innerHTML).toContain('id="edit-converter-id" name="converter_id" form="inlineEditForm"');
  expect(editPanel.innerHTML).not.toContain('id="edit-converter-source-url"');
  expect(editPanel.innerHTML).toContain('id="edit-converter-quality" name="converter_quality" form="inlineEditForm"');
  expect(editPanel.innerHTML).toContain('id="edit-converter-format" name="converter_format" form="inlineEditForm"');
  expect(editPanel.innerHTML).toContain('id="edit-converter-save-mode" name="converter_save_mode" form="inlineEditForm"');
  expect(editPanel.innerHTML).toContain('class="edit-panel-stack"');
});

test('password section renders for a homefolder mounted under a subpath', () => {
  const renderEditPanel = loadRenderEditPanel({
    window: {
      location: {
        pathname: '/MAUSMAUS/',
      },
      prompt() { return null; },
      confirm() { return false; },
    },
  });
  const editPanel = createEditPanel();

  renderEditPanel({
    editPanel,
    editRequested: true,
    config: {
      __poffRelativePath: '',
      title: 'Root folder',
      description: '',
    },
    status: {
      allowed: true,
      target: 'folder',
      auth: {
        canEdit: true,
      },
    },
  });

  expect(editPanel.innerHTML).toContain('Edit mode (folder)');
  expect(editPanel.innerHTML).toContain('Change password');
  expect(editPanel.innerHTML).toContain('Current password');
});

test('password section stays hidden on the main site root', () => {
  const renderEditPanel = loadRenderEditPanel({
    window: {
      location: {
        pathname: '/',
      },
      prompt() { return null; },
      confirm() { return false; },
    },
  });
  const editPanel = createEditPanel();

  renderEditPanel({
    editPanel,
    editRequested: true,
    config: {
      __poffRelativePath: '',
      title: 'Root folder',
      description: '',
    },
    status: {
      allowed: true,
      target: 'folder',
      auth: {
        canEdit: true,
      },
    },
  });

  expect(editPanel.innerHTML).toContain('Edit mode (folder)');
  expect(editPanel.innerHTML).not.toContain('Change password');
  expect(editPanel.innerHTML).not.toContain('Current password');
});

test('guest edit mode no longer renders the external link submission panel', () => {
  let bindUploadDialogArgs = null;
  let renderUploadSectionArgs = null;
  const renderEditPanel = loadRenderEditPanelWithHooks({
    renderUploadSectionHtml(args) {
      renderUploadSectionArgs = args;
      return '<button id="editOpenUploadDialog" hidden type="button">Submit link</button><dialog id="editUploadDialog"></dialog>';
    },
    bindUploadDialog(args) {
      bindUploadDialogArgs = args;
    },
  });
  const statusEl = { id: 'editInlineStatus' };
  const editPanel = {
    hidden: false,
    innerHTML: '',
    querySelector(selector) {
      if (selector === '#editInlineStatus') {
        return statusEl;
      }
      return null;
    },
    querySelectorAll() {
      return [];
    },
  };

  const result = renderEditPanel({
    editPanel,
    editRequested: true,
    config: {
      tree: [],
    },
    status: {
      allowed: true,
      target: 'folder',
      auth: {
        canEdit: false,
        editModeAllowed: true,
      },
    },
    onUploadFiles() {},
    onCreateBlankFile() {},
    onCreateFolder() {},
    onCreateLink() {},
  });

  expect(editPanel.hidden).toBe(false);
  expect(editPanel.innerHTML).toContain('Edit mode');
  expect(editPanel.innerHTML).not.toContain('Submit external link');
  expect(editPanel.innerHTML).not.toContain('Submit link');
  expect(renderUploadSectionArgs).toBeNull();
  expect(bindUploadDialogArgs).toBeNull();
  expect(result.statusEl).toBe(statusEl);
});

test('file edit mode still renders and binds the add work upload dialog', () => {
  let bindUploadDialogArgs = null;
  let renderUploadSectionArgs = null;
  const renderEditPanel = loadRenderEditPanelWithHooks({
    renderUploadSectionHtml(args) {
      renderUploadSectionArgs = args;
      return '<button id="editOpenUploadDialog" hidden type="button">Add work</button><dialog id="editUploadDialog"></dialog>';
    },
    bindUploadDialog(args) {
      bindUploadDialogArgs = args;
    },
  });
  const statusEl = { id: 'editInlineStatus' };
  const editPanel = {
    hidden: false,
    innerHTML: '',
    querySelector(selector) {
      if (selector === '#editInlineStatus') {
        return statusEl;
      }
      return null;
    },
    querySelectorAll() {
      return [];
    },
  };

  renderEditPanel({
    editPanel,
    editRequested: true,
    config: {
      title: 'Example',
      description: '',
      work: {
        type: 'text',
      },
    },
    status: {
      allowed: true,
      target: 'file',
      auth: {
        canEdit: true,
      },
    },
    onUploadFiles() {},
    onCreateBlankFile() {},
    onCreateFolder() {},
    onCreateLink() {},
  });

  expect(renderUploadSectionArgs).toEqual(expect.objectContaining({
    isFileTarget: true,
    showLauncher: false,
  }));
  expect(bindUploadDialogArgs).toEqual(expect.objectContaining({
    editPanel,
    statusEl,
    externalOnly: false,
  }));
});
