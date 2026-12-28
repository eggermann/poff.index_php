import { converterSelectionKey, readConverterSelection } from '../converter-selection.js';
import { escapeHtml } from '../../core/utils.js';
import {
    extractWorkFields,
    normalizeWorkField,
} from '../work-fields.js';
import {
    getWorkCategoryOptions,
    normalizeWorkCategories,
    renderWorkCategorySection,
} from './categories.js';
import { renderPersistentDetailsSection } from './shared.js';

export const RESERVED_WORK_CONFIG_KEYS = new Set(['type', 'template', 'templateMap', 'layout', 'fields', 'categories', 'category', 'kind', 'converter', 'presentationSource']);
export const PASSWORD_DETAILS_STORAGE_KEY = 'password-details';

function renderMediaTypeOptions(selectedValue = '', catalog = null) {
    const normalizedSelected = String(selectedValue || '').trim();
    const choices = Array.isArray(catalog?.choices) ? catalog.choices : [];
    const options = choices.length
        ? choices.map((choice) => String(choice?.value || '').trim()).filter(Boolean)
        : ['video', 'image', 'audio', 'pdf', 'text', 'link', 'folder', 'other'];

    if (normalizedSelected && !options.includes(normalizedSelected)) {
        options.unshift(normalizedSelected);
    }

    return options
        .filter((option, index) => option && options.indexOf(option) === index)
        .map((option) => `<option value="${escapeHtml(option)}"${option === normalizedSelected ? ' selected' : ''}>${escapeHtml(option)}</option>`)
        .join('');
}

function setNestedWorkConfigValue(work, path, value) {
    const parts = String(path || '').split('.').map((part) => part.trim()).filter(Boolean);
    if (!parts.length) {
        return;
    }
    let target = work;
    for (const part of parts.slice(0, -1)) {
        target[part] = target[part] && typeof target[part] === 'object' && !Array.isArray(target[part])
            ? { ...target[part] }
            : {};
        target = target[part];
    }
    target[parts[parts.length - 1]] = value;
}

function renderWorkValueControl(key, value) {
    const normalizedKey = String(key || '').trim();
    const inputId = `edit-work-config-${normalizedKey}`;
    if (typeof value === 'boolean') {
        return `
            <label class="edit-work-field-value-toggle">
                <input class="edit-work-field-value" id="${escapeHtml(inputId)}" data-work-config-field data-work-config-key="${escapeHtml(normalizedKey)}" data-work-config-kind="checkbox" type="checkbox"${value ? ' checked' : ''}>
            </label>
        `;
    }
    if (typeof value === 'number' && Number.isFinite(value)) {
        return `<input class="form-input edit-work-field-value" id="${escapeHtml(inputId)}" data-work-config-field data-work-config-key="${escapeHtml(normalizedKey)}" data-work-config-kind="number" type="number" step="any" value="${escapeHtml(String(value))}" placeholder="Value">`;
    }
    if (Array.isArray(value) || (value && typeof value === 'object')) {
        const serialized = JSON.stringify(value, null, 2);
        return `<textarea class="form-textarea edit-work-field-value" id="${escapeHtml(inputId)}" data-work-config-field data-work-config-key="${escapeHtml(normalizedKey)}" data-work-config-kind="json" rows="3" placeholder="JSON value">${escapeHtml(serialized)}</textarea>`;
    }
    const isNullable = normalizedKey === 'poster';
    return `<input class="form-input edit-work-field-value" id="${escapeHtml(inputId)}" data-work-config-field data-work-config-key="${escapeHtml(normalizedKey)}" data-work-config-kind="text"${isNullable ? ' data-work-config-nullable="true"' : ''} type="text" value="${escapeHtml(value === null || value === undefined ? '' : String(value))}" placeholder="Value">`;
}

