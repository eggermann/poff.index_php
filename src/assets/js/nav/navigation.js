import { getSelectionFromPath } from '../core/selection.js';
import { createPreviewController } from './preview-controller.js';
import { createRouteResolver } from './route-resolver.js';
import { createSidebarController } from './sidebar-controller.js';

export function initNavigation({
    elements,
    editQuery,
    currentPathForIframe,
    renderFolderMeta,
    initEditMode,
    getPreviewParams,
    isSidebarOpen = () => true,
}) {
    const { navList, contentFrame, iframeLoading, sidebarLoading } = elements;
    let ignoreNextHashSync = false;
    let sidebarSyncId = 0;
    const initialQueryPath = new URLSearchParams(window.location.search).get('path') || '';
    const routeResolver = createRouteResolver({ navList });

    function describeLoadTarget(targetLabel = '') {
        return targetLabel && targetLabel !== 'home' ? targetLabel : 'the studio archive';
    }

    function setLoadingVisible(element, visible, label = '') {
        if (!element) {
            return;
        }
        element.classList.toggle('flex', visible);
        element.classList.toggle('items-center', visible);
        element.setAttribute?.('aria-busy', visible ? 'true' : 'false');
        element.setAttribute?.('aria-hidden', visible ? 'false' : 'true');
        const labelElement = element.querySelector?.('.loader-label');
        if (visible && labelElement && label) {
            labelElement.textContent = label;
        }
        if (element === iframeLoading && contentFrame) {
            contentFrame.classList?.toggle('content-frame-loading', visible);
            contentFrame.setAttribute?.('aria-busy', visible ? 'true' : 'false');
        }
        if (element === sidebarLoading && navList) {
            navList.setAttribute?.('aria-busy', visible ? 'true' : 'false');
        }
    }

    function readHashPath() {
        return routeResolver.readHashPath();
    }

    function getCurrentSelection() {
        const hashPath = readHashPath();
        if (hashPath) {
            const resolved = routeResolver.resolveHashPath(hashPath);
            return getSelectionFromPath(resolved.path, { isFile: resolved.isFile });
        }
        return getSelectionFromPath(initialQueryPath || '');
    }

    const previewController = createPreviewController({
        contentFrame,
        iframeLoading,
        initialQueryPath,
        navigateToPath,
        setLoadingVisible,
        getCurrentSelection,
        getPreviewParams,
    });

    function resolveSelectionPreviewUrl(selection, explicitPreviewUrl = '') {
        const normalizedExplicit = String(explicitPreviewUrl || '').trim();
        if (normalizedExplicit) {
            return normalizedExplicit;
        }
        if (!navList || !selection || selection.isLayout) {
            return '';
        }
        const selectionPath = String(selection.path || selection.previewPath || '').trim();
        if (!selectionPath || typeof navList.querySelectorAll !== 'function') {
            return '';
        }
        for (const link of navList.querySelectorAll('a[data-path][data-view-url]')) {
            if ((link.getAttribute('data-path') || '').trim() === selectionPath) {
                return String(link.getAttribute('data-view-url') || '').trim();
            }
        }
        return '';
    }

    const sidebarController = createSidebarController({
        navList,
        sidebarLoading,
        editQuery,
        navigateToPath,
        getCurrentSelection,
        setLoadingVisible,
    });

    function writeHashPath(path = '') {
        const hashPath = routeResolver.displayHashPath(path);
        const nextHash = hashPath ? `#/${hashPath.replace(/^\/+/, '')}` : '';
        if (window.location.hash === nextHash) {
            return;
        }
        if (!nextHash) {
            const nextUrl = window.location.pathname + window.location.search;
            // replaceState does not emit hashchange. Keep the next user navigation.
            ignoreNextHashSync = false;
            window.history.replaceState(null, '', nextUrl);
            return;
        }
        ignoreNextHashSync = true;
        window.location.hash = nextHash;
    }

    function navigateToPath(path = '', options = {}) {
        const resolved = routeResolver.resolveHashPath(path);
        const selection = getSelectionFromPath(resolved.path, {
            isFile: typeof options?.isFile === 'boolean' ? options.isFile : resolved.isFile,
        });
        navigateToSelection(selection, options);
    }

    function navigateToSelection(selectionInput, options = {}) {
        const selection = selectionInput && typeof selectionInput === 'object' && Object.prototype.hasOwnProperty.call(selectionInput, 'path')
            ? selectionInput
            : getSelectionFromPath(selectionInput || '');
        const {
            updateHash = true,
            forceRefresh = false,
            skipSidebarReload = false,
            skipEditInit = false,
        } = options;
        const previewPath = selection.previewPath || '';
        const previewIsFile = !!selection.previewIsFile;
        const folderPath = previewIsFile ? previewPath.split('/').slice(0, -1).join('/') : previewPath;
        const previewUrl = resolveSelectionPreviewUrl(selection, options?.previewUrl);
        const targetLabel = String(selection.path || previewPath || 'home').split('/').filter(Boolean).pop() || 'home';

        setLoadingVisible(iframeLoading, true, `Opening ${describeLoadTarget(targetLabel)}…`);
        if (contentFrame) {
            contentFrame.classList.toggle('content-frame-layout-target', !!selection.isLayout);
            previewController.syncPreviewDisabledState(!!selection.isLayout);
            previewController.renderPreview(previewUrl || previewController.buildViewerUrl(previewPath, previewIsFile, forceRefresh));
        }
        if (updateHash) {
            writeHashPath(selection.path || '');
        }
        if (navList && !skipSidebarReload && isSidebarOpen()) {
            refreshSidebarForSelection(selection, targetLabel);
        }
        if (initEditMode && !skipEditInit) {
            initEditMode();
        }
    }

    function refreshSidebarForSelection(selectionInput = getCurrentSelection(), targetLabel = '') {
        if (!navList || !isSidebarOpen()) {
            return Promise.resolve();
        }
        const selection = selectionInput && typeof selectionInput === 'object' && Object.prototype.hasOwnProperty.call(selectionInput, 'path')
            ? selectionInput
            : getSelectionFromPath(selectionInput || '');
        const previewPath = selection.previewPath || '';
        const previewIsFile = !!selection.previewIsFile;
        const folderPath = previewIsFile ? previewPath.split('/').slice(0, -1).join('/') : previewPath;
        const label = targetLabel || String(selection.path || previewPath || 'home').split('/').filter(Boolean).pop() || 'home';
        const currentSidebarSyncId = ++sidebarSyncId;
        return sidebarController.loadNav(folderPath, {
            loadingLabel: label === 'home'
                ? 'Loading work menu…'
                : `Updating work menu for ${describeLoadTarget(label)}…`,
        })
            .catch(() => '')
            .then(() => {
                if (currentSidebarSyncId !== sidebarSyncId) {
                    return;
                }
                sidebarController.syncSidebarSelection(selection.path || previewPath, previewIsFile, !!selection.isLayout);
                setLoadingVisible(sidebarLoading, false);
            });
    }

    function loadCurrentFolderInIframe() {
        const selection = getSelectionFromPath(currentPathForIframe ?? initialQueryPath ?? '');
        navigateToSelection(selection, { updateHash: false });
        if (renderFolderMeta) {
            renderFolderMeta();
        }
    }

    async function syncFromLocation(options = {}) {
        const {
            forceRefresh = false,
            skipSidebarReload = false,
            skipEditInit = false,
        } = options;
        const hashPath = readHashPath();
        if (hashPath || window.location.hash) {
            const resolved = await routeResolver.resolveHashPathAsync(hashPath);
            navigateToSelection(getSelectionFromPath(resolved.path, { isFile: resolved.isFile }), {
                updateHash: false,
                forceRefresh,
                skipSidebarReload,
                skipEditInit,
            });
            return;
        }
        navigateToSelection(getSelectionFromPath(currentPathForIframe ?? initialQueryPath ?? ''), {
            updateHash: false,
            forceRefresh,
            skipSidebarReload,
            skipEditInit,
        });
    }

    function refreshCurrentLocation() {
        return syncFromLocation({ forceRefresh: true });
    }

    function refreshCurrentPreviewLocation() {
        const hashPath = readHashPath();
        const resolved = hashPath ? routeResolver.resolveHashPath(hashPath) : null;
        const selection = resolved
            ? getSelectionFromPath(resolved.path, { isFile: resolved.isFile })
            : getCurrentSelection();
        navigateToSelection(selection, {
            updateHash: false,
            forceRefresh: true,
            skipSidebarReload: true,
            skipEditInit: true,
        });
    }

    if (navList) {
        sidebarController.bindNavClick();
    }
    if (contentFrame) {
        previewController.bindPreviewNavigation();
    }
    window.POFF_RESOLVE_HASH_PATH = routeResolver.resolveHashPath;

    return {
        consumeHashSync() {
            if (!ignoreNextHashSync) {
                return false;
            }
            ignoreNextHashSync = false;
            return true;
        },
        loadCurrentFolderInIframe,
        refreshCurrentLocation,
        refreshCurrentSidebar: () => refreshSidebarForSelection(),
        refreshCurrentPreviewLocation,
        rememberSlugPathAlias: routeResolver.rememberSlugPathAlias,
        syncFromLocation,
        writeHashPath,
    };
}
