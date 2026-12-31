import { uploadValidationError } from './shared.js';
import { setStatusMessage } from '../status.js';
import { registerEscapeClose } from '../../core/escape-stack.js';

function escapeUploadHtml(value) {
    return String(value ?? '')
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;')
        .replace(/'/g, '&#39;');
}

export function renderUploadSectionHtml({ isFileTarget, isEmptyFolder, externalOnly = false, showLauncher = true, activeWorkName = '' }) {
    const allowFileTarget = !externalOnly && isFileTarget;
    if (isFileTarget && !allowFileTarget) {
        return '';
    }
    const launcherCopy = externalOnly
        ? 'Submit a Poff link from another system. It stays hidden until an editor confirms it.'
        : allowFileTarget
            ? 'Add related work into the containing folder. Upload a file, create a blank file, create a folder, or add a link.'
        : (isEmptyFolder
            ? 'This folder is empty. Upload a file, create a blank file, create a folder, or add a link to start.'
            : 'Upload files, create a blank file, create a folder, or add a link in this folder.');
    const sourceFieldHtml = externalOnly
        ? '<input type="hidden" name="upload_source" value="url">'
        : `
                    <div>
                        <label class="edit-label" for="edit-upload-source">Source</label>
                        <select class="form-select" id="edit-upload-source" name="upload_source">
                            <option value="upload" selected>Upload</option>
                            <option value="blank">Blank file</option>
                            <option value="folder">Folder</option>
                            <option value="poff">External Poff work</option>
                            <option value="url">Web link</option>
                        </select>
                    </div>
        `;
    const activeWorkLabel = String(activeWorkName || '').trim();
    const titleText = externalOnly
        ? 'Submit external link'
        : (activeWorkLabel ? `Add work: ${activeWorkLabel}` : 'Add work');
    const saveTargetHtml = externalOnly
        ? ''
        : `
                    <div id="editUploadSaveTargetWrap">
                        <label class="edit-label" for="edit-upload-save-target">Save in</label>
                        <select class="form-select" id="edit-upload-save-target" name="upload_save_target">
                            <option value="current" selected>This folder</option>
                            <option value="work-folder">Folder with active work title</option>
                        </select>
                    </div>
        `;
    const launcherHtml = showLauncher
        ? `
        <div class="edit-upload-launch ${isEmptyFolder ? 'edit-upload-launch-empty' : ''}">
            <div class="edit-layout-copy">
                <div class="edit-layout-title">Add work</div>
                <div class="small-note">${launcherCopy}</div>
            </div>
            <button class="btn btn-secondary" type="button" id="editOpenUploadDialog">${externalOnly ? 'Submit link' : 'Add work'}</button>
        </div>
        `
        : `<button class="btn btn-secondary" type="button" id="editOpenUploadDialog" hidden>${externalOnly ? 'Submit link' : 'Add work'}</button>`;
    return `
        ${launcherHtml}
        <dialog class="edit-upload-dialog" id="editUploadDialog">
            <form method="dialog" class="edit-upload-dialog-form">
                <div class="drawer-header">
                    <h4 class="drawer-title">${escapeUploadHtml(titleText)}</h4>
                    <button type="button" class="drawer-close" id="editUploadClose">&times;</button>
                </div>
                <div class="edit-grid">
                    ${sourceFieldHtml}
                    ${saveTargetHtml}
                    <div id="editUploadFilesWrap">
                        <label class="edit-label" for="edit-upload-files">Files</label>
                        <div class="edit-upload-file-picker">
                            <label class="btn btn-secondary edit-upload-file-trigger" id="editUploadChooseFiles" for="edit-upload-files" role="button" tabindex="0">Choose files</label>
                            <input class="edit-upload-file-input" id="edit-upload-files" type="file" name="files" multiple>
                            <span class="edit-upload-file-picker-name" id="editUploadFilePickerName">No files selected.</span>
                        </div>
                    </div>
                    <div id="editBlankFileWrap" hidden>
                        <label class="edit-label" for="edit-blank-file-name">Blank file name</label>
                        <input class="form-input" id="edit-blank-file-name" type="text" name="blank_file_name" placeholder="notes.txt">
                    </div>
                    <div id="editLinkWrap" hidden>
                        <label class="edit-label" for="edit-link-url">Link URL</label>
                        <input class="form-input" id="edit-link-url" type="url" name="link_url" placeholder="https://other.example/?view=1&path=folder">
                    </div>
                    <div class="edit-poff-takeover" id="editPoffTakeoverWrap" hidden>
                        <div class="small-note" id="editPoffDestinationFolder"></div>
                        <div class="edit-poff-social-note">
                            <strong>Add work from another Pageoff page</strong>
                            <span>Paste its public work or collection URL. It appears here as an <b>External work</b>, while source creator keeps files and layout. Use HTTPS when available: HTTP exports can be changed in transit. Imported Node IDs and Work details are unverified; HTTPS reconnect checks the Node ID only, not who owns the Work.</span>
                        </div>
                        <div>
                            <label class="edit-label" for="edit-poff-url">Remote Poff work URL</label>
                            <div class="edit-poff-url-row">
                                <input class="form-input" id="edit-poff-url" type="url" name="poff_url" placeholder="https://pageoff.de/?path=collection">
                                <span class="edit-poff-node" id="editPoffNode"><i></i>Poff node</span>
                            </div>
                        </div>
                        <fieldset class="edit-poff-modes">
                            <legend class="edit-label">Use mode</legend>
                            <div class="edit-poff-primary-modes">
                                <label class="edit-poff-mode">
                                    <input type="radio" name="poff_takeover_mode" value="follow" checked>
                                    <span><strong>Follow external works</strong><small>Add the Folder’s direct Work links here. The source keeps its files and layout; re-import to refresh the list.</small></span>
                                    <em>Recommended</em>
                                </label>
                                <label class="edit-poff-mode">
                                    <input type="radio" name="poff_takeover_mode" value="mount">
                                    <span><strong>Mount this Work</strong><small>Add one stable Work reference here. Folder children are not mounted; the source keeps its files and layout.</small></span>
                                </label>
                                <label class="edit-poff-mode">
                                    <input type="radio" name="poff_takeover_mode" value="mount-node">
                                    <span><strong>Mount this Node</strong><small>Add a link to the source Node. This does not connect, trust, or grant access to it.</small></span>
                                </label>
                                <label class="edit-poff-mode">
                                    <input type="radio" name="poff_takeover_mode" value="copy">
                                    <span><strong>Local copy · fork</strong><small>Copy files here for independent editing. Later source changes do not sync.</small></span>
                                </label>
                            </div>
                        </fieldset>
                        <div class="edit-poff-copy-options" id="editPoffCopyOptions" hidden>
                            <div>
                                <label class="edit-label" for="edit-poff-destination">Folder name <span class="edit-label-optional">optional</span></label>
                                <input class="form-input" id="edit-poff-destination" type="text" name="poff_destination" placeholder="Use remote work title">
                            </div>
                            <div class="edit-poff-copy-note">After copy: open folder → convert unsupported files only when needed.</div>
                        </div>
                    </div>
                </div>
                <div class="small-note" id="editUploadSummary">${externalOnly ? 'Use a Poff viewer URL from another system. Max 5 pending links per folder.' : 'No files selected.'}</div>
                <div class="edit-inline-actions">
                    <button class="btn" type="button" id="editUploadSubmit">${externalOnly ? 'Submit for review' : 'Add'}</button>
                    <button class="btn btn-secondary" type="button" id="editUploadCancel">Cancel</button>
                </div>
            </form>
        </dialog>
    `;
}

export function bindUploadDialog({
    editPanel,
    statusEl,
    uploadLimits,
    importDestination,
    externalOnly = false,
    onUploadFiles,
    onCreateBlankFile,
    onCreateFolder,
    onCreateLink,
    onImportRemote,
}) {
    const uploadDialog = editPanel.querySelector('#editUploadDialog');
    const openUploadDialogButton = editPanel.querySelector('#editOpenUploadDialog');
    const uploadCloseButton = editPanel.querySelector('#editUploadClose');
    const uploadCancelButton = editPanel.querySelector('#editUploadCancel');
    const uploadSubmitButton = editPanel.querySelector('#editUploadSubmit');
    const uploadSourceEl = editPanel.querySelector('#edit-upload-source');
    const uploadSaveTargetEl = editPanel.querySelector('#edit-upload-save-target');
    const uploadSaveTargetWrapEl = editPanel.querySelector('#editUploadSaveTargetWrap');
    const uploadChooseFilesButtonEl = editPanel.querySelector('#editUploadChooseFiles');
    const uploadFilesEl = editPanel.querySelector('#edit-upload-files');
    const uploadFilePickerNameEl = editPanel.querySelector('#editUploadFilePickerName');
    const uploadSummaryEl = editPanel.querySelector('#editUploadSummary');
    const folderLabel = editPanel.querySelector('#editPoffDestinationFolder');
    if (folderLabel) {
        folderLabel.textContent = importDestination
            ? `Destination folder · /${importDestination.path}`
            : 'Destination unavailable. Reload the Work before importing.';
    }
    const uploadFilesWrapEl = editPanel.querySelector('#editUploadFilesWrap');
    const blankFileWrapEl = editPanel.querySelector('#editBlankFileWrap');
    const blankFileNameEl = editPanel.querySelector('#edit-blank-file-name');
    const linkWrapEl = editPanel.querySelector('#editLinkWrap');
    const linkUrlEl = editPanel.querySelector('#edit-link-url');
    const poffTakeoverWrapEl = editPanel.querySelector('#editPoffTakeoverWrap');
    const poffUrlEl = editPanel.querySelector('#edit-poff-url');
    const poffNodeEl = editPanel.querySelector('#editPoffNode');
    const poffModeEls = Array.from(editPanel.querySelectorAll('input[name="poff_takeover_mode"]'));
    const poffCopyOptionsEl = editPanel.querySelector('#editPoffCopyOptions');
    const poffDestinationEl = editPanel.querySelector('#edit-poff-destination');
    const blankFileLabelEl = blankFileWrapEl ? blankFileWrapEl.querySelector('label') : null;
    const uploadNameDrafts = {
        blank: '',
        folder: '',
        url: '',
        poff: '',
    };
    const uploadUrlDrafts = {
        url: '',
    };
    const readUploadMode = () => (externalOnly ? 'url' : (uploadSourceEl?.value || 'upload'));
    const readSaveTarget = () => (externalOnly ? 'current' : (uploadSaveTargetEl?.value || 'current'));
    let uploadMode = readUploadMode();
    let unregisterEscapeClose = null;

    if (!uploadDialog || !openUploadDialogButton || typeof onUploadFiles !== 'function' || typeof onCreateBlankFile !== 'function' || typeof onCreateFolder !== 'function' || typeof onCreateLink !== 'function' || typeof onImportRemote !== 'function') {
        return;
    }

    const poffNodeLabel = () => {
        const sourceUrl = poffUrlEl?.value?.trim() || '';
        if (!sourceUrl) {
            return 'Poff node';
        }
        try {
            return new URL(sourceUrl).host || 'Poff node';
        } catch (err) {
            return 'Check URL';
        }
    };

    const setUploadSummary = () => {
        const files = uploadFilesEl?.files ? Array.from(uploadFilesEl.files) : [];
        if (!uploadSummaryEl) {
            return;
        }
        const mode = readUploadMode();
        const saveTarget = readSaveTarget();
        const saveSuffix = saveTarget === 'work-folder' ? ' in a new active-work folder' : '';
        if (mode === 'blank' || mode === 'folder') {
            const name = blankFileNameEl?.value?.trim() || '';
            uploadSummaryEl.textContent = name ? `Will create: ${name}${mode === 'folder' ? '' : saveSuffix}` : (mode === 'folder' ? 'Enter a folder name.' : 'Enter a file name.');
            return;
        }
        if (mode === 'url') {
            const linkName = blankFileNameEl?.value?.trim() || '';
            const linkUrl = linkUrlEl?.value?.trim() || '';
            uploadSummaryEl.textContent = linkUrl
                ? (externalOnly ? `Will submit for review: ${linkName || linkUrl}` : `Will add link: ${linkName || linkUrl}${saveSuffix}`)
                : 'Enter a link URL.';
            return;
        }
        if (mode === 'poff') {
            const sourceUrl = poffUrlEl?.value?.trim() || '';
            const takeoverMode = poffModeEls.find((input) => input.checked)?.value || 'copy';
            const destination = poffDestinationEl?.value?.trim() || 'new local folder';
            uploadSummaryEl.textContent = sourceUrl
                ? (takeoverMode === 'mount'
                    ? `Mount one Work from ${poffNodeLabel()}; its identity stays with the source Node.`
                    : takeoverMode === 'mount-node'
                    ? `Add a link to ${poffNodeLabel()}; no trust or access is granted.`
                    : takeoverMode === 'copy'
                    ? `${poffNodeLabel()} → ${destination} → player or converter when needed.`
                    : `External work: ${poffNodeLabel()} → shown on this page. Source stays remote and updates live.`)
                : 'Paste a public Poff work URL.';
            return;
        }
        const validationError = uploadValidationError(files, uploadLimits);
        if (validationError) {
            uploadSummaryEl.textContent = validationError;
            return;
        }
        const fileSummary = files.length
            ? files.map((file) => file.name).join(', ')
            : 'No files selected.';
        if (uploadFilePickerNameEl) {
            uploadFilePickerNameEl.textContent = fileSummary;
        }
        uploadSummaryEl.textContent = files.length
            ? `${files.map((file) => file.name).join(', ')}${saveSuffix}`
            : (saveTarget === 'work-folder' ? 'Will create folder with the active work fullview.' : 'No files selected.');
    };

    const syncUploadMode = () => {
        const mode = readUploadMode();
        if ((uploadMode === 'blank' || uploadMode === 'folder') && blankFileNameEl) {
            uploadNameDrafts[uploadMode] = blankFileNameEl.value || '';
        }
        if (uploadMode === 'url' && blankFileNameEl) {
            uploadNameDrafts.url = blankFileNameEl.value || '';
        }
        if (uploadMode === 'url' && linkUrlEl) {
            uploadUrlDrafts.url = linkUrlEl.value || '';
        }
        uploadMode = mode;
        if (uploadFilesWrapEl) {
            uploadFilesWrapEl.hidden = mode !== 'upload';
        }
        if (blankFileWrapEl) {
            blankFileWrapEl.hidden = mode !== 'blank' && mode !== 'folder' && mode !== 'url';
        }
        if (linkWrapEl) {
            linkWrapEl.hidden = mode !== 'url';
        }
        if (poffTakeoverWrapEl) {
            poffTakeoverWrapEl.hidden = mode !== 'poff';
        }
        if (uploadSaveTargetWrapEl) {
            uploadSaveTargetWrapEl.hidden = mode === 'folder' || mode === 'poff';
        }
        if (blankFileLabelEl) {
            blankFileLabelEl.textContent = mode === 'folder'
                ? 'Folder name'
                : mode === 'url'
                    ? 'Link label'
                    : 'Blank file name';
        }
        if (blankFileNameEl) {
            blankFileNameEl.placeholder = mode === 'folder'
                ? 'new-folder'
                : mode === 'url'
                    ? 'my-link'
                    : 'notes.txt';
            if (mode === 'blank' || mode === 'folder' || mode === 'url') {
                blankFileNameEl.value = uploadNameDrafts[mode] || '';
            }
        }
        if (linkUrlEl) {
            linkUrlEl.value = mode === 'url' ? (uploadUrlDrafts.url || linkUrlEl.value || '') : linkUrlEl.value || '';
        }
        const takeoverMode = poffModeEls.find((input) => input.checked)?.value || 'copy';
        if (uploadSubmitButton) {
            uploadSubmitButton.textContent = mode === 'blank'
                ? 'Create blank file'
                : mode === 'folder'
                    ? 'Create folder'
                    : mode === 'url'
                        ? (externalOnly ? 'Submit for review' : 'Add link')
                    : mode === 'poff'
                        ? (takeoverMode === 'copy'
                            ? 'Create local copy'
                            : takeoverMode === 'mount-node'
                                ? 'Mount Node'
                                : takeoverMode === 'mount'
                                    ? 'Mount Work'
                                    : 'Follow works')
                    : 'Upload';
        }
        if (poffCopyOptionsEl) {
            poffCopyOptionsEl.hidden = mode !== 'poff' || takeoverMode !== 'copy';
        }
        const nodeLabel = poffNodeLabel();
        if (poffNodeEl) {
            poffNodeEl.lastChild.textContent = nodeLabel;
        }
        setUploadSummary();
    };

    const closeUploadDialog = () => {
        if (typeof unregisterEscapeClose === 'function') {
            unregisterEscapeClose();
            unregisterEscapeClose = null;
        }
        uploadDialog.classList.remove('edit-upload-dialog-open');
        if (typeof uploadDialog.close === 'function') {
            uploadDialog.close();
        } else {
            uploadDialog.removeAttribute('open');
        }
    };

    const openUploadDialog = () => {
        if (!uploadDialog.isConnected) {
            return false;
        }
        syncUploadMode();
        setUploadSummary();
        try {
            if (typeof uploadDialog.showModal === 'function') {
                uploadDialog.showModal();
            } else {
                uploadDialog.setAttribute('open', 'open');
            }
        } catch (err) {
            uploadDialog.setAttribute('open', 'open');
        }
        uploadDialog.classList.add('edit-upload-dialog-open');
        if (typeof unregisterEscapeClose !== 'function') {
            unregisterEscapeClose = registerEscapeClose(() => {
                closeUploadDialog();
                return true;
            }, { label: 'upload-dialog' });
        }
        const firstFocusable = uploadDialog.querySelector('select, input, button');
        if (firstFocusable && typeof firstFocusable.focus === 'function') {
            firstFocusable.focus();
        }
        return true;
    };

    const openFilePicker = () => {
        if (!uploadFilesEl || uploadMode !== 'upload') {
            return;
        }
        if (typeof uploadFilesEl.showPicker === 'function') {
            try {
                uploadFilesEl.showPicker();
                return;
            } catch (err) {
                // Fall back to the legacy click path below.
            }
        }
        if (typeof uploadFilesEl.click === 'function') {
            uploadFilesEl.click();
        }
    };

    openUploadDialogButton.addEventListener('click', openUploadDialog);
    if (uploadCloseButton) {
        uploadCloseButton.addEventListener('click', closeUploadDialog);
    }
    if (uploadCancelButton) {
        uploadCancelButton.addEventListener('click', closeUploadDialog);
    }
    if (uploadSourceEl) {
        uploadSourceEl.addEventListener('change', syncUploadMode);
    }
    if (uploadSaveTargetEl) {
        uploadSaveTargetEl.addEventListener('change', setUploadSummary);
    }
    if (uploadFilesEl) {
        uploadFilesEl.addEventListener('change', setUploadSummary);
    }
    if (uploadChooseFilesButtonEl) {
        uploadChooseFilesButtonEl.addEventListener('keydown', (event) => {
            if (event.key !== 'Enter' && event.key !== ' ') {
                return;
            }
            event.preventDefault();
            openFilePicker();
        });
    }
    if (blankFileNameEl) {
        blankFileNameEl.addEventListener('input', setUploadSummary);
    }
    poffModeEls.forEach((input) => input.addEventListener('change', syncUploadMode));
    poffUrlEl?.addEventListener('input', syncUploadMode);
    poffDestinationEl?.addEventListener('input', setUploadSummary);
    if (uploadSubmitButton) {
        uploadSubmitButton.addEventListener('click', async () => {
            const source = readUploadMode();
            try {
                uploadSubmitButton.disabled = true;
                if (source === 'blank') {
                        const fileName = blankFileNameEl?.value?.trim() || '';
                        if (!fileName) {
                            setStatusMessage(statusEl, 'Enter a file name.');
                            return;
                        }
                    await onCreateBlankFile({
                        source,
                        fileName,
                        saveTarget: readSaveTarget(),
                        statusEl,
                        closeDialog: closeUploadDialog,
                    });
                } else if (source === 'folder') {
                        const folderName = blankFileNameEl?.value?.trim() || '';
                        if (!folderName) {
                            setStatusMessage(statusEl, 'Enter a folder name.');
                            return;
                        }
                    await onCreateFolder({
                        source,
                        folderName,
                        saveTarget: readSaveTarget(),
                        statusEl,
                        closeDialog: closeUploadDialog,
                    });
                } else if (source === 'url') {
                        const linkName = blankFileNameEl?.value?.trim() || '';
                        const linkUrl = linkUrlEl?.value?.trim() || '';
                        if (!linkUrl) {
                            setStatusMessage(statusEl, 'Enter a link URL.');
                            return;
                        }
                    await onCreateLink({
                        source,
                        linkName,
                        linkUrl,
                        submissionIntent: externalOnly ? 'external-link' : '',
                        saveTarget: readSaveTarget(),
                        statusEl,
                        closeDialog: closeUploadDialog,
                    });
                } else if (source === 'poff') {
                    const sourceUrl = poffUrlEl?.value?.trim() || '';
                    const takeoverMode = poffModeEls.find((input) => input.checked)?.value || 'copy';
                    if (!sourceUrl) {
                        setStatusMessage(statusEl, 'Paste a public Poff work URL.');
                        return;
                    }
                    await onImportRemote({
                        source,
                        sourceUrl,
                        takeoverMode,
                        destinationName: poffDestinationEl?.value?.trim() || '',
                        saveTarget: readSaveTarget(),
                        statusEl,
                        closeDialog: closeUploadDialog,
                    });
                } else {
                        const files = uploadFilesEl?.files ? Array.from(uploadFilesEl.files) : [];
                        if (files.length === 0 && readSaveTarget() !== 'work-folder') {
                            setStatusMessage(statusEl, 'Choose at least one file.');
                            return;
                        }
                        const validationError = uploadValidationError(files, uploadLimits);
                        if (validationError) {
                            setStatusMessage(statusEl, validationError);
                            return;
                        }
                    await onUploadFiles({
                        source,
                        files,
                        saveTarget: readSaveTarget(),
                        statusEl,
                        closeDialog: closeUploadDialog,
                    });
                }
                } catch (err) {
                    const message = err.message || 'Upload failed.';
                    setStatusMessage(statusEl, message);
                    if (readUploadMode() === 'poff' && uploadSummaryEl) {
                        uploadSummaryEl.textContent = message;
                    }
                } finally {
                    uploadSubmitButton.disabled = false;
                }
        });
    }
    syncUploadMode();
    const addIntent = new URL(window.location.href).searchParams.get('add') || '';
    if ((externalOnly && addIntent === 'url') || (!externalOnly && addIntent === 'work')) {
        const openWhenReady = () => {
            if (!uploadDialog.isConnected) {
                window.requestAnimationFrame(openWhenReady);
                return;
            }
            if (!openUploadDialog()) {
                return;
            }
            const url = new URL(window.location.href);
            url.searchParams.delete('add');
            window.history.replaceState(null, '', url.toString());
        };
        window.requestAnimationFrame(openWhenReady);
    }
}
