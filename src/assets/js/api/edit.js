const PROMPT_REQUEST_TIMEOUT_MS = 300000;
const EDIT_AUTH_TOKEN_STORAGE_KEY = 'poff.editorAuthToken';

function safeLocalStorage() {
    try {
        return window.localStorage || null;
    } catch (err) {
        return null;
    }
}

function scopedAuthStorageKey() {
    return `${EDIT_AUTH_TOKEN_STORAGE_KEY}:${window.location.pathname}`;
}

export function retireEditorAuthUrl() {
    try {
        const url = new URL(window.location.href);
        if (url.searchParams.has('authToken') && typeof window.history?.replaceState === 'function') {
            url.searchParams.delete('authToken');
            window.history.replaceState(window.history.state, '', `${url.pathname}${url.search}${url.hash}`);
        }
    } catch {
        // Restricted browser history does not affect server-side auth policy.
    }
}

export function getEditorAuthToken() {
    const storage = safeLocalStorage();
    if (!storage) {
        return '';
    }
    try {
        const scoped = String(storage.getItem(scopedAuthStorageKey()) || '').trim();
        if (scoped) return scoped;
        const legacy = String(storage.getItem(EDIT_AUTH_TOKEN_STORAGE_KEY) || '').trim();
        return legacy.startsWith('poff_v2.') ? '' : legacy;
    } catch (err) {
        return '';
    }
}

export function setEditorAuthToken(token) {
    const storage = safeLocalStorage();
    if (!storage) {
        return;
    }
    const value = String(token || '').trim();
    try {
        if (value === '') {
            storage.removeItem(scopedAuthStorageKey());
            storage.removeItem(EDIT_AUTH_TOKEN_STORAGE_KEY);
        } else {
            storage.setItem(value.startsWith('poff_v2.') ? scopedAuthStorageKey() : EDIT_AUTH_TOKEN_STORAGE_KEY, value);
            if (value.startsWith('poff_v2.')) storage.removeItem(EDIT_AUTH_TOKEN_STORAGE_KEY);
            else storage.removeItem(scopedAuthStorageKey());
        }
    } catch (err) {
        // Ignore storage failures in privacy-restricted browsers.
    }
}

export function clearEditorAuthToken() {
    setEditorAuthToken('');
}

function withEditorAuthHeaders(headers = {}) {
    const token = getEditorAuthToken();
    if (token === '') {
        return { ...headers };
    }
    return {
        ...headers,
        'X-Poff-Editor-Auth': token,
    };
}

export function previewMarkdown(path, content, signal) {
    const url = new URL(window.location.href);
    url.search = '?edit=markdown-preview';
    url.hash = '';
    return fetch(url, {
        method: 'POST',
        headers: withEditorAuthHeaders({ 'Content-Type': 'application/json' }),
        credentials: 'same-origin',
        redirect: 'error',
        body: JSON.stringify({ path, content }),
        signal,
    });
}

function appendFormValue(formBody, key, value) {
    if (value === undefined || value === null) {
        return;
    }
    if (Array.isArray(value)) {
        // PHP form decoding otherwise drops the key and preserves the old history.
        if (key === 'promptHistory' && value.length === 0) {
            formBody.set(key, '');
        }
        value.forEach((item, index) => {
            appendFormValue(formBody, `${key}[${index}]`, item);
        });
        return;
    }
    if (typeof value === 'object') {
        Object.entries(value).forEach(([childKey, childValue]) => {
            appendFormValue(formBody, `${key}[${childKey}]`, childValue);
        });
        return;
    }
    formBody.set(key, String(value));
}

export function buildCmsUrl(action, path) {
    const url = new URL(window.location.pathname, window.location.origin);
    url.searchParams.set('edit', action);
    if (path) {
        url.searchParams.set('path', path);
    }
    return url.toString();
}

export function buildLocalModelsUrl(endpoint = '') {
    const fallback = 'http://127.0.0.1:1234/v1/models';
    const rawEndpoint = String(endpoint || '').trim();
    if (rawEndpoint === '') {
        return fallback;
    }
    try {
        const url = new URL(rawEndpoint);
        const normalizedPath = url.pathname.replace(/\/+$/, '');
        if (/\/v1\/chat\/completions$/i.test(normalizedPath)) {
            url.pathname = normalizedPath.replace(/\/v1\/chat\/completions$/i, '/v1/models');
        } else if (/\/v1\/responses$/i.test(normalizedPath)) {
            url.pathname = normalizedPath.replace(/\/v1\/responses$/i, '/v1/models');
        } else if (!/\/v1\/models$/i.test(normalizedPath)) {
            url.pathname = '/v1/models';
        }
        url.search = '';
        url.hash = '';
        return url.toString();
    } catch (err) {
        return fallback;
    }
}