export function readMediaConfigFromForm(form, currentWork = {}) {
    const nextWork = { ...(currentWork && typeof currentWork === 'object' ? currentWork : {}) };
    const typeField = form?.elements?.work_type;
    if (typeField && typeof typeField.value === 'string') {
        const type = typeField.value.trim();
        if (type) {
            nextWork.type = type;
        }
    }
    const configFields = form?.querySelectorAll('[data-work-config-field]') || [];
    configFields.forEach((field) => {
        if (!(field instanceof HTMLInputElement || field instanceof HTMLTextAreaElement || field instanceof HTMLSelectElement)) {
            return;
        }
        const key = String(field.dataset.workConfigKey || '').trim();
        const path = String(field.dataset.workConfigPath || '').trim();
        if (!key && !path) {
            return;
        }
        const assign = (value) => path ? setNestedWorkConfigValue(nextWork, path, value) : (nextWork[key] = value);
        const kind = String(field.dataset.workConfigKind || 'text').trim();
        const isNullable = field.dataset.workConfigNullable === 'true';
        if (field instanceof HTMLInputElement && field.type === 'checkbox') {
            assign(!!field.checked);
            return;
        }
        const rawValue = field.value;
        if (kind === 'number') {
            assign(rawValue === '' ? null : Number(rawValue));
            return;
        }
        if (kind === 'list') {
            assign(String(rawValue || '').split(/[\n,]+/).map((item) => item.trim()).filter(Boolean));
            return;
        }
        if (kind === 'json') {
            const trimmed = String(rawValue || '').trim();
            if (trimmed === '') {
                assign(null);
                return;
            }
            try {
                assign(JSON.parse(trimmed));
            } catch {
                assign(trimmed);
            }
            return;
        }
        const trimmed = String(rawValue || '').trim();
        if (isNullable && trimmed === '') {
            assign(null);
            return;
        }
        assign(rawValue);
    });
    const categories = normalizeWorkCategories(nextWork.categories ?? nextWork.category ?? []);
    nextWork.categories = categories;
    nextWork.category = categories;
    const converter = readConverterSelection(form?.elements || {}, nextWork.converter || {});
    if (converter) nextWork.converter = converter;
    else delete nextWork.converter;
    return nextWork;
}

function renderConverterCapabilitySection(work) {
    const capabilities = work?.capabilities && typeof work.capabilities === 'object' ? work.capabilities : {};
    const converter = capabilities.converter && typeof capabilities.converter === 'object' ? capabilities.converter : {};
    const defaults = converter.defaults && typeof converter.defaults === 'object' ? converter.defaults : {};
    const network = converter.network && typeof converter.network === 'object' ? converter.network : {};
    const execution = converter.execution && typeof converter.execution === 'object' ? converter.execution : {};
    const listValue = (value) => Array.isArray(value) ? value.join('\n') : '';
    const engine = String(converter.engine || 'imagemagick');
    const engineOptions = ['text-copy', 'trusted-php', 'imagemagick', 'simple-image']
        .map((value) => `<option value="${value}"${value === engine ? ' selected' : ''}>${value}</option>`)
        .join('');
    const field = (key, value, kind = 'text', type = 'input') => {
        const id = `edit-converter-capability-${key.replaceAll('.', '-')}`;
        const attributes = `id="${id}" data-work-config-field data-work-config-path="capabilities.converter.${escapeHtml(key)}" data-work-config-kind="${kind}"`;
        return type === 'textarea'
            ? `<textarea class="form-control" rows="3" ${attributes}>${escapeHtml(value)}</textarea>`
            : `<input class="form-control" type="text" ${attributes} value="${escapeHtml(value)}">`;
    };
    return `
        <fieldset class="edit-work-config-fieldset edit-converter-capability">
            <legend class="edit-work-fields-title">Converter capability</legend>
            <input type="hidden" data-work-config-field data-work-config-path="capabilities.converter.type" data-work-config-kind="text" value="converter">
            <div class="small-note">This Work advertises these transformations. PHP runs only when a server operator installs and hash-activates it outside the public Work folder.</div>
            <div class="edit-grid edit-grid-cols">
                <div class="edit-work-config-field">
                    <label class="edit-label" for="edit-converter-capability-engine">Execution engine</label>
                    <select class="form-select" id="edit-converter-capability-engine" data-work-config-field data-work-config-path="capabilities.converter.engine" data-work-config-kind="text">${engineOptions}</select>
                </div>
                <div class="edit-work-config-field">
                    <label class="edit-label" for="edit-converter-capability-stable-id">Compatibility ID</label>
                    <input class="form-control" id="edit-converter-capability-stable-id" value="${escapeHtml(converter.stableId || '')}" readonly>
                </div>
                <div class="edit-work-config-field">
                    <label class="edit-label" for="edit-converter-capability-accepts">Accepted MIME types</label>
                    ${field('accepts', listValue(converter.accepts), 'list', 'textarea')}
                </div>
                <div class="edit-work-config-field">
                    <label class="edit-label" for="edit-converter-capability-outputs">Output MIME types</label>
                    ${field('outputs', listValue(converter.outputs), 'list', 'textarea')}
                </div>
                <div class="edit-work-config-field">
                    <label class="edit-label" for="edit-converter-capability-formats">Output formats</label>
                    ${field('formats', listValue(converter.formats), 'list', 'textarea')}
                </div>
                <div class="edit-work-config-field">
                    <label class="edit-label" for="edit-converter-capability-defaults-format">Default format</label>
                    ${field('defaults.format', String(defaults.format || ''), 'text')}
                </div>
                <div class="edit-work-config-field">
                    <label class="edit-label" for="edit-converter-capability-defaults-quality">Default quality</label>
                    <select class="form-select" id="edit-converter-capability-defaults-quality" data-work-config-field data-work-config-path="capabilities.converter.defaults.quality" data-work-config-kind="text">
                        ${['preview', 'default', 'archival', 'small-web'].map((value) => `<option value="${value}"${String(defaults.quality || 'default') === value ? ' selected' : ''}>${value}</option>`).join('')}
                    </select>
                </div>
                <div class="edit-work-config-field">
                    <label class="edit-label" for="edit-converter-capability-execution-file">Private implementation filename</label>
                    ${field('execution.file', String(execution.file || ''), 'text')}
                </div>
                <div class="edit-work-config-field">
                    <label class="edit-label" for="edit-converter-capability-format-mimes">Format MIME mapping (JSON)</label>
                    ${field('formatMimeTypes', JSON.stringify(converter.formatMimeTypes || {}, null, 2), 'json', 'textarea')}
                </div>
            </div>
            <label class="edit-inline-toggle" for="edit-converter-capability-publish">
                <input id="edit-converter-capability-publish" type="checkbox" data-work-config-field data-work-config-path="capabilities.converter.network.publish" data-work-config-kind="boolean"${network.publish === true ? ' checked' : ''}>
                <span><strong>Publish this capability to trusted peers</strong><small>Execution still requires the node operator's peer authorization.</small></span>
            </label>
        </fieldset>
    `;
}

