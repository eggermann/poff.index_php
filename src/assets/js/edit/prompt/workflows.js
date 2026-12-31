import { getLayoutState } from '../../core/utils.js';
import { requestMcpRoute, requestPromptTemplate, requestPromptTemplateStream } from '../../api/edit.js';
import { filterAllowedWork, inferWorkChangesFromPrompt, buildTemplateHistorySnapshot, serializeHistoryForRequest } from './history.js';
import { readPromptEditorDraft } from './draft.js';
import { summarizePromptError, summarizePromptRequest, summarizePromptResponse } from './summary.js';
import { debugPromptLog } from './log.js';
import { materializeWorkFields } from '../work-fields.js';
import { buildPromptLayoutPayload, separatePromptGeneratedScript } from './layout-payload.js';
import { appendStreamingChunk, beginStreaming, finishStreaming, stopStreaming } from './stream.js';
import { confirmAndApplyPromptRelationshipProposals } from './relationships.js';

export function buildPromptResetSavePayload(path, layoutPayload) {
    return {
        path,
        layout: layoutPayload,
        promptHistory: [],
    };
}

export function reviewPromptCapabilityChange(
    currentWork,
    proposedWork,
    confirmAction = (message) => window.confirm(message),
) {
    if (!proposedWork || typeof proposedWork !== 'object'
        || !Object.prototype.hasOwnProperty.call(proposedWork, 'capabilities')) {
        return { work: proposedWork, changed: false, approved: true };
    }

    const currentCapabilities = currentWork?.capabilities ?? null;
    const proposedCapabilities = proposedWork.capabilities ?? null;
    if (JSON.stringify(currentCapabilities) === JSON.stringify(proposedCapabilities)) {
        return { work: proposedWork, changed: false, approved: true };
    }

    const keepExisting = (message) => {
        const work = { ...proposedWork };
        if (Object.prototype.hasOwnProperty.call(currentWork || {}, 'capabilities')) {
            work.capabilities = currentWork.capabilities;
        } else {
            delete work.capabilities;
        }
        return { work, changed: true, approved: false, ...(message ? { message } : {}) };
    };
    if (!proposedCapabilities || typeof proposedCapabilities !== 'object' || Array.isArray(proposedCapabilities)) {
        return keepExisting('Invalid capability proposal skipped');
    }
    // Host activation and moderation are separate owner/curator operations.
    // Do not partially apply a mixed proposal or display the Host activation data.
    if (Object.prototype.hasOwnProperty.call(proposedCapabilities, 'host')) {
        return keepExisting('Capability proposal skipped. Manage Host settings in the Folder editor');
    }
    const detail = JSON.stringify(proposedCapabilities, null, 2);
    if (detail.length > 2000) {
        return keepExisting('Capability proposal too long for full review. Use the Work editor');
    }
    if (typeof confirmAction !== 'function'
        || confirmAction(`Replace the editable capabilities of this Work with the following settings? Host settings stay unchanged.\n\n${detail}`) !== true) {
        return keepExisting();
    }
    return { work: proposedWork, changed: true, approved: true };
}