export async function requestPromptModels({ provider = 'local', endpoint = '', apiKey = '' } = {}) {
    const url = buildCmsUrl('models', '');
    try {
        const res = await fetch(url, {
            redirect: 'error',
            method: 'POST',
            headers: {
                'Accept': 'application/json',
                'Content-Type': 'application/json',
                ...withEditorAuthHeaders(),
            },
            body: JSON.stringify({
                provider,
                endpoint,
                apiKey,
            }),
        });
        const responseText = await res.text();
        let data = null;
        try {
            data = responseText ? JSON.parse(responseText) : null;
        } catch (err) {
            data = null;
        }
        if (!res.ok) {
            return {
                error: (data && typeof data.error === 'string' ? data.error : '')
                    || responseText.trim()
                    || `Local models proxy failed (HTTP ${res.status}).`,
                models: [],
            };
        }
        return {
            error: typeof data?.error === 'string' ? data.error : undefined,
            models: Array.isArray(data?.models) ? data.models : [],
        };
    } catch (err) {
        return {
            error: err?.message || 'Local models endpoint unavailable.',
            models: [],
        };
    }
}

export async function requestLocalPromptModels(endpoint = '') {
    return requestPromptModels({ provider: 'local', endpoint });
}

export async function requestEditConfig(action, payload) {
    const url = buildCmsUrl(action, payload.path || '');
    const isSaveAction = action === 'save';
    try {
        const res = await fetch(url, {
            redirect: 'error',
            method: action === 'config' ? 'GET' : 'POST',
            headers: {
                'Accept': 'application/json',
                ...(action === 'config' ? {} : isSaveAction
                    ? { 'Content-Type': 'application/x-www-form-urlencoded;charset=UTF-8' }
                    : { 'Content-Type': 'application/json' }),
                ...withEditorAuthHeaders(),
            },
            body: action === 'config'
                ? undefined
                : isSaveAction
                    ? (() => {
                        const formBody = new URLSearchParams();
                        Object.entries(payload || {}).forEach(([key, value]) => {
                            appendFormValue(formBody, key, value);
                        });
                        return formBody.toString();
                    })()
                    : JSON.stringify(payload),
        });
        const responseText = await res.text();
        let data = null;
        try {
            data = responseText ? JSON.parse(responseText) : null;
        } catch (err) {
            data = null;
        }
        if (!res.ok) {
            return {
                allowed: false,
                error: (data && typeof data.error === 'string' ? data.error : '')
                    || responseText.trim()
                    || `Edit request failed (HTTP ${res.status}).`,
            };
        }
        return data || { allowed: false, error: 'Edit endpoint returned invalid JSON.' };
    } catch (err) {
        return { allowed: false, error: 'Edit endpoint unavailable.' };
    }
}

export async function requestMcpRoute(route, payload = {}) {
    const url = new URL(window.location.pathname, window.location.origin);
    url.searchParams.set('mcp', '1');
    url.searchParams.set('route', route);
    try {
        const res = await fetch(url.toString(), {
            method: 'POST',
            headers: {
                'Accept': 'application/json',
                'Content-Type': 'application/json',
                ...withEditorAuthHeaders(),
            },
            body: JSON.stringify(payload),
        });
        const responseText = await res.text();
        let data = null;
        try {
            data = responseText ? JSON.parse(responseText) : null;
        } catch (err) {
            data = null;
        }
        if (!res.ok) {
            return data || { ok: false, error: responseText.trim() || `MCP route failed (HTTP ${res.status}).` };
        }
        return data || { ok: false, error: 'MCP route returned invalid JSON.' };
    } catch (err) {
        return { ok: false, error: err?.message || 'MCP route unavailable.' };
    }
}