export function renderWorkConfigFieldsSection(config = {}) {
    const work = (config?.work && typeof config.work === 'object') ? config.work : {};
    const workType = String(work.type || '').trim();
    const catalog = config?.workTemplateCatalog && typeof config.workTemplateCatalog === 'object'
        ? config.workTemplateCatalog
        : null;
    const categoryOptions = getWorkCategoryOptions(catalog);
    const fieldNames = new Set(extractWorkFields(work).map((field) => field.name));
    const dynamicKeys = Object.keys(work).filter((key) => !RESERVED_WORK_CONFIG_KEYS.has(key)
        && key !== 'type'
        && !(workType === 'converter' && key === 'capabilities')
        && !fieldNames.has(key));
    const workTypeSummary = dynamicKeys.length ? dynamicKeys.join(', ') : 'No additional work fields yet.';
    const selectedValue = String(work.template || catalog?.selected || workType || '').trim();
    return `
        <div class="edit-work-fields edit-work-media">
            <div class="edit-work-fields-header">
                <div>
                    <div class="edit-work-fields-title">Work settings</div>
                    <div class="small-note">Derived from the current work config. Each worktype exposes its own fields here.</div>
                </div>
            </div>
            <div class="edit-grid edit-grid-cols">
                <div>
                    <label class="edit-label" for="edit-work-type">Work type</label>
                    <select class="form-select" id="edit-work-type" name="work_type">
                        ${renderMediaTypeOptions(selectedValue || 'video', catalog)}
                    </select>
                    <div class="small-note">${catalog?.detectedMime
            ? `Detected ${escapeHtml(catalog.detectedMime)}${catalog.detectedExtension ? ` · .${escapeHtml(catalog.detectedExtension)}` : ''} · showing ${escapeHtml(catalog.detectedKind || 'current')} templates`
            : 'Base family for the current item.'}</div>
                </div>
                <div>
                    <div class="edit-label">Current work fields</div>
                    <div class="small-note">${escapeHtml(workTypeSummary)}</div>
                </div>
            </div>
            ${categoryOptions.length || normalizeWorkCategories(work.categories ?? work.category ?? []).length
                ? renderWorkCategorySection(config)
                : ''}
            ${dynamicKeys.length ? `
            <div class="edit-work-config-grid">
                ${dynamicKeys.map((key) => `
                    <div class="edit-work-config-field">
                        <label class="edit-label" for="edit-work-config-${escapeHtml(key)}">work.${escapeHtml(key)}</label>
                        ${renderWorkValueControl(key, work[key])}
                    </div>
                `).join('')}
            </div>
            ` : ''}
            ${workType === 'converter' ? renderConverterCapabilitySection(work) : ''}
        </div>
    `;
}

