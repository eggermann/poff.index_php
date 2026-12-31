import { requestEditAuth, requestEditReset, requestEditUpload, requestMcpRoute } from '../../api/edit.js';
import { buildConverterSaveAs, resolveConverterPayloadProvider, readMediaConfigFromElements } from './media-config.js';
import { materializeWorkFields } from '../work-fields.js';
import { setStatusMessage } from '../status.js';

function showConversionPreview(output) {
    const container = document.getElementById('edit-conversion-result');
    const encoded = output?.bodyBase64;
    if (!container || typeof encoded !== 'string' || !encoded) {
        throw new Error('The converter did not return an inline preview.');
    }
    const binary = atob(encoded);
    const bytes = Uint8Array.from(binary, (character) => character.charCodeAt(0));
    const mime = String(output?.mimeType || '').toLowerCase();
    let preview;
    if (['image/png', 'image/jpeg', 'image/webp'].includes(mime)) {
        preview = document.createElement('img');
        preview.alt = String(output?.name || 'Converted image preview');
        const url = URL.createObjectURL(new Blob([bytes], { type: mime }));
        preview.onload = () => URL.revokeObjectURL(url);
        preview.onerror = () => URL.revokeObjectURL(url);
        preview.src = url;
        preview.style.maxWidth = '100%';
    } else if (mime === 'text/html') {
        preview = document.createElement('iframe');
        preview.setAttribute('sandbox', '');
        preview.title = 'Converted HTML preview';
        const policy = "default-src 'none'; img-src data: blob:; style-src 'unsafe-inline'; base-uri 'none'; form-action 'none'";
        preview.srcdoc = `<meta http-equiv="Content-Security-Policy" content="${policy}">` + new TextDecoder().decode(bytes);
    } else if (mime.startsWith('text/') || mime === 'application/json') {
        preview = document.createElement('pre');
        preview.textContent = new TextDecoder().decode(bytes);
    } else {
        throw new Error('Preview is unavailable for this output type.');
    }
    container.replaceChildren(preview);
    container.hidden = false;
}

function activeWorkTitle(config, fallbackPath = '') {
    const title = String(config?.title || config?.name || config?.folderName || '').trim();
    if (title) {
        return title;
    }
    const lastPathPart = String(fallbackPath || '').split('/').filter(Boolean).pop() || '';
    return lastPathPart || 'work';
}

function formatStoredNames(uploaded = []) {
    if (!Array.isArray(uploaded) || uploaded.length === 0) {
        return '';
    }
    const names = uploaded
        .map((entry) => String(entry?.name || '').trim())
        .filter(Boolean);
    if (names.length === 0) {
        return '';
    }
    if (names.length === 1) {
        return names[0];
    }
    if (names.length === 2) {
        return `${names[0]} and ${names[1]}`;
    }
    return `${names.slice(0, -1).join(', ')}, and ${names[names.length - 1]}`;
}

export function formatUploadOutcome(data, fallbackCount = 0, targetLabel = '') {
    const uploaded = Array.isArray(data?.uploaded) ? data.uploaded : [];
    const errors = Array.isArray(data?.errors)
        ? data.errors.map((error) => String(error || '').trim()).filter(Boolean)
        : [];
    const names = formatStoredNames(uploaded);
    const storedCount = uploaded.length || fallbackCount;
    const storedCountLabel = storedCount === 1 ? '1 file' : `${storedCount} files`;
    const successMessage = names
        ? `Uploaded ${names}${targetLabel}.`
        : `Uploaded ${storedCountLabel}${targetLabel}.`;

    if (errors.length === 0) {
        return { message: successMessage, success: true };
    }

    const storedMessage = uploaded.length > 0
        ? `${names ? `Uploaded ${names}` : `Uploaded ${uploaded.length === 1 ? '1 file' : `${uploaded.length} files`}`}${targetLabel}. `
        : '';
    const errorCount = errors.length === 1 ? '1 upload failed' : `${errors.length} uploads failed`;
    return { message: `${storedMessage}${errorCount}: ${errors[0]}`, success: false };
}