export async function requestEditAuth(payload = {}) {
    const url = buildCmsUrl('auth', payload.path || '');
    const method = payload.method === 'GET' ? 'GET' : 'POST';
    const bodyPayload = { credentialVersion: 2, ...payload };
    delete bodyPayload.method;
    const formBody = new URLSearchParams();
    Object.entries(bodyPayload).forEach(([key, value]) => {
        if (value !== undefined && value !== null) {
            formBody.set(key, String(value));
        }
    });
    try {
        const res = await fetch(url, {
            method,
            headers: {
                'Accept': 'application/json',
                ...withEditorAuthHeaders(),
                ...(method === 'GET' ? {} : { 'Content-Type': 'application/x-www-form-urlencoded;charset=UTF-8' }),
            },
            body: method === 'GET' ? undefined : formBody.toString(),
        });
        const responseText = await res.text();
        let data = null;
        try {
            data = responseText ? JSON.parse(responseText) : null;
        } catch (err) {
            data = null;
        }
        if (data?.authToken && data?.allowed !== false) setEditorAuthToken(data.authToken);
        if (data?.auth?.authenticated === false) clearEditorAuthToken();
        if (!res.ok) {
            return data || {
                allowed: false,
                error: responseText.trim() || `Auth endpoint failed (HTTP ${res.status}).`,
            };
        }
        return data || {
            allowed: false,
            error: responseText.trim() || 'Auth endpoint returned invalid JSON.',
        };
    } catch (err) {
        return {
            allowed: false,
            error: err?.message || 'Auth endpoint unavailable.',
        };
    }
}

export async function requestEditUpload(payload) {
    const url = buildCmsUrl('upload', payload.path || '');
    const formData = new FormData();
    formData.set('source', payload.source || 'upload');
    if (typeof payload.workId === 'string') {
        formData.set('workId', payload.workId);
    }
    if (payload.hideTargetFolder) {
        formData.set('hideTargetFolder', '1');
    }
    if (typeof payload.fileName === 'string') {
        formData.set('fileName', payload.fileName);
    }
    if (typeof payload.linkName === 'string') {
        formData.set('linkName', payload.linkName);
    }
    if (typeof payload.linkUrl === 'string') {
        formData.set('linkUrl', payload.linkUrl);
    }
    if (payload.submissionIntent === 'external-link') {
        formData.set('submissionIntent', 'external-link');
    }
    if (typeof payload.contents === 'string') {
        formData.set('contents', payload.contents);
    }
    if (typeof payload.saveTarget === 'string') {
        formData.set('saveTarget', payload.saveTarget);
    }
    if (typeof payload.activeWorkName === 'string') {
        formData.set('activeWorkName', payload.activeWorkName);
    }
    if (typeof payload.activeWorkPath === 'string') {
        formData.set('activeWorkPath', payload.activeWorkPath);
    }
    if (typeof payload.activeWorkIsFile === 'boolean') {
        formData.set('activeWorkIsFile', payload.activeWorkIsFile ? '1' : '0');
    }
    for (const file of payload.files || []) {
        formData.append('files[]', file);
    }
    try {
        const res = await fetch(url, {
            method: 'POST',
            headers: {
                'Accept': 'application/json',
                ...withEditorAuthHeaders(),
            },
            body: formData,
        });
        const responseText = await res.text();
        let data = null;
        try {
            data = responseText ? JSON.parse(responseText) : null;
        } catch (err) {
            data = null;
        }
        if (!res.ok) {
            return data || {
                allowed: false,
                error: responseText.trim() || `Upload endpoint failed (HTTP ${res.status}).`,
            };
        }
        return data || {
            allowed: false,
            error: responseText.trim() || 'Upload endpoint returned invalid JSON.',
        };
    } catch (err) {
        return {
            allowed: false,
            error: err?.message || 'Upload endpoint unavailable.',
        };
    }
}

export async function requestEditDelete(payload) {
    const url = buildCmsUrl('delete', payload.path || '');
    try {
        const res = await fetch(url, {
            method: 'POST',
            headers: {
                'Accept': 'application/json',
                'Content-Type': 'application/json',
                ...withEditorAuthHeaders(),
            },
            body: JSON.stringify(payload),
        });
        const responseText = await res.text();
        let data = null;
        try {
            data = responseText ? JSON.parse(responseText) : null;
        } catch (err) {
            data = null;
        }
        if (!res.ok) {
            return data || {
                allowed: false,
                error: responseText.trim() || `Delete endpoint failed (HTTP ${res.status}).`,
            };
        }
        return data || {
            allowed: false,
            error: responseText.trim() || 'Delete endpoint returned invalid JSON.',
        };
    } catch (err) {
        return {
            allowed: false,
            error: err?.message || 'Delete endpoint unavailable.',
        };
    }
}