export function renderRemoteWorkPresentationSection(config = {}) {
    const work = config?.work && typeof config.work === 'object' ? config.work : {};
    const layout = work?.layout && typeof work.layout === 'object' ? work.layout : {};
    const source = work?.presentationSource && typeof work.presentationSource === 'object' ? work.presentationSource : {};
    const localLayoutDirectory = `.works/${String(config?.name || config?.path || 'item').split('/').pop()}.layout`;
    const hasLocalPresentation = String(layout.sectionDirectory || '').trim() === localLayoutDirectory || Boolean(source.url);
    const sourceUrl = String(source.url || '').trim();
    const sourceTitle = String(source.title || '').trim();
    return `
        <div class="edit-work-fields edit-remote-presentation">
            <div class="edit-work-fields-header">
                <div>
                    <div class="edit-work-fields-title">Reuse complete work presentation</div>
                    <div class="small-note">Copy <code>work.hbs</code>, <code>style.css</code>, and <code>script.js</code> from another file work. Your local media stays unchanged.</div>
                </div>
            </div>
            ${sourceUrl ? `
            <div class="edit-remote-presentation-current">
                <span>Current presentation source:</span>
                <a href="${escapeHtml(sourceUrl)}" target="_blank" rel="noopener noreferrer">${escapeHtml(sourceTitle || sourceUrl)}</a>
            </div>
            ` : ''}
            <div class="edit-remote-presentation-check">
                <div>
                    <label class="edit-label" for="edit-remote-presentation-url">Remote file-work URL</label>
                    <input class="form-input" id="edit-remote-presentation-url" type="url" value="${escapeHtml(sourceUrl)}" placeholder="https://pageoff.de/?view=1&file=works%2Fimage.jpg">
                    <div class="small-note">Poff checks file type and all three presentation files. Existing local presentation files are backed up, then replaced together.</div>
                </div>
                <button class="btn btn-secondary" type="button" id="editCheckRemotePresentation">Check presentation</button>
            </div>
            <div class="edit-status" id="editRemotePresentationStatus"></div>
            <div class="edit-remote-presentation-offer" id="editRemotePresentationOffer" role="status" hidden>
                <div class="edit-remote-presentation-offer-head">
                    <span class="edit-remote-presentation-offer-dot" aria-hidden="true"></span>
                    <div>
                        <strong id="editRemotePresentationOfferTitle">Remote presentation</strong>
                        <small id="editRemotePresentationOfferMeta"></small>
                    </div>
                </div>
                <a id="editRemotePresentationSource" target="_blank" rel="noopener noreferrer">View source work</a>
                <div class="edit-remote-presentation-conflict" id="editRemotePresentationConflict" hidden></div>
                <div class="edit-remote-presentation-files">
                    <details><summary id="editRemotePresentationHbsMeta">work.hbs</summary><pre><code id="editRemotePresentationHbs"></code></pre></details>
                    <details><summary id="editRemotePresentationCssMeta">style.css</summary><pre><code id="editRemotePresentationCss"></code></pre></details>
                    <details><summary id="editRemotePresentationJsMeta">script.js</summary><pre><code id="editRemotePresentationJs"></code></pre></details>
                </div>
                <label class="small-note" id="editRemotePresentationScriptTrust" hidden>
                    <input type="checkbox" id="editRemotePresentationTrustScript">
                    I reviewed <code>script.js</code> and approve running it with this Node's page access.
                </label>
                <button class="btn" type="button" id="editApplyRemotePresentation" disabled>${hasLocalPresentation ? 'Replace complete presentation' : 'Copy complete presentation'}</button>
            </div>
        </div>
    `;
}