function buildRemoteExportRequest(sourceUrl) {
    const url = new URL(String(sourceUrl || '').trim());
    const nodeUrl = `${url.origin}${url.pathname || '/'}`;
    let selectedPath = url.searchParams.get('file') || url.searchParams.get('path') || '';
    if (url.searchParams.get('route') === 'export-content' && !url.searchParams.get('file')) {
        return { exportUrl: url.toString(), mountPath: selectedPath, nodeUrl };
    }
    let sourcePath = url.searchParams.get('path') || '';
    const sourceFile = url.searchParams.get('file') || '';
    if (sourceFile) {
        const parts = sourceFile.split('/').filter(Boolean);
        parts.pop();
        sourcePath = parts.join('/');
    }
    if (!selectedPath && url.hash) {
        selectedPath = decodeURIComponent(url.hash.replace(/^#\/?/, '')).replace(/^\/+/, '');
        sourcePath = selectedPath;
    }

    url.hash = '';
    url.search = '';
    url.searchParams.set('mcp', '1');
    url.searchParams.set('route', 'export-content');
    if (sourcePath) {
        url.searchParams.set('path', sourcePath);
    }
    return { exportUrl: url.toString(), mountPath: selectedPath, nodeUrl };
}

export function createPanelActions({
    getSelection,
    importDestination,
    getEditTargetPath,
    getContentTargetPath,
    getAddWorkTargetPath,
    getEditConfig,
    getFolderConfig,
    setEditConfig,
    getEditTarget,
    setEditTarget,
    getAuthState,
    updateAuthState,
    syncDrawerVisibility,
    setDrawerOpen,
    saveConfig,
    persistSelectedConverter,
    refreshCurrentEditState,
    buildLayoutPayload,
    layoutNameForPreset,
}) {
    function buildAddWorkRequestPayload(selection, extra = {}) {
        const contentTargetPath = getContentTargetPath(selection);
        const activePath = getEditTargetPath(selection);
        const targetConfig = selection?.isLayout
            ? getEditConfig()
            : selection?.previewIsFile
                ? (typeof getFolderConfig === 'function' ? getFolderConfig() : null)
                : getEditConfig();
        return {
            path: getAddWorkTargetPath(selection) || contentTargetPath,
            workId: String(targetConfig?.id || ''),
            activeWorkPath: activePath,
            activeWorkName: activeWorkTitle(getEditConfig(), activePath),
            activeWorkIsFile: selection?.previewIsFile === true,
            ...extra,
        };
    }

    function describeAddWorkTarget(selection) {
        const addWorkTargetPath = getAddWorkTargetPath(selection);
        return addWorkTargetPath ? ` in ${addWorkTargetPath}` : '';
    }

    function describeUploadDestination(data, selection) {
        const workFolderName = String(data?.workFolderName || '').trim();
        if (workFolderName) {
            const parentTarget = getAddWorkTargetPath(selection);
            return ` in ${parentTarget ? `${parentTarget}/` : ''}${workFolderName}`;
        }
        return describeAddWorkTarget(selection);
    }

    return {
        onTitleInput: (value, status) => {
            const editConfig = getEditConfig();
            if (!editConfig) {
                return;
            }
            editConfig.title = value;
            if (status?.target !== 'file') {
                setEditConfig(editConfig);
            }
        },
        onDescriptionInput: (value, status) => {
            const editConfig = getEditConfig();
            if (!editConfig) {
                return;
            }
            editConfig.description = value;
            if (status?.target !== 'file') {
                setEditConfig(editConfig);
            }
        },
        onWorkFieldsInput: (fields, status) => {
            const editConfig = getEditConfig();
            if (!editConfig) {
                return;
            }
            const currentWork = (editConfig.work && typeof editConfig.work === 'object') ? editConfig.work : {};
            editConfig.work = materializeWorkFields(currentWork, fields);
            if (status?.target !== 'file') {
                setEditConfig(editConfig);
            }
        },
        onMediaInput: (mediaState) => {
            const editConfig = getEditConfig();
            if (!editConfig || !mediaState || typeof mediaState !== 'object') {
                return;
            }
            const currentWork = (editConfig.work && typeof editConfig.work === 'object') ? editConfig.work : {};
            editConfig.work = materializeWorkFields({ ...currentWork, ...mediaState });
            setEditConfig(editConfig);
        },
        onSubmit: async ({ elements, statusEl }) => {
            const selection = getSelection();
            const editConfig = getEditConfig();
            const currentWork = (editConfig?.work && typeof editConfig.work === 'object') ? editConfig.work : {};
            const form = elements?.form || null;
            const mediaWork = readMediaConfigFromElements(elements, form, currentWork);
            const payload = {
                path: getEditTargetPath(selection),
                title: (elements.title?.value || '').trim(),
                description: (elements.description?.value || '').trim(),
            };
            if (elements.external_submissions_enabled) {
                payload.externalSubmissions = {
                    enabled: !!elements.external_submissions_enabled.checked,
                    whitelistEnabled: !!elements.external_submissions_whitelist_enabled?.checked,
                    whitelist: String(elements.external_submissions_whitelist?.value || '')
                        .split(/\r?\n|,/)
                        .map((item) => item.trim())
                        .filter(Boolean),
                    maxPending: Number(elements.external_submissions_max?.value || 5),
                };
            }
            if (mediaWork && typeof mediaWork === 'object' && Object.keys(mediaWork).length > 0) {
                payload.work = materializeWorkFields(mediaWork);
            }
            await saveConfig(payload, statusEl);
        },
        onToggleDrawer: () => {
            setDrawerOpen((open) => !open);
            syncDrawerVisibility();
        },
        onOpenLayoutPage: (buildVirtualLayoutPath) => {
            const selection = getSelection();
            const previewPath = selection.previewPath ?? selection.path ?? '';
            const layoutRootPath = selection.previewIsFile
                ? previewPath.split('/').slice(0, -1).join('/')
                : previewPath;
            const nextPath = buildVirtualLayoutPath(layoutRootPath);
            setDrawerOpen(false);
            syncDrawerVisibility();
            window.location.hash = `#/${nextPath}`;
        },
        onInspectRemotePresentation: async ({ sourceUrl }) => {
            const selection = getSelection();
            const targetPath = getEditTargetPath(selection);
            if (!targetPath || !sourceUrl) {
                throw new Error('Enter a remote file-work URL.');
            }
            const data = await requestMcpRoute('remote-work-presentation', {
                path: targetPath,
                url: sourceUrl,
                action: 'inspect',
            });
            if (!data || data.ok === false || data.error) {
                throw new Error(data?.error || 'Remote work presentation unavailable.');
            }
            return data;
        },
        onApplyRemotePresentation: async ({ offer, trustRemoteScript = false }) => {
            const selection = getSelection();
            const targetPath = getEditTargetPath(selection);
            const sourceUrl = String(offer?.remote?.url || '').trim();
            if (!targetPath || offer?.compatible !== true || !sourceUrl) {
                throw new Error('Compatible remote work presentation required.');
            }
            if (offer?.local?.path !== targetPath || typeof offer.reviewRevision !== 'string'
                || !/^[a-f0-9]{64}$/.test(offer.reviewRevision)) {
                throw new Error('Check the presentation again for the selected Work.');
            }
            const result = await requestMcpRoute('remote-work-presentation', {
                path: targetPath,
                url: sourceUrl,
                action: 'copy',
                reviewRevision: offer.reviewRevision,
                confirmReplace: offer?.localPresentation?.hasPresentation === true,
                trustRemoteScript: trustRemoteScript === true,
            });
            if (!result || result.ok === false || result.error) {
                throw new Error(result?.error || 'Copying complete work presentation failed.');
            }
            await refreshCurrentEditState(selection, { forcePreviewRefresh: true });
            return result;
        },
        onConvertWork: async ({
            statusEl,
            converter,
            convertAllOfType = false,
            visibilityMode = 'converted-only',
            hideThumbnails = true,
            mimeType = '',
        }) => {
            const selection = getSelection();
            const sourcePath = getEditTargetPath(selection);
            if (!sourcePath) {
                throw new Error('Convert target unavailable.');
            }
            if (!converter?.id) {
                setStatusMessage(statusEl, 'Choose a converter first.');
                return;
            }
            if (convertAllOfType && converter.saveMode !== 'temporary-preview-only') {
                const folderPath = sourcePath.split('/').slice(0, -1).join('/');
                const typeLabel = String(mimeType || 'matching type').trim();
                setStatusMessage(statusEl, `Converting all ${typeLabel} files...`);
                const result = await requestMcpRoute('bulk-convert', {
                    path: folderPath,
                    mimeType: typeLabel === 'matching type' ? '' : typeLabel,
                    converter: {
                        ...converter,
                        saveMode: 'replace-generated-work',
                    },
                    visibilityMode,
                    hideThumbnails,
                });
                if (!result || result.error || result.ok === false) {
                    throw new Error(result?.error || 'Bulk conversion failed.');
                }
                await persistSelectedConverter(selection, converter, statusEl);
                window.alert(
                    `OK — ${Number(result.convertedCount || 0)} converted, ${Number(result.hiddenThumbnailCount || 0)} thumbnails hidden, ${Number(result.skippedCount || 0)} skipped, ${Number(result.failedCount || 0)} failed.`
                );
                await refreshCurrentEditState(selection);
                return;
            }
            setStatusMessage(statusEl, 'Converting...');
            const currentConfig = getEditConfig() && typeof getEditConfig() === 'object' ? getEditConfig() : {};
            const sourceName = sourcePath.split('/').pop() || sourcePath;
            const sourceUrl = String(converter?.sourceUrl || currentConfig.srcUrl || '').trim();
            let normalizedSourceUrl = sourceUrl;
            if (sourceUrl) {
                try {
                    const baseHref = typeof window?.location?.href === 'string' && window.location.href
                        ? window.location.href
                        : 'http://localhost/';
                    normalizedSourceUrl = new URL(sourceUrl, baseHref).toString();
                } catch {
                    normalizedSourceUrl = sourceUrl;
                }
            }
            const payload = {
                source: {
                    name: sourceName,
                    path: sourcePath,
                    mimeType: currentConfig.mimeType || '',
                    extension: sourceName.includes('.') ? sourceName.split('.').pop() : '',
                    size: currentConfig.size || 0,
                    srcUrl: normalizedSourceUrl,
                },
                converter,
                target: {
                    folder: sourcePath.split('/').slice(0, -1).join('/'),
                    saveAs: buildConverterSaveAs(sourceName, converter.format || 'source'),
                    mode: converter.saveMode || 'new-hidden-work',
                },
            };
            // Presentation contributes draft/options, not a replacement owner.
            const selectedReference = converter.workIdentity !== undefined && converter.workIdentity !== null
                ? JSON.parse(JSON.stringify({
                    id: converter.id,
                    workIdentity: converter.workIdentity,
                    node: converter.node ?? 'local',
                    ...(Object.prototype.hasOwnProperty.call(converter, 'providerConverterId')
                        ? { providerConverterId: converter.providerConverterId } : {}),
                }))
                : null;
            const payloadProvider = resolveConverterPayloadProvider();
            if (typeof payloadProvider === 'function') {
                const extraPayload = await Promise.resolve(payloadProvider({
                    sourcePath,
                    sourceName,
                    converter: selectedReference ? JSON.parse(JSON.stringify(converter)) : { ...converter },
                    target: { ...payload.target },
                }));
                if (extraPayload && typeof extraPayload === 'object') {
                    if (extraPayload.source && typeof extraPayload.source === 'object') {
                        payload.source = { ...payload.source, ...extraPayload.source };
                    }
                    if (extraPayload.converter && typeof extraPayload.converter === 'object') {
                        payload.converter = { ...payload.converter, ...extraPayload.converter };
                    }
                    if (extraPayload.target && typeof extraPayload.target === 'object') {
                        payload.target = { ...payload.target, ...extraPayload.target };
                    }
                    if (extraPayload.editor && typeof extraPayload.editor === 'object') {
                        payload.editor = { ...extraPayload.editor };
                    }
                }
            }
            if (selectedReference) {
                payload.converter = { ...payload.converter, ...selectedReference };
                if (!Object.prototype.hasOwnProperty.call(selectedReference, 'providerConverterId')) {
                    delete payload.converter.providerConverterId;
                }
                payload.source.path = sourcePath;
                payload.target.mode = converter.saveMode || 'new-hidden-work';
            }
            const converted = await requestMcpRoute('convert', payload);
            if (!converted || converted.error || converted.ok === false) {
                throw new Error(converted?.error || 'Conversion failed.');
            }
            const saveMode = converter.saveMode || 'new-hidden-work';
            if (saveMode === 'temporary-preview-only') {
                showConversionPreview(converted.output);
                setStatusMessage(statusEl, 'Conversion preview ready.', true);
                return;
            }
            if (saveMode !== 'temporary-preview-only') {
                const saved = await requestMcpRoute('save-converted-work', {
                    sourcePath,
                    conversion: {
                        ...converted,
                        target: { ...(converted?.target && typeof converted.target === 'object' ? converted.target : {}), ...payload.target },
                    },
                });
                if (!saved || saved.error || saved.ok === false) {
                    throw new Error(saved?.error || 'Saving converted work failed.');
                }
                await persistSelectedConverter(selection, converter, statusEl);
                if (saveMode === 'replace-source-file' || saved.type === 'saved-source-file') {
                    window.alert('OK — the edited preview content was saved back into the source file.');
                    await refreshCurrentEditState(selection, { forcePreviewRefresh: true });
                    return;
                }
            }
            window.alert('OK — this file was converted into a web-readable poff work and saved in the folder.');
            await refreshCurrentEditState(selection);
        },
        onCreateConverter: async ({ statusEl, form }) => {
            const selection = getSelection();
            const sourcePath = getEditTargetPath(selection);
            const editConfig = getEditConfig();
            const currentWork = (editConfig?.work && typeof editConfig.work === 'object') ? editConfig.work : {};
            const suggestedBase = String(currentWork.type || editConfig?.kind || 'image').trim().toLowerCase().replace(/[^a-z0-9]+/g, '-').replace(/^-+|-+$/g, '') || 'converter';
            const suggestedName = suggestedBase.startsWith('convert-') ? suggestedBase : `convert-${suggestedBase}`;
            const requestedName = window.prompt('New converter folder name', suggestedName);
            if (requestedName === null) {
                return;
            }
            const name = requestedName.trim();
            if (!name) {
                setStatusMessage(statusEl, 'Converter creation cancelled.');
                return;
            }
            setStatusMessage(statusEl, 'Creating converter...');
            const created = await requestMcpRoute('create-converter', {
                path: sourcePath,
                name,
            });
            if (!created || created.ok === false || created.error) {
                throw new Error(created?.error || 'Creating converter failed.');
            }
            const definition = created.definition && typeof created.definition === 'object' ? created.definition : null;
            const nextPath = String(definition?.path || created.folder || '').trim().replace(/^\/+|\/+$/g, '');
            if (nextPath) {
                const nextHash = `#/${nextPath}`;
                if (window.location.hash === nextHash) {
                    window.dispatchEvent(new Event('hashchange'));
                } else {
                    window.location.hash = nextHash;
                }
                return;
            }
            await refreshCurrentEditState(selection);
            const refreshedForm = document.getElementById('inlineEditForm') || form;
            const refreshedSelect = refreshedForm?.elements?.converter_id instanceof HTMLSelectElement
                ? refreshedForm.elements.converter_id
                : null;
            if (definition && refreshedSelect) {
                refreshedSelect.value = String(definition.id || '');
                refreshedSelect.dispatchEvent(new Event('input', { bubbles: true }));
                refreshedSelect.dispatchEvent(new Event('change', { bubbles: true }));
            }
            setStatusMessage(
                document.getElementById('editInlineStatus') || statusEl,
                `Created converter ${definition?.label || definition?.name || name} at ${created.folder || ''}. Select it to continue.`,
                true
            );
        },
        onResetFolderWork: async ({ statusEl }) => {
            const selection = getSelection();
            const targetPath = getContentTargetPath(selection);
            if (targetPath === null || typeof targetPath === 'undefined') {
                throw new Error('Reset target unavailable.');
            }
            const targetConfig = selection?.previewIsFile && typeof getFolderConfig === 'function'
                ? getFolderConfig()
                : getEditConfig();
            const data = await requestEditReset({
                path: targetPath,
                workId: String(targetConfig?.id || ''),
                return: selection.previewPath || selection.path || '',
            });
            if (!data || data.error) {
                throw new Error(data?.error || 'Reset failed.');
            }
            setDrawerOpen(false);
            syncDrawerVisibility();
            const warnings = Array.isArray(data.warnings)
                ? data.warnings.filter((warning) => typeof warning === 'string' && warning.trim() !== '')
                : [];
            setStatusMessage(
                statusEl,
                ['Folder work reset to default.', ...warnings].join(' '),
                true
            );
            window.dispatchEvent(new CustomEvent('poff:content-updated'));
            await refreshCurrentEditState(getSelection());
        },
        onReturnToWork: () => {
            const selection = getSelection();
            const nextPath = selection.previewPath || '';
            setDrawerOpen(false);
            syncDrawerVisibility();
            if (nextPath) {
                window.location.hash = `#/${nextPath}`;
                return;
            }
            window.history.replaceState(null, '', window.location.pathname + window.location.search);
            window.dispatchEvent(new Event('hashchange'));
        },
        onSubmitLayout: async ({ payload, statusEl }) => {
            const selection = getSelection();
            const { layoutPayload } = buildLayoutPayload(payload, layoutNameForPreset);
            await saveConfig({
                path: getEditTargetPath(selection),
                layout: layoutPayload,
            }, statusEl);
        },
        onLayoutPresetChange: async ({ payload, statusEl }) => {
            const layoutPreset = (payload?.layoutPreset || 'actual').trim() === 'inherit'
                ? 'actual'
                : (payload?.layoutPreset || 'actual').trim();
            const selection = getSelection();
            await saveConfig({
                path: getEditTargetPath(selection),
                layout: {
                    name: layoutNameForPreset(layoutPreset, payload?.layoutSharedName || ''),
                    engine: 'lightncandy',
                    preset: layoutPreset,
                    ...(layoutPreset === 'shared'
                        ? {
                            source: 'shared',
                            sharedName: payload?.layoutSharedName || layoutNameForPreset(layoutPreset, payload?.layoutSharedName || ''),
                        }
                        : {}),
                },
            }, statusEl);
            window.dispatchEvent(new CustomEvent('poff:content-updated'));
            await refreshCurrentEditState(selection, { forcePreviewRefresh: true });
        },
        onUploadFiles: async ({ source, files, saveTarget, closeDialog }) => {
            const selection = getSelection();
            const data = await requestEditUpload(buildAddWorkRequestPayload(selection, {
                source,
                files,
                saveTarget,
            }));
            if (!data || data.error) {
                throw new Error(data?.error || 'Upload failed.');
            }
            if (typeof closeDialog === 'function') {
                closeDialog();
            }
            await refreshCurrentEditState(selection);
            const inlineStatus = document.getElementById('editInlineStatus');
            if (inlineStatus) {
                const targetLabel = describeUploadDestination(data, selection);
                const outcome = formatUploadOutcome(data, files.length, targetLabel);
                setStatusMessage(inlineStatus, outcome.message, outcome.success);
            }
            window.dispatchEvent(new CustomEvent('poff:content-updated'));
        },
        onCreateBlankFile: async ({ source, fileName, saveTarget, closeDialog }) => {
            const selection = getSelection();
            const data = await requestEditUpload(buildAddWorkRequestPayload(selection, {
                source,
                fileName,
                saveTarget,
                files: [],
            }));
            if (!data || data.error) {
                throw new Error(data?.error || 'Create blank file failed.');
            }
            if (typeof closeDialog === 'function') {
                closeDialog();
            }
            await refreshCurrentEditState(selection);
            const inlineStatus = document.getElementById('editInlineStatus');
            if (inlineStatus) {
                const createdName = Array.isArray(data.uploaded) && data.uploaded[0]?.name
                    ? data.uploaded[0].name
                    : fileName;
                setStatusMessage(inlineStatus, `Created ${createdName}${describeUploadDestination(data, selection)}.`, true);
            }
            window.dispatchEvent(new CustomEvent('poff:content-updated'));
        },
        onCreateFolder: async ({ source, folderName, saveTarget, closeDialog }) => {
            const selection = getSelection();
            const data = await requestEditUpload(buildAddWorkRequestPayload(selection, {
                source,
                fileName: folderName,
                saveTarget,
                files: [],
            }));
            if (!data || data.error) {
                throw new Error(data?.error || 'Create folder failed.');
            }
            if (typeof closeDialog === 'function') {
                closeDialog();
            }
            await refreshCurrentEditState(selection);
            const inlineStatus = document.getElementById('editInlineStatus');
            if (inlineStatus) {
                const createdName = Array.isArray(data.uploaded) && data.uploaded[0]?.name
                    ? data.uploaded[0].name
                    : folderName;
                setStatusMessage(inlineStatus, `Created folder ${createdName}${describeUploadDestination(data, selection)}.`, true);
            }
            window.dispatchEvent(new CustomEvent('poff:content-updated'));
        },
        onCreateLink: async ({ source, linkName, linkUrl, submissionIntent, saveTarget, closeDialog }) => {
            const selection = getSelection();
            const data = await requestEditUpload(buildAddWorkRequestPayload(selection, {
                source,
                linkName,
                fileName: linkName,
                linkUrl,
                submissionIntent,
                saveTarget,
                files: [],
            }));
            if (data?.auth) {
                updateAuthState(data.auth);
            }
            if (!data || data.error) {
                throw new Error(data?.error || 'Create link failed.');
            }
            if (typeof closeDialog === 'function') {
                closeDialog();
            }
            const inlineStatus = document.getElementById('editInlineStatus');
            if (inlineStatus) {
                const createdName = Array.isArray(data.uploaded) && data.uploaded[0]?.name
                    ? data.uploaded[0].name
                    : (linkName || linkUrl);
                const message = data.pendingApproval
                    ? `Submitted ${createdName} for approval${describeAddWorkTarget(selection)}.`
                    : `Created link ${createdName}${describeUploadDestination(data, selection)}.`;
                setStatusMessage(inlineStatus, message, true);
            }
            if (!(data.pendingApproval && !getAuthState().canEdit)) {
                await refreshCurrentEditState(selection);
                window.dispatchEvent(new CustomEvent('poff:content-updated'));
            }
        },
        onImportRemote: async ({
            sourceUrl,
            takeoverMode,
            destinationName,
            closeDialog,
        }) => {
            const selection = getSelection();
            // The last folder in the sidebar need not be this file's parent.
            if (!importDestination || selection?.path !== importDestination.selectionPath
                || typeof importDestination.path !== 'string' || typeof importDestination.workId !== 'string') {
                throw new Error('Import destination unavailable or changed. Reload the Work before importing.');
            }
            const remoteRequest = buildRemoteExportRequest(sourceUrl);
            const data = await requestMcpRoute('import-remote', {
                path: importDestination.path,
                ...(importDestination.workId ? { destinationWorkId: importDestination.workId } : {}),
                url: remoteRequest.exportUrl,
                mode: ['copy', 'mount', 'mount-node'].includes(takeoverMode) ? takeoverMode : 'follow',
                mountPath: takeoverMode === 'mount' ? remoteRequest.mountPath : '',
                destinationName,
                createPlayer: takeoverMode === 'copy',
            });
            if (!data || data.allowed === false || data.ok === false || data.error) {
                throw new Error(data?.error || 'Failed to use the remote Poff work.');
            }
            if (getSelection()?.path !== importDestination.selectionPath) {
                return;
            }
            closeDialog?.();
            const inlineStatus = document.getElementById('editInlineStatus');
            if (inlineStatus) {
                const message = takeoverMode === 'mount-node'
                    ? (data.alreadyMounted
                        ? 'This Node is already mounted in this Parentfolder.'
                        : `Mounted Node ${data.nodeId}. Opening it does not grant trust or permissions.`)
                    : takeoverMode === 'mount'
                    ? (data.alreadyMounted
                        ? 'This Work is already mounted in this Parentfolder.'
                        : `Mounted ${data.importedCount || 0} external Work. The source remains on its owning Node.`)
                    : takeoverMode === 'copy'
                    ? `Copied ${data.copiedCount || 0} files into ${data.destinationPath || data.destinationName || 'a local folder'}${data.playerCreated ? ' and created a looping player' : ''}.`
                    : `Followed ${data.importedCount || 0} external ${data.importedCount === 1 ? 'Work' : 'Works'}. Source files and layout stay remote; re-import the Folder to refresh its direct links.`;
                setStatusMessage(inlineStatus, message, true);
            }
            if (takeoverMode === 'copy' && data.destinationPath) {
                window.dispatchEvent(new CustomEvent('poff:content-updated'));
                window.location.hash = `#/${data.openPath || data.destinationPath}`;
                return;
            }
            await refreshCurrentEditState(selection);
            window.dispatchEvent(new CustomEvent('poff:content-updated'));
        },
        onChangePassword: async ({ elements, form, statusEl }) => {
            try {
                setStatusMessage(statusEl, 'Changing password...');
                const selection = getSelection();
                const data = await requestEditAuth({
                    path: getEditTargetPath(selection),
                    intent: 'change-password',
                    currentPassword: (elements.currentPassword?.value || '').trim(),
                    newPassword: (elements.newPassword?.value || '').trim(),
                    confirmPassword: (elements.confirmPassword?.value || '').trim(),
                });
                if (data?.auth) {
                    updateAuthState(data.auth);
                }
                if (!data || data.allowed === false || data.changed !== true) {
                    throw new Error(data?.error || 'Password change failed.');
                }
                if (form && typeof form.reset === 'function') {
                    form.reset();
                }
                setStatusMessage(statusEl, 'Password changed.', true);
            } catch (err) {
                setStatusMessage(statusEl, err.message || 'Password change failed.');
            }
        },
    };
}