export async function requestEditReset(payload) {
    const url = buildCmsUrl('reset', payload.path || '');
    try {
        const res = await fetch(url, {
            method: 'POST',
            headers: {
                'Accept': 'application/json',
                'Content-Type': 'application/json',
                ...withEditorAuthHeaders(),
            },
            body: JSON.stringify(payload),
        });
        const responseText = await res.text();
        let data = null;
        try {
            data = responseText ? JSON.parse(responseText) : null;
        } catch (err) {
            data = null;
        }
        if (!res.ok) {
            return data || {
                allowed: false,
                error: responseText.trim() || `Reset endpoint failed (HTTP ${res.status}).`,
            };
        }
        return data || {
            allowed: false,
            error: responseText.trim() || 'Reset endpoint returned invalid JSON.',
        };
    } catch (err) {
        return {
            allowed: false,
            error: err?.message || 'Reset endpoint unavailable.',
        };
    }
}

export async function requestPromptTemplate(payload) {
    const url = buildCmsUrl('prompt', payload.path || '');
    const controller = typeof AbortController !== 'undefined' ? new AbortController() : null;
    const timeout = setTimeout(() => {
        if (controller) {
            controller.abort();
        }
    }, PROMPT_REQUEST_TIMEOUT_MS);
    try {
        const res = await fetch(url, {
            redirect: 'error',
            method: 'POST',
            headers: {
                'Accept': 'application/json',
                'Content-Type': 'application/json',
                ...withEditorAuthHeaders(),
            },
            body: JSON.stringify(payload),
            signal: controller ? controller.signal : undefined,
        });
        clearTimeout(timeout);
        const responseText = await res.text();
        let data = null;
        try {
            data = responseText ? JSON.parse(responseText) : null;
        } catch (err) {
            data = null;
        }
        if (!res.ok) {
            return data || {
                error: responseText.trim() || `Prompt endpoint failed (HTTP ${res.status}).`,
            };
        }
        return data || {
            error: responseText.trim() || 'Prompt endpoint returned invalid JSON.',
        };
    } catch (err) {
        clearTimeout(timeout);
        if (err?.name === 'AbortError') {
            return { error: 'Prompt request timed out after 5 minutes.' };
        }
        return { error: 'Prompt endpoint unavailable.' };
    }
}

function parsePromptStreamEventBlock(block) {
    const lines = String(block || '').replace(/\r\n/g, '\n').split('\n');
    let eventName = 'message';
    const dataLines = [];
    for (const line of lines) {
        if (line.startsWith('event:')) {
            eventName = line.slice(6).trim() || 'message';
            continue;
        }
        if (line.startsWith('data:')) {
            dataLines.push(line.slice(5).replace(/^\s/, ''));
        }
    }

    return {
        event: eventName,
        data: dataLines.join('\n'),
    };
}

function emitPromptStreamDelta(data, onDelta) {
    if (typeof onDelta !== 'function' || !data || data === '[DONE]') {
        return;
    }
    try {
        const decoded = JSON.parse(data);
        const delta = decoded?.choices?.[0]?.delta?.content;
        if (typeof delta === 'string' && delta !== '') {
            onDelta(delta);
            return;
        }
        const content = decoded?.choices?.[0]?.message?.content;
        if (typeof content === 'string' && content !== '') {
            onDelta(content);
        }
    } catch (err) {
        if (data !== '') {
            onDelta(data);
        }
    }
}

function parsePromptStreamFallbackPayload(rawText) {
    const trimmed = String(rawText || '').trim();
    if (trimmed === '') {
        return null;
    }

    const candidates = [trimmed];
    const firstBrace = trimmed.indexOf('{');
    const lastBrace = trimmed.lastIndexOf('}');
    if (firstBrace !== -1 && lastBrace !== -1 && lastBrace > firstBrace) {
        const jsonCandidate = trimmed.slice(firstBrace, lastBrace + 1).trim();
        if (jsonCandidate !== '') {
            candidates.push(jsonCandidate);
        }
    }

    const uniqueCandidates = [];
    for (const candidate of candidates) {
        if (!uniqueCandidates.includes(candidate)) {
            uniqueCandidates.push(candidate);
        }
    }

    for (const candidate of uniqueCandidates) {
        try {
            const decoded = JSON.parse(candidate);
            if (decoded && typeof decoded === 'object') {
                return decoded;
            }
        } catch (err) {
            // Ignore parse failures and keep trying the next candidate.
        }
    }

    return null;
}

