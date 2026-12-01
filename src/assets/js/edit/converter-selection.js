// UI keys distinguish Works; persisted and wire IDs remain unchanged.
export function converterSelectionKey(converter = {}) {
    const identity = converter?.workIdentity;
    if (identity !== undefined && identity !== null) {
        if (typeof identity !== 'object' || !String(identity.nodeId || '').trim() || !String(identity.workId || '').trim()) {
            return `invalid:${encodeURIComponent(JSON.stringify(identity))}`;
        }
        return `work:${encodeURIComponent(String(identity.nodeId).trim())}:${encodeURIComponent(String(identity.workId).trim())}`;
    }
    return String(converter?.id || '').trim();
}

export function readConverterSelection(elements = {}, stored = {}) {
    const select = elements.converter_id;
    const option = select?.selectedOptions?.[0];
    const data = option?.dataset || {};
    const id = String(data.converterId || select?.value || '').trim();
    if (!id) return null;
    const parse = (key, fallback) => {
        try {
            const value = JSON.parse(data[key] || '');
            return value && typeof value === 'object' ? value : fallback;
        } catch {
            return fallback;
        }
    };
    const hasIdentity = Object.prototype.hasOwnProperty.call(data, 'converterWorkIdentity');
    const workIdentity = hasIdentity ? parse('converterWorkIdentity', null) : (String(stored.id || '').trim() === id ? (stored.workIdentity || null) : null);
    const reference = { id, workIdentity };
    const same = converterSelectionKey(reference) === converterSelectionKey(stored);
    const previous = same ? stored : {};
    const engine = String(data.converterEngine || '').trim();
    const node = parse('converterNode', null);
    return {
        ...previous,
        id,
        type: String(data.converterType || 'converter').trim() || 'converter',
        name: String(data.converterName || previous.name || id.split('/').pop() || 'converter').trim(),
        enabled: true,
        path: String(data.converterPath || '').trim(),
        viewerHref: String(data.converterViewerHref || '').trim(),
        url: String(data.converterUrl || '').trim(),
        label: String(data.converterLabel || '').trim(),
        description: String(data.converterDescription || '').trim(),
        accepts: Array.isArray(parse('converterAccepts', [])) ? parse('converterAccepts', []) : [],
        outputs: Array.isArray(parse('converterOutputs', [])) ? parse('converterOutputs', []) : [],
        formats: String(data.converterFormats || '').split(',').map(value => value.trim()).filter(Boolean),
        formatMimeTypes: parse('converterFormatMimeTypes', {}),
        defaults: parse('converterDefaults', {}),
        ui: parse('converterUi', {}),
        node: engine === 'remote-node'
            ? (node || (typeof previous.node === 'object' ? previous.node : { id: '', baseUrl: '', mcpUrl: '', endpoint: '', converterId: '' }))
            : 'local',
        workIdentity: hasIdentity ? workIdentity : (previous.workIdentity || null),
        quality: String(elements.converter_quality?.value || 'default').trim() || 'default',
        format: String(elements.converter_format?.value || '').trim() || 'source',
        saveMode: String(elements.converter_save_mode?.value || 'new-hidden-work').trim() || 'new-hidden-work',
        hiddenByDefault: true,
    };
}