export function converterFormatOptions(formats, ui) {
    const advertised = Array.isArray(formats) ? formats.map((item) => String(item || '').trim()).filter(Boolean) : [];
    const configured = Array.isArray(ui?.format?.options) ? ui.format.options.map((item) => String(item || '').trim()).filter(Boolean) : [];
    if (!advertised.length) {
        return configured.length ? configured : ['source'];
    }
    const options = configured.filter((item) => item === 'source' || advertised.includes(item));
    for (const item of advertised) {
        if (!options.includes(item)) options.push(item);
    }
    return options;
}

export function renderConverterSection(config = {}) {
    const catalog = (config?.converterCatalog && typeof config.converterCatalog === 'object') ? config.converterCatalog : null;
    const available = Array.isArray(catalog?.available) ? catalog.available : [];
    const work = (config?.work && typeof config.work === 'object') ? config.work : {};
    const converter = (work.converter && typeof work.converter === 'object') ? work.converter : {};
    const explicitIdentity = converter.workIdentity !== undefined && converter.workIdentity !== null;
    const selectedDefinition = converter.id
        ? (available.find(item => explicitIdentity
            ? converterSelectionKey(item) === converterSelectionKey(converter)
            : item?.id === converter.id) || null)
        : (available.find(item => item?.enabled !== false) || null);
    const selectedKey = converter.id ? converterSelectionKey(selectedDefinition || converter) : converterSelectionKey(selectedDefinition);
    const selectedId = String(selectedDefinition?.id || converter.id || '').trim();
    const converterNode = converter.node && typeof converter.node === 'object' ? converter.node : {};
    const remoteNodeUrl = String(catalog?.remoteNodeUrl || converterNode.baseUrl || '').trim();
    const conversionScope = config?.conversionScope && typeof config.conversionScope === 'object'
        ? config.conversionScope
        : {};
    const sameTypeCount = Math.max(1, Number(conversionScope.sameTypeCount || 1));
    const scopeMimeType = String(conversionScope.mimeType || config?.mimeType || 'this type').trim();
    const defaults = selectedDefinition?.defaults || {};
    const ui = selectedDefinition?.ui && typeof selectedDefinition.ui === 'object' ? selectedDefinition.ui : {};
    const selectedQuality = String(converter.quality || defaults.quality || 'default');
    const selectedFormat = String(converter.format || defaults.format || '');
    const selectedSaveMode = String(converter.saveMode || defaults.saveMode || 'new-hidden-work');
    const bulkDefault = sameTypeCount > 1 && scopeMimeType !== 'text/markdown'
        && selectedSaveMode !== 'temporary-preview-only';
    const convertDisabled = !selectedDefinition || selectedDefinition.enabled === false;
    const unsupportedMessage = catalog && catalog.webReadable === false
        ? '<div class="edit-status">This file is not directly web-readable. Choose a converter to create a poff-standard work.</div>'
        : '';
    const options = [
        '<option value="">none</option>',
        ...[...available, ...(converter.id && !selectedDefinition ? [{ ...converter, label: 'Selected converter unavailable — configure its owning Work/provider', enabled: false }] : [])].map((item) => {
            const disabled = item.enabled === false;
            const label = `${item.label || item.id}${disabled && item.disabledReason ? ` (${item.disabledReason})` : ''}`;
            return `<option value="${escapeHtml(converterSelectionKey(item))}" data-converter-id="${escapeHtml(item.id || '')}" data-converter-type="${escapeHtml(item.type || 'converter')}" data-converter-name="${escapeHtml(item.name || '')}" data-converter-label="${escapeHtml(item.label || '')}" data-converter-description="${escapeHtml(item.description || '')}" data-converter-engine="${escapeHtml(item.engine || '')}" data-converter-path="${escapeHtml(item.path || '')}" data-converter-viewer-href="${escapeHtml(item.viewerHref || '')}" data-converter-url="${escapeHtml(item.url || '')}" data-converter-formats="${escapeHtml(Array.isArray(item.formats) ? item.formats.join(',') : '')}" data-converter-accepts="${escapeHtml(JSON.stringify(item.accepts || []))}" data-converter-outputs="${escapeHtml(JSON.stringify(item.outputs || []))}" data-converter-format-mime-types="${escapeHtml(JSON.stringify(item.formatMimeTypes || {}))}" data-converter-node="${escapeHtml(JSON.stringify(item.node || null))}" data-converter-work-identity="${escapeHtml(JSON.stringify(item.workIdentity || null))}" data-converter-ui="${escapeHtml(JSON.stringify(item.ui || {}))}" data-converter-defaults="${escapeHtml(JSON.stringify(item.defaults || {}))}"${converterSelectionKey(item) === selectedKey ? ' selected' : ''}${disabled ? ' disabled' : ''}>${escapeHtml(label)}</option>`;
        }),
    ].join('');
    const generated = Array.isArray(config.generatedWorks) ? config.generatedWorks : [];
    const formatOptionLabel = (value) => {
        const normalized = String(value || '');
        return normalized === 'source' ? 'same as source' : normalized;
    };
    const renderSelectOptions = (values, selected, labeler = null) => Array.isArray(values)
        ? values.map((value) => {
            const normalized = String(value || '');
            const label = typeof labeler === 'function' ? labeler(normalized) : normalized;
            return `<option value="${escapeHtml(normalized)}"${normalized === String(selected || '') ? ' selected' : ''}>${escapeHtml(label)}</option>`;
        }).join('')
        : '';
    const formatOptions = converterFormatOptions(selectedDefinition?.formats, ui);
    const qualityOptions = Array.isArray(ui?.quality?.options) && ui.quality.options.length ? ui.quality.options : ['preview', 'default', 'archival', 'small-web'];
    const saveModeOptions = Array.isArray(ui?.saveMode?.options) && ui.saveMode.options.length ? ui.saveMode.options : ['new-hidden-work', 'replace-generated-work', 'temporary-preview-only'];
    const formatLabel = String(ui?.format?.label || 'Output format');
    const qualityLabel = String(ui?.quality?.label || 'Quality');
    const saveModeLabel = String(ui?.saveMode?.label || 'Save mode');
    return `
        <div class="edit-work-fields edit-work-converter">
            <div class="edit-work-fields-header">
                <div>
                    <div class="edit-work-fields-title">Convert file</div>
                    <div class="small-note">Converter found through Poff node. Results return to this folder.</div>
                </div>
            </div>
            ${unsupportedMessage}
            <div class="edit-converter-primary">
                <div>
                    <label class="edit-label" for="edit-converter-id">Converter</label>
                    <select class="form-select" id="edit-converter-id" name="converter_id" form="inlineEditForm">
                        ${options}
                    </select>
                </div>
                <button class="btn" type="button" id="editConvertWork"${convertDisabled ? ' disabled' : ''}>${bulkDefault ? `Convert all ${sameTypeCount}` : 'Convert'}</button>
            </div>
            ${sameTypeCount > 1 ? `
            <label class="edit-inline-toggle" for="edit-converter-all-of-type">
                <input id="edit-converter-all-of-type" type="checkbox"${bulkDefault ? ' checked' : ''}>
                Convert all ${sameTypeCount} <strong>${escapeHtml(scopeMimeType)}</strong> files in this folder
            </label>
            ` : ''}
            <details class="edit-converter-options">
                <summary>Output and visibility</summary>
                <div class="edit-grid edit-grid-cols">
                    <div>
                        <label class="edit-label" for="edit-converter-quality">${escapeHtml(qualityLabel)}</label>
                        <select class="form-select" id="edit-converter-quality" name="converter_quality" form="inlineEditForm">
                            ${renderSelectOptions(qualityOptions, selectedQuality)}
                        </select>
                    </div>
                    <div>
                        <label class="edit-label" for="edit-converter-format">${escapeHtml(formatLabel)}</label>
                        <select class="form-select" id="edit-converter-format" name="converter_format" form="inlineEditForm">
                            ${renderSelectOptions(formatOptions, selectedFormat, formatOptionLabel)}
                        </select>
                    </div>
                    <div>
                        <label class="edit-label" for="edit-converter-save-mode">${escapeHtml(saveModeLabel)}</label>
                        <select class="form-select" id="edit-converter-save-mode" name="converter_save_mode" form="inlineEditForm">
                            ${renderSelectOptions(saveModeOptions, selectedSaveMode)}
                        </select>
                    </div>
                </div>
                ${sameTypeCount > 1 ? `
                <label class="edit-inline-toggle" for="edit-converter-hide-originals">
                    <input id="edit-converter-hide-originals" type="checkbox" checked>
                    Show only converted files after conversion
                </label>
                <label class="edit-inline-toggle" for="edit-converter-hide-thumbnails">
                    <input id="edit-converter-hide-thumbnails" type="checkbox" checked>
                    Hide matching <strong>thumb*</strong> files
                </label>
                ` : ''}
            </details>
            <details class="edit-converter-options">
                <summary>Converter node</summary>
                <div class="edit-converter-node-settings">
                    <div>
                        <label class="edit-label" for="edit-converter-node-url">Node URL</label>
                        <input class="form-input" id="edit-converter-node-url" name="converter_node_url" type="url" value="${escapeHtml(remoteNodeUrl)}">
                        <div class="small-note">Offers load automatically when URL changes.</div>
                    </div>
                    <button class="btn btn-secondary" type="button" id="editLoadLocalConverters">Local converters</button>
                    <button class="btn btn-secondary" type="button" id="editCreateConverter">Offer your own converter</button>
                </div>
            </details>
            <div class="small-note">
                ${generated.length ? `${generated.length} converted ${generated.length === 1 ? 'file' : 'files'} available.` : 'No converted files yet.'}
            </div>
            <div id="edit-conversion-result" aria-live="polite" hidden></div>
        </div>
    `;
}

