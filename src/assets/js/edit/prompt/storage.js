import { defaultPromptSettings, promptHistoryKey, promptSettingsKey } from './constants.js';

// Match v2 editor token scoping. Origin-wide legacy entries have no known
// owner, so leave them untouched and never send them to the current Node.
function installationKey(key) {
    return key + ':' + window.location.pathname;
}

function readRecord(key) {
    const record = JSON.parse(localStorage.getItem(installationKey(key)) || '{}');
    return record && typeof record === 'object' && !Array.isArray(record) ? record : {};
}

function providerName(value) {
    return ['openai', 'gemini'].includes(value) ? value : 'local';
}

export function loadPromptSettings(selectedProvider) {
    try {
        const stored = readRecord(promptSettingsKey);
        const provider = providerName(selectedProvider ?? stored.provider);
        const key = stored.apiKeys?.[provider];
        return {
            ...defaultPromptSettings,
            provider,
            model: typeof stored.model === 'string' ? stored.model : '',
            endpoint: stored.endpoint || defaultPromptSettings.endpoint,
            apiKey: provider !== 'local' && typeof key === 'string' ? key : '',
            streamPreview: stored.streamPreview !== false,
        };
    } catch (err) {
        return { ...defaultPromptSettings };
    }
}

export function savePromptSettings(settings, { reset = false } = {}) {
    try {
        const provider = providerName(settings?.provider);
        const apiKeys = {};
        const previous = reset ? null : readRecord(promptSettingsKey).apiKeys;
        for (const name of ['openai', 'gemini']) {
            const value = name === provider ? settings?.apiKey : previous?.[name];
            if (typeof value === 'string' && value !== '') apiKeys[name] = value;
        }
        localStorage.setItem(installationKey(promptSettingsKey), JSON.stringify({
            provider,
            model: settings?.model || '',
            endpoint: settings?.endpoint || '',
            apiKeys,
            streamPreview: settings?.streamPreview !== false,
        }));
    } catch (err) {
        // Storage can be disabled.
    }
}

function historyScope(path, mode, workId) {
    return JSON.stringify([mode || 'folder', String(path ?? ''), workId]);
}

export function readStoredHistory(path, mode, workId) {
    if (!workId) return [];
    try {
        const list = readRecord(promptHistoryKey)[historyScope(path, mode, workId)];
        return Array.isArray(list) ? list : [];
    } catch (err) {
        return [];
    }
}

export function writeStoredHistory(path, history, mode, workId) {
    if (!workId) return;
    try {
        const stored = readRecord(promptHistoryKey);
        const scope = historyScope(path, mode, workId);
        if (history.length) stored[scope] = history;
        else delete stored[scope];
        localStorage.setItem(installationKey(promptHistoryKey), JSON.stringify(stored));
    } catch (err) {
        // Storage can be disabled.
    }
}