export async function requestPromptTemplateStream(payload, { onDelta } = {}) {
    const url = buildCmsUrl('prompt', payload.path || '');
    const controller = typeof AbortController !== 'undefined' ? new AbortController() : null;
    const timeout = setTimeout(() => {
        if (controller) {
            controller.abort();
        }
    }, PROMPT_REQUEST_TIMEOUT_MS);

    try {
        const res = await fetch(url, {
            redirect: 'error',
            method: 'POST',
            headers: {
                'Accept': 'text/event-stream, application/json',
                'Content-Type': 'application/json',
                ...withEditorAuthHeaders(),
            },
            body: JSON.stringify({ ...payload, stream: true }),
            signal: controller ? controller.signal : undefined,
        });
        clearTimeout(timeout);
        const contentType = (res.headers.get('content-type') || '').toLowerCase();
        const isJsonResponse = contentType.includes('application/json') || contentType.includes('application/problem+json');
        if (!res.ok) {
            const responseText = await res.text();
            let data = null;
            try {
                data = responseText ? JSON.parse(responseText) : null;
            } catch (err) {
                data = null;
            }
            return data || {
                error: responseText.trim() || `Prompt endpoint failed (HTTP ${res.status}).`,
            };
        }
        if (isJsonResponse || !res.body || typeof res.body.getReader !== 'function') {
            const responseText = await res.text();
            let data = null;
            try {
                data = responseText ? JSON.parse(responseText) : null;
            } catch (err) {
                data = null;
            }
            return data || {
                error: responseText.trim() || 'Prompt endpoint returned invalid JSON.',
            };
        }

        const reader = res.body.getReader();
        const decoder = new TextDecoder();
        let buffer = '';
        let finalPayload = null;
        let streamedText = '';
        const handleDelta = (chunk) => {
            if (typeof chunk === 'string' && chunk !== '') {
                streamedText += chunk;
            }
            if (typeof onDelta === 'function') {
                onDelta(chunk);
            }
        };

        while (true) {
            const { done, value } = await reader.read();
            if (done) {
                break;
            }
            buffer += decoder.decode(value, { stream: true }).replace(/\r\n/g, '\n');
            let splitIndex = buffer.indexOf('\n\n');
            while (splitIndex !== -1) {
                const eventBlock = buffer.slice(0, splitIndex).trim();
                buffer = buffer.slice(splitIndex + 2);
                if (eventBlock !== '') {
                    const event = parsePromptStreamEventBlock(eventBlock);
                    if (event.event === 'final') {
                        try {
                            finalPayload = JSON.parse(event.data);
                        } catch (err) {
                            finalPayload = {
                                error: event.data || 'Prompt stream returned invalid final payload.',
                            };
                        }
                    } else {
                        emitPromptStreamDelta(event.data, handleDelta);
                    }
                }
                splitIndex = buffer.indexOf('\n\n');
            }
        }

        buffer += decoder.decode().replace(/\r\n/g, '\n');
        const trailing = buffer.trim();
        if (trailing !== '') {
            const event = parsePromptStreamEventBlock(trailing);
            if (event.event === 'final') {
                try {
                    finalPayload = JSON.parse(event.data);
                } catch (err) {
                    finalPayload = {
                        error: event.data || 'Prompt stream returned invalid final payload.',
                    };
                }
            } else {
                emitPromptStreamDelta(event.data, handleDelta);
            }
        }

        if (!finalPayload) {
            const fallbackPayload = parsePromptStreamFallbackPayload(streamedText);
            if (fallbackPayload) {
                finalPayload = {
                    allowed: true,
                    ...fallbackPayload,
                };
                if (typeof finalPayload.template !== 'string' && typeof finalPayload.content === 'string') {
                    finalPayload.template = finalPayload.content;
                }
                if (typeof finalPayload.template !== 'string' && typeof finalPayload.response === 'string') {
                    finalPayload.template = finalPayload.response;
                }
            }
        }

        return finalPayload || {
            error: 'Prompt stream ended without a final response.',
        };
    } catch (err) {
        clearTimeout(timeout);
        if (err?.name === 'AbortError') {
            return { error: 'Prompt request timed out after 5 minutes.' };
        }
        return { error: err?.message || 'Prompt endpoint unavailable.' };
    }
}
