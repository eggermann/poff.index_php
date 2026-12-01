import { readConverterSelection } from '../converter-selection.js';
export function buildConverterSaveAs(sourceName, format) {
    const normalizedFormat = String(format || '').trim().toLowerCase();
    if (!normalizedFormat || normalizedFormat === 'source') {
        return sourceName;
    }
    return `${sourceName.replace(/\.[^.]+$/, '')}.${normalizedFormat}`;
}

export function resolveConverterPayloadProvider() {
    if (typeof window.poffConverterPayloadProvider === 'function') {
        return window.poffConverterPayloadProvider;
    }

    if (typeof document?.getElementById !== 'function') {
        return null;
    }

    const contentFrame = document.getElementById('contentFrame');
    const previewRoot = contentFrame?.shadowRoot || contentFrame;
    if (!previewRoot || typeof previewRoot.querySelector !== 'function') {
        return null;
    }

    const providerHost = previewRoot.querySelector('[data-poff-converter-provider="true"]');
    if (providerHost && typeof providerHost.__poffConverterPayloadProvider === 'function') {
        return providerHost.__poffConverterPayloadProvider;
    }

    return null;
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

export function readMediaConfigFromElements(elements, form, currentWork = {}) {
    const nextWork = { ...(currentWork && typeof currentWork === 'object' ? currentWork : {}) };
    const normalizeSourceUrl = (value) => {
        const raw = String(value || '').trim();
        if (!raw) {
            return '';
        }
        try {
            const baseHref = typeof window?.location?.href === 'string' && window.location.href
                ? window.location.href
                : 'http://localhost/';
            return new URL(raw, baseHref).toString();
        } catch {
            return raw;
        }
    };
    const typeField = elements.work_type;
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
    const converter = readConverterSelection(elements, nextWork.converter || {});
    if (converter) {
        const sourceUrl = normalizeSourceUrl(elements.converter_source_url?.value || '');
        if (sourceUrl) converter.sourceUrl = sourceUrl;
        else delete converter.sourceUrl;
        nextWork.converter = converter;
    } else delete nextWork.converter;
    return nextWork;
}
