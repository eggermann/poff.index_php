export function normalizePromptRelationshipProposals(value) {
    if (!Array.isArray(value)) {
        return [];
    }

    return value.slice(0, 3).flatMap((candidate) => {
        if (!candidate || typeof candidate !== 'object' || Array.isArray(candidate)) {
            return [];
        }

        const mode = String(candidate.mode || '').trim().toLowerCase();
        const rawUrlText = String(candidate.url || '');
        const urlText = rawUrlText.trim();
        if (!['follow', 'mount', 'mount-node'].includes(mode)
            || !urlText
            || urlText.length > 2048
            || /[\u0000-\u0020\u007f]/.test(rawUrlText)) {
            return [];
        }

        let url;
        try {
            url = new URL(urlText);
        } catch {
            return [];
        }
        if (!['http:', 'https:'].includes(url.protocol)
            || !url.hostname
            || url.username
            || url.password
            || url.hash) {
            return [];
        }

        const proposal = { mode, url: urlText };
        if (mode === 'mount') {
            const mountPath = String(candidate.mountPath || '').replace(/\\/g, '/').replace(/^\/+|\/+$/g, '');
            const segments = mountPath.split('/');
            if (!mountPath
                || mountPath.length > 512
                || /[\u0000-\u001f\u007f]/.test(mountPath)
                || segments.includes('.')
                || segments.includes('..')) {
                return [];
            }
            proposal.mountPath = mountPath;
        }

        return [proposal];
    });
}

export async function confirmAndApplyPromptRelationshipProposals(
    value,
    selection,
    requestMcpRoute,
    confirmAction = (message) => window.confirm(message),
) {
    const proposals = normalizePromptRelationshipProposals(value);
    if (proposals.length === 0) {
        return { status: 'none', applied: 0, failed: 0, total: 0, message: '' };
    }

    const hasTargetPath = typeof selection?.previewPath === 'string' || typeof selection?.path === 'string';
    const targetPath = typeof selection?.previewPath === 'string' ? selection.previewPath : selection?.path;
    const destinationWorkId = String(selection?.destinationWorkId || '').trim();
    if (!destinationWorkId || !hasTargetPath || selection?.isLayout === true || selection?.previewIsFile === true || selection?.isFile === true) {
        return {
            status: 'skipped',
            applied: 0,
            failed: proposals.length,
            total: proposals.length,
            message: 'Graph proposals skipped; select a Folder Work to apply them.',
        };
    }

    const actionNames = {
        follow: 'Follow export',
        mount: 'Mount Work',
        'mount-node': 'Mount Node',
    };
    const details = proposals.map((proposal, index) => {
        const suffix = proposal.mode === 'mount' ? ` (${proposal.mountPath})` : '';
        return `${index + 1}. ${actionNames[proposal.mode]}${suffix}\n   ${proposal.url}`;
    }).join('\n');
    const targetLabel = String(targetPath || '/').trim() || '/';
    const approved = typeof confirmAction === 'function'
        && confirmAction(`Apply ${proposals.length} graph proposal(s) to Folder Work "${targetLabel}"?\n\n${details}\n\nExisting Node authorization and URL checks still apply.`) === true;
    if (!approved) {
        return {
            status: 'declined',
            applied: 0,
            failed: 0,
            total: proposals.length,
            message: 'Graph proposals left unapplied.',
        };
    }

    let applied = 0;
    let firstError = '';
    for (const proposal of proposals) {
        const payload = {
            path: targetPath,
            destinationWorkId,
            url: proposal.url,
            mode: proposal.mode,
        };
        if (proposal.mode === 'mount') {
            payload.mountPath = proposal.mountPath;
        }
        try {
            const response = await requestMcpRoute('import-remote', payload);
            if (response?.allowed === true && !response.error && response.saved !== false) {
                applied += 1;
            } else if (!firstError) {
                firstError = String(response?.error || 'The Node rejected a graph proposal.');
            }
        } catch (error) {
            if (!firstError) {
                firstError = String(error?.message || 'The Node rejected a graph proposal.');
            }
        }
    }

    const failed = proposals.length - applied;
    if (failed === 0) {
        return {
            status: 'applied',
            applied,
            failed,
            total: proposals.length,
            message: `Applied ${applied} graph proposal(s).`,
        };
    }
    const failureText = firstError ? ` ${firstError.slice(0, 180)}` : '';
    return {
        status: applied > 0 ? 'partial' : 'failed',
        applied,
        failed,
        total: proposals.length,
        message: `Applied ${applied} of ${proposals.length} graph proposal(s); ${failed} failed.${failureText}`,
    };
}