export function renderDirectFileLink(config = {}, status = {}) {
    if (status?.target !== 'file') {
        return '';
    }
    const directUrl = String(config?.srcUrl || '').trim();
    if (!directUrl) {
        return '';
    }
    return `
        <div class="small-note">
            <a href="${escapeHtml(directUrl)}" target="_blank" rel="noopener noreferrer">Open original file</a>
        </div>
    `;
}

export function renderPasswordChangeSection(status = {}) {
    if (!status?.auth?.canEdit) {
        return '';
    }
    if (status?.target !== 'folder') {
        return '';
    }
    const relativePath = String(status?.relativePath || '').trim();
    if (relativePath !== '') {
        return '';
    }
    const pathname = typeof window?.location?.pathname === 'string'
        ? window.location.pathname.trim()
        : '';
    const normalizedPathname = pathname.replace(/\/+$/, '') || '/';
    if (normalizedPathname === '/') {
        return '';
    }

    const configPath = String(status?.auth?.configPath || '').trim();
    return renderPersistentDetailsSection({
        storageKey: PASSWORD_DETAILS_STORAGE_KEY,
        defaultOpen: true,
        id: 'editPasswordDetails',
        className: 'edit-work-fields edit-password-details',
        summaryClassName: 'edit-password-details-summary',
        bodyClassName: 'edit-inline edit-password-details-body',
        titleHtml: 'Change password',
        noteHtml: `Updates <code>.poff-auth.php</code>${configPath ? ` at <code>${escapeHtml(configPath)}</code>` : ''}.`,
        bodyHtml: `
            <form id="editPasswordForm" class="edit-inline">
                <div>
                    <label class="edit-label" for="edit-current-password">Current password</label>
                    <input class="form-input" id="edit-current-password" type="password" name="currentPassword" autocomplete="current-password">
                </div>
                <div>
                    <label class="edit-label" for="edit-new-password">New password</label>
                    <input class="form-input" id="edit-new-password" type="password" name="newPassword" autocomplete="new-password">
                </div>
                <div>
                    <label class="edit-label" for="edit-confirm-password">Confirm new password</label>
                    <input class="form-input" id="edit-confirm-password" type="password" name="confirmPassword" autocomplete="new-password">
                </div>
                <div class="edit-inline-actions">
                    <button class="btn btn-secondary" type="submit">Change password</button>
                </div>
                <div class="edit-status" id="editPasswordStatus"></div>
            </form>
        `,
    });
}