export function createPromptWindowWorkflows({
    root,
    statusEl,
    drawerForm,
    getConfig,
    saveConfig,
    promptInputEl,
    providerEl,
    modelEl,
    endpointEl,
    apiKeyEl,
    systemPromptEl,
    streamToggleEl,
    currentSelection,
    currentSelectionName,
    insertPromptText,
    setPromptStatus,
    setHistory,
    writeHistoryForSelection,
    readHistoryForSelection,
    renderHistory,
    renderContext,
    renderSummary,
    setGeneratingState,
    clearAttachment,
    attachImageFile,
    getCurrentTemplateText,
    getLayoutPreset,
    forceLayoutPromptToCustom,
    updatePromptEditorFields,
    syncWorkFieldEditors,
    focusPromptTemplateField,
    focusPromptScriptField,
    reloadViewer,
    state,
    stream,
}) {
    const dropPendingAssistantHistory = (pendingAssistantIndex) => {
        if (pendingAssistantIndex === null || pendingAssistantIndex < 0 || pendingAssistantIndex >= state.promptHistory.length) {
            return state.promptHistory;
        }
        const nextHistory = state.promptHistory.slice();
        nextHistory.splice(pendingAssistantIndex, 1);
        return nextHistory;
    };

    const onClearChat = async () => {
        if (state.isSending) return;
        const selection = currentSelection(null);
        const path = state.activePath;
        const workId = String(getConfig()?.id || '');
        state.isSending = true;
        setGeneratingState(true, 'Clearing chat...');
        try {
            await saveConfig({ path, workId, promptHistory: [] }, statusEl);
            writeHistoryForSelection([], selection, workId);
            if (state.activePath !== path) return;
            setHistory([]);
            renderHistory();
            setPromptStatus('Chat cleared.', true);
        } catch (err) {
            setPromptStatus(err?.message || 'Could not clear chat.');
        } finally {
            state.isSending = false;
            setGeneratingState(false);
        }
    };

    const onResetTemplate = async () => {
        if (state.isSending) {
            return;
        }

        const selection = currentSelection({ path: state.activePath, isLayout: false, previewPath: state.activePath, layoutIsFile: false });
        const isLayoutTarget = !!selection?.isLayout;
        const resetLabel = isLayoutTarget ? 'current layout wrapper template' : 'current wrapped partial template';
        if (!window.confirm(`Reset the ${resetLabel} to the inherited/default version?`)) {
            return;
        }

        try {
            state.isSending = true;
            setGeneratingState(true, 'Resetting template...');
            setPromptStatus('Resetting template...');

            const currentConfig = getConfig ? (getConfig() || {}) : {};
            const layoutState = getLayoutState(currentConfig || {});
            const layoutPayload = {
                name: currentConfig?.work?.layout?.name || 'poff-layout',
                engine: currentConfig?.work?.layout?.engine || 'lightncandy',
            };

            if (isLayoutTarget) {
                const preset = (getLayoutPreset() || layoutState.preset || 'actual').trim();
                const layoutPathName = (selection.previewPath || '').split('/').pop() || 'item';
                const localLayoutDirectory = selection.layoutIsFile
                    ? `.works/${layoutPathName}.layout`
                    : '.layout';
                const resolvedLayoutDirectory = typeof layoutState.directory === 'string'
                    ? layoutState.directory.trim()
                    : '';
                const canEditResolvedFilesystemTarget = layoutState.storage === 'filesystem' && resolvedLayoutDirectory !== '';
                const shouldPersistToLocalWrapper = preset === 'custom'
                    || !canEditResolvedFilesystemTarget
                    || resolvedLayoutDirectory === localLayoutDirectory;

                layoutPayload.preset = preset;
                layoutPayload.name = preset === 'none'
                    ? 'none'
                    : preset === 'custom'
                        ? 'custom-layout'
                        : (canEditResolvedFilesystemTarget ? 'filesystem-layout' : 'poff-layout');

                if (shouldPersistToLocalWrapper) {
                    layoutPayload.template = '';
                } else if (canEditResolvedFilesystemTarget) {
                    layoutPayload.originalTarget = resolvedLayoutDirectory;
                    layoutPayload.originalTemplate = '';
                } else {
                    layoutPayload.template = '';
                }
                updatePromptEditorFields({
                    templateText: '',
                    nextTitle: null,
                    nextDescription: null,
                    nextWork: null,
                    isLayoutTarget: true,
                });
            } else {
                layoutPayload.sectionTemplate = '';
                updatePromptEditorFields({
                    templateText: '',
                    nextTitle: null,
                    nextDescription: null,
                    nextWork: null,
                    isLayoutTarget: false,
                });
            }

            setHistory([]);
            writeHistoryForSelection(state.promptHistory, selection);
            await saveConfig(buildPromptResetSavePayload(state.activePath, layoutPayload), statusEl);
            renderHistory();
            renderContext();
            renderSummary(`Reset ${isLayoutTarget ? 'layout wrapper' : 'wrapped partial'} to inherited/default template.`);
            reloadViewer();
            setPromptStatus(`${isLayoutTarget ? 'Layout wrapper' : 'Wrapped partial'} reset to inherited/default template.`, true);
        } catch (err) {
            setPromptStatus(err?.message || 'Template reset failed.');
            renderSummary('Template reset failed.');
        } finally {
            setGeneratingState(false);
            state.isSending = false;
        }
    };

    const onSendPrompt = async () => {
        if (state.isSending || (!promptInputEl.value.trim() && !state.imageAttachment)) {
            return;
        }
        const targetPath = state.activePath;
        const selection = currentSelection({ path: targetPath, previewPath: targetPath, previewIsFile: false, isLayout: false });
        const targetConfig = getConfig ? (getConfig() || {}) : {};
        const targetWorkId = String(targetConfig.id || '');
        const targetUpdatedAt = String(targetConfig.updatedAt || '');
        const targetSelectionKey = JSON.stringify([
            selection?.path ?? null,
            selection?.previewPath ?? null,
            selection?.isLayout ?? null,
            selection?.previewIsFile ?? null,
            selection?.layoutIsFile ?? null,
        ]);
        const promptTargetIsCurrent = (afterSave = false) => {
            const currentSelectionState = currentSelection(null);
            const currentConfig = getConfig ? (getConfig() || {}) : {};
            const currentSelectionKey = JSON.stringify([
                currentSelectionState?.path ?? null,
                currentSelectionState?.previewPath ?? null,
                currentSelectionState?.isLayout ?? null,
                currentSelectionState?.previewIsFile ?? null,
                currentSelectionState?.layoutIsFile ?? null,
            ]);
            return state.activePath === targetPath
                && currentSelectionKey === targetSelectionKey
                && String(currentConfig.id || '') === targetWorkId
                && (afterSave || String(currentConfig.updatedAt || '') === targetUpdatedAt);
        };
        state.isSending = true;
        setGeneratingState(true, 'Generating answer...');
        stopStreaming(stream);
        let pendingAssistantIndex = null;
        let settled = false;
        let requestSummary = null;
        const fallbackTimer = window.setTimeout(() => {
            if (settled) {
                return;
            }
            stopStreaming(stream);
            setGeneratingState(false);
            if (!promptTargetIsCurrent()) {
                settled = true;
                setPromptStatus('Prompt timed out after the selected Work changed. Nothing was saved.');
                state.isSending = false;
                return;
            }
            const errMsg = 'Prompt timed out after 5 minutes.';
            setHistory(dropPendingAssistantHistory(pendingAssistantIndex));
            renderHistory({ forceScroll: true });
            setPromptStatus(errMsg);
            state.isSending = false;
        }, 305000);
        try {
            const userPrompt = promptInputEl.value.trim();
            const providerValue = providerEl ? providerEl.value : 'local';
            const apiKeyValue = apiKeyEl ? apiKeyEl.value.trim() : '';
            const modelValue = modelEl ? modelEl.value.trim() : '';
            if ((providerValue === 'openai' || providerValue === 'gemini') && apiKeyValue === '') {
                setGeneratingState(false);
                setPromptStatus(providerValue === 'openai'
                    ? 'Add an OpenAI API key to send prompts.'
                    : 'Add a Gemini API key to send prompts.');
                state.isSending = false;
                return;
            }
            if (providerValue === 'local' && modelValue === '') {
                setGeneratingState(false);
                setPromptStatus('Select a local model before sending prompts.');
                state.isSending = false;
                return;
            }
            setHistory([...state.promptHistory, { role: 'user', content: userPrompt }].slice(-12));
            setHistory([...state.promptHistory, { role: 'assistant', content: 'Generating answer...' }].slice(-12));
            pendingAssistantIndex = state.promptHistory.length - 1;
            writeHistoryForSelection(state.promptHistory, selection);
            renderHistory({ forceScroll: true });
            renderContext();
            promptInputEl.value = '';
            setPromptStatus('Generating answer...');
            renderSummary('Generating answer...');
            const historyForRequest = serializeHistoryForRequest(state.promptHistory.slice(0, -1), {
                initialTemplateText: getCurrentTemplateText(),
            });
            const systemPromptValue = (systemPromptEl?.value || '').trim();
            const payload = {
                path: targetPath,
                provider: providerValue,
                model: modelValue,
                endpoint: providerValue === 'local' && endpointEl ? endpointEl.value.trim() : '',
                apiKey: providerValue === 'local' ? '' : apiKeyValue,
                prompt: userPrompt,
                history: historyForRequest,
                systemPrompt: systemPromptValue,
            };
            const editorDraft = readPromptEditorDraft(selection);
            if (editorDraft) {
                payload.draft = editorDraft;
            }
            if (selection?.isLayout) {
                const layoutPreset = getLayoutPreset();
                if (layoutPreset) {
                    payload.layoutPreset = layoutPreset;
                }
            }
            if (state.imageAttachment) {
                payload.image = { ...state.imageAttachment };
            }
            requestSummary = summarizePromptRequest(payload);
            debugPromptLog('request', requestSummary);
            const useStreaming = !!(streamToggleEl && streamToggleEl.checked);
            if (useStreaming) {
                beginStreaming({
                    stream,
                    targetIndex: pendingAssistantIndex,
                    history: state.promptHistory,
                    renderHistory: () => renderHistory({ forceScroll: true }),
                });
            }
            const response = useStreaming
                ? await requestPromptTemplateStream(payload, {
                    onDelta: (chunk) => appendStreamingChunk({
                        stream,
                        chunk,
                        history: state.promptHistory,
                        renderHistory: () => renderHistory({ forceScroll: true }),
                    }),
                })
                : await requestPromptTemplate(payload);
            settled = true;
            if (!promptTargetIsCurrent()) {
                stopStreaming(stream);
                setGeneratingState(false);
                const message = 'Prompt result discarded because the selected Work changed. Nothing was saved.';
                setPromptStatus(message);
                renderSummary(message);
                return;
            }
            debugPromptLog('response', summarizePromptResponse(response, requestSummary));
            const templateText = (response && typeof response.template === 'string') ? response.template.trim() : '';
            const nextTitle = typeof response.title === 'string' ? response.title.trim() : null;
            const nextDescription = typeof response.description === 'string' ? response.description.trim() : null;
            const nextCss = typeof response.css === 'string' ? response.css : null;
            const nextJs = typeof response.js === 'string' ? response.js : null;
            const isLayoutTarget = !!selection.isLayout;
            const promptScript = separatePromptGeneratedScript(isLayoutTarget, nextJs);
            const currentConfig = targetConfig;
            const layoutSectionKey = isLayoutTarget
                ? ((selection?.previewIsFile || selection?.layoutIsFile) ? 'work.hbs' : 'works.hbs')
                : '';
            const rawResponseWork = (response && response.work && typeof response.work === 'object')
                ? response.work
                : null;
            const responseSectionTemplate = isLayoutTarget && rawResponseWork && typeof rawResponseWork[layoutSectionKey] === 'string'
                ? rawResponseWork[layoutSectionKey]
                : null;
            const responseWorkTemplate = isLayoutTarget && rawResponseWork && typeof rawResponseWork['work.hbs'] === 'string'
                ? rawResponseWork['work.hbs']
                : null;
            const responseWorksTemplate = isLayoutTarget && rawResponseWork && typeof rawResponseWork['works.hbs'] === 'string'
                ? rawResponseWork['works.hbs']
                : null;
            const inferredWork = inferWorkChangesFromPrompt(userPrompt, currentConfig);
            const mergedWork = {
                ...(inferredWork || {}),
                ...(rawResponseWork || {}),
            };
            let nextWork = filterAllowedWork(mergedWork, currentConfig);
            if (response.error || !templateText) {
                stopStreaming(stream);
                setGeneratingState(false);
                const errMsg = response.error || 'Prompt returned no content.';
                setHistory(dropPendingAssistantHistory(pendingAssistantIndex));
                writeHistoryForSelection(state.promptHistory, selection);
                renderHistory({ forceScroll: true });
                setPromptStatus(errMsg);
                renderSummary(errMsg);
                return;
            }
            const capabilityReview = reviewPromptCapabilityChange(currentConfig.work || {}, nextWork);
            nextWork = capabilityReview.work;
            const nextLayoutValue = nextWork && Object.prototype.hasOwnProperty.call(nextWork, 'layout')
                ? nextWork.layout
                : null;
            const persistedWork = nextWork && typeof nextWork === 'object'
                ? { ...materializeWorkFields(nextWork) }
                : null;
            if (persistedWork) {
                delete persistedWork.layout;
                // An omitted key preserves the latest saved capabilities, even
                // when another editor has changed them since the prompt began.
                if (!capabilityReview.changed || !capabilityReview.approved) {
                    delete persistedWork.capabilities;
                }
            }
            const templateSnapshot = buildTemplateHistorySnapshot({
                templateText,
                nextCss,
                nextJs,
                nextTitle,
                nextDescription,
                nextWork: persistedWork || nextWork,
                isLayoutTarget,
            });
            if (pendingAssistantIndex !== null && state.promptHistory[pendingAssistantIndex]) {
                state.promptHistory[pendingAssistantIndex].content = templateText;
                state.promptHistory[pendingAssistantIndex].templateSnapshot = templateSnapshot;
                setHistory(state.promptHistory);
            } else {
                setHistory([...state.promptHistory, {
                    role: 'assistant',
                    content: templateText,
                    templateSnapshot,
                }].slice(-12));
                pendingAssistantIndex = state.promptHistory.length - 1;
            }
            if (useStreaming) {
                finishStreaming({
                    stream,
                    history: state.promptHistory,
                    fullText: templateText,
                    renderHistory: () => renderHistory({ forceScroll: true }),
                });
            }
            writeHistoryForSelection(state.promptHistory, selection);
            renderHistory({ forceScroll: true });
            renderContext();
            if (response.systemPrompt && systemPromptEl && !systemPromptEl.value.trim()) {
                systemPromptEl.value = response.systemPrompt;
            }
            const effectiveLayoutPreset = isLayoutTarget
                ? forceLayoutPromptToCustom()
                : getLayoutPreset();
            updatePromptEditorFields({
                templateText,
                nextTitle,
                nextDescription,
                nextWork,
                isLayoutTarget,
                nextCss,
                nextJs: promptScript.editorScript,
            });
            syncWorkFieldEditors(nextWork);
            focusPromptTemplateField(isLayoutTarget);
            if (drawerForm) {
                const templateField = drawerForm.querySelector('#edit-content-template');
                if (!isLayoutTarget && templateField) {
                    templateField.value = templateText;
                }
                const layoutNameField = drawerForm.querySelector('#edit-work-layout');
                if (layoutNameField && !layoutNameField.value.trim()) {
                    layoutNameField.value = 'poff-layout';
                }
                if (nextWork && (typeof nextWork.template === 'string' || typeof nextWork.type === 'string')) {
                    const workTypeField = drawerForm.querySelector('#edit-work-type');
                    if (workTypeField) {
                        workTypeField.value = nextWork.template || nextWork.type;
                    }
                }
            }
            const { layoutPayload } = buildPromptLayoutPayload({
                selection,
                currentConfig,
                drawerForm,
                templateText,
                responseSectionTemplate,
                responseWorkTemplate,
                responseWorksTemplate,
                nextCss,
                nextJs: promptScript.saveScript,
                nextLayoutValue,
                responseModel: response.model || '',
                layoutPreset: effectiveLayoutPreset,
            });
            const savePayload = {
                path: targetPath,
                workId: targetWorkId,
                layout: layoutPayload,
            };
            if (nextTitle !== null) {
                savePayload.title = nextTitle;
            }
            if (nextDescription !== null) {
                savePayload.description = nextDescription;
            }
            if (persistedWork && Object.keys(persistedWork).length) {
                savePayload.work = persistedWork;
            }
            if (Array.isArray(response?.treeVisible)) {
                savePayload.treeVisible = response.treeVisible;
            }
            savePayload.promptHistory = state.promptHistory.slice(-12);
            const saved = await saveConfig(savePayload, statusEl, { previewOnly: promptScript.requiresReview });
            if (!promptTargetIsCurrent(true)) {
                return;
            }
            renderContext();
            const relationshipResult = await confirmAndApplyPromptRelationshipProposals(
                response?.relationships,
                { ...selection, destinationWorkId: saved?.id || targetWorkId },
                requestMcpRoute
            );
            if (!promptTargetIsCurrent(true)) {
                return;
            }
            const providerLabel = response.provider || payload.provider;
            const modelLabel = response.model || payload.model || '';
            const relationshipNotice = relationshipResult.message ? ` · ${relationshipResult.message}` : '';
            const capabilityNotice = capabilityReview.changed
                ? capabilityReview.message || (capabilityReview.approved
                    ? 'capability configuration approved'
                    : 'existing capability configuration kept')
                : '';
            setPromptStatus(
                `${isLayoutTarget ? 'Layout' : 'Template'} updated via ${providerLabel}${modelLabel ? ` · ${modelLabel}` : ''}${capabilityNotice ? ' · ' + capabilityNotice : ''}${relationshipNotice}`,
                !['failed', 'partial', 'skipped'].includes(relationshipResult.status)
            );
            const extra = [];
            if (nextTitle !== null) extra.push('title');
            if (nextDescription !== null) extra.push('description');
            if (persistedWork && Object.keys(persistedWork).length) extra.push(`work: ${Object.keys(persistedWork).join(', ')}`);
            if (nextLayoutValue) extra.push('layout');
            if (isLayoutTarget && nextCss !== null) extra.push('css');
            if (promptScript.requiresReview) extra.push('JavaScript pending review');
            if (capabilityNotice) extra.push(capabilityNotice);
            if (relationshipResult.message) extra.push(relationshipResult.message);
            const summaryText = `Saved ${templateText.length} ${isLayoutTarget ? 'layout ' : ''}HBS chars via ${providerLabel}${modelLabel ? ` · ${modelLabel}` : ''}${extra.length ? ` · updated ${extra.join('; ')}` : ''}`;
            renderSummary(summaryText);
            clearAttachment();
            if (promptScript.requiresReview) {
                focusPromptScriptField();
                setPromptStatus('Template saved. Review the JavaScript draft before choosing Save layout and JavaScript.', true);
            } else {
                reloadViewer();
            }
        } catch (err) {
            settled = true;
            stopStreaming(stream);
            setGeneratingState(false);
            if (!promptTargetIsCurrent()) {
                return;
            }
            debugPromptLog('error', summarizePromptError(err, requestSummary || (state.activePath ? { path: state.activePath } : null)));
            setPromptStatus('Prompt failed.');
            const errMsg = 'Prompt failed.';
            setHistory(dropPendingAssistantHistory(pendingAssistantIndex));
            writeHistoryForSelection(state.promptHistory, selection);
            renderHistory({ forceScroll: true });
            renderSummary(errMsg);
        } finally {
            window.clearTimeout(fallbackTimer);
            setGeneratingState(false);
            state.isSending = false;
            promptInputEl.focus();
        }
    };

    return {
        onClearChat,
        onResetTemplate,
        onSendPrompt,
        onAttachImage: attachImageFile,
        onInsertName: async () => {
            const name = currentSelectionName();
            if (!name) {
                setPromptStatus('No file name selected.');
                return;
            }
            await insertPromptText(name);
        },
        onRemoveImage: () => {
            clearAttachment();
            setPromptStatus('Image removed.');
        },
        onTemplateInput: () => {
            if (typeof renderContext === 'function') {
                renderContext();
            }
        },
        onLayoutPresetChange: renderContext,
        restoreHistorySnapshot: async (snapshot) => {
            if (!snapshot || typeof snapshot !== 'object') {
                return false;
            }
            const selection = currentSelection(null);
            if (state.isSending || !selection || selection.path !== state.activePath) return false;
            const isLayoutTarget = !!selection.isLayout;
            if (snapshot.targetType !== (isLayoutTarget ? 'layout' : 'partial')) {
                setPromptStatus('Open the matching editor to restore this stage.');
                return false;
            }
            const fields = isLayoutTarget ? ['template', 'css', 'js'] : ['template'];
            for (const field of fields) {
                const length = snapshot[field + 'Length'];
                // Form-encoded history has string lengths. Older entries can
                // contain shortened previews instead of the original code.
                if (length != null && Number(length) !== (snapshot[field] ?? '').length) {
                    setPromptStatus('This stage contains only a preview. Nothing was restored.');
                    return false;
                }
            }
            const templateText = typeof snapshot.template === 'string' ? snapshot.template : '';
            if (!templateText) {
                return false;
            }
            const restoredWork = snapshot.workSnapshot && typeof snapshot.workSnapshot === 'object'
                ? snapshot.workSnapshot
                : {};
            const promptScript = separatePromptGeneratedScript(isLayoutTarget, typeof snapshot.js === 'string' ? snapshot.js : null);

            const layoutPreset = isLayoutTarget ? forceLayoutPromptToCustom() : getLayoutPreset();
            updatePromptEditorFields({
                templateText,
                nextTitle: typeof snapshot.title === 'string' ? snapshot.title : null,
                nextDescription: typeof snapshot.description === 'string' ? snapshot.description : null,
                nextWork: restoredWork,
                isLayoutTarget,
                nextCss: typeof snapshot.css === 'string' ? snapshot.css : null,
                nextJs: promptScript.editorScript,
            });
            renderContext();
            const currentConfig = getConfig ? (getConfig() || {}) : {};
            const { layoutPayload } = buildPromptLayoutPayload({
                selection,
                currentConfig,
                drawerForm,
                templateText,
                nextCss: typeof snapshot.css === 'string' ? snapshot.css : null,
                nextJs: promptScript.saveScript,
                layoutPreset,
            });
            const savePayload = {
                path: state.activePath,
                layout: layoutPayload,
            };
            if (typeof snapshot.title === 'string' && snapshot.title.trim() !== '') {
                savePayload.title = snapshot.title.trim();
            }
            if (typeof snapshot.description === 'string' && snapshot.description.trim() !== '') {
                savePayload.description = snapshot.description.trim();
            }
            try {
                await saveConfig(savePayload, statusEl, { previewOnly: promptScript.requiresReview });
            } catch (error) {
                setPromptStatus(error?.message || 'Could not restore this stage.');
                return false;
            }
            if (state.activePath !== savePayload.path || currentSelection(null)?.path !== savePayload.path) return false;
            renderSummary(`Restored ${isLayoutTarget ? 'layout' : 'template'} from assistant stage.`);
            if (promptScript.requiresReview) {
                focusPromptScriptField();
                setPromptStatus('Template restored. Review the JavaScript draft before choosing Save layout and JavaScript.', true);
            } else {
                reloadViewer();
                focusPromptTemplateField(isLayoutTarget);
                setPromptStatus('Restored template from assistant stage.', true);
            }
            return true;
        },
    };
}
