<?php

function cmsEditSaveTargetMatchesSnapshot(array $ctx): bool
{
    $rootDir = (string) ($ctx['rootDir'] ?? '');
    $relativePath = trim((string) ($ctx['subjectRelativePath'] ?? ''), "/\\");
    $subjectType = (string) ($ctx['subjectType'] ?? '');
    $target = cmsResolvePhysicalTarget($rootDir, $relativePath);
    if (!is_array($target) || ($target['type'] ?? '') !== $subjectType) {
        return false;
    }
    $subjectTargetIdentity = $ctx['subjectTargetIdentity'] ?? null;
    if (is_array($subjectTargetIdentity)
        && (!function_exists('cmsEditActionContextTargetIdentity')
            || cmsEditActionContextTargetIdentity($target) !== $subjectTargetIdentity)) {
        return false;
    }

    $targetDir = (string) ($target['dir'] ?? '');
    if (realpath($targetDir) !== realpath((string) ($ctx['targetDir'] ?? ''))) {
        return false;
    }
    if ($subjectType === 'file') {
        $targetFile = (string) ($ctx['targetFile'] ?? '');
        if ($targetFile === '' || (string) ($target['file'] ?? '') !== $targetFile) {
            return false;
        }
        $configPath = PoffConfig::fileConfigPath($targetDir, $targetFile);
    } elseif ($subjectType === 'folder') {
        $configPath = PoffConfig::configPath($targetDir);
    } else {
        return false;
    }

    $submittedSnapshotId = trim((string) ($ctx['data']['workId'] ?? ''));
    $snapshotId = $submittedSnapshotId !== ''
        ? $submittedSnapshotId
        : trim((string) ($ctx['config']['id'] ?? ''));
    if ($snapshotId === '') {
        return false;
    }
    $stored = PoffConfig::readStoredConfigFile($configPath);
    $storedId = trim((string) ($stored['id'] ?? ''));
    if ($storedId === '') {
        // Fresh folders may have an in-memory editor ID until their first save.
        // Explicit editor snapshots must already be persisted; only legacy
        // path-only folder saves retain the compatibility behavior.
        return $subjectType === 'folder' && $submittedSnapshotId === '';
    }
    return $storedId === $snapshotId;
}

function cmsHandleEditSaveAction(array $ctx): void
{
    cmsEditRequirePost('Save');

    try {
        $matchesSnapshot = PoffConfig::withNodeMutationLock(
            (string) $ctx['rootDir'],
            static function () use ($ctx): bool {
                if (!cmsEditSaveTargetMatchesSnapshot($ctx)) {
                    return false;
                }
                cmsHandleEditSaveActionLocked($ctx);
                return true;
            }
        );
    } catch (RuntimeException) {
        cmsJsonResponse(['allowed' => true, 'error' => 'Could not acquire the Node mutation lock.'], 503);
    }

    if (!$matchesSnapshot) {
        cmsJsonResponse([
            'allowed' => true,
            'error' => 'This Work moved or changed while the editor was open. Reload it before saving.',
        ], 409);
    }
}

function cmsHandleEditSaveActionLocked(array $ctx): void
{
    $data = $ctx['data'];
    $layout = cmsEditSaveLayoutPayload($data);
    $originalTarget = $layout['originalTarget'] ?? '';
    $originalFiles = cmsEditSaveOriginalLayoutFiles($layout ?? []);
    $originalLayout = null;
    if ($originalTarget !== '' && $originalFiles !== []) {
        $directory = PoffConfig::resolveOriginalLayoutDirectory($originalTarget, $ctx['rootDir']);
        if ($directory === null) {
            cmsJsonResponse(['allowed' => true, 'error' => 'Invalid layout source path.'], 400);
        }
        $originalLayout = ['directory' => $directory, 'files' => $originalFiles];
    }

    $config = $ctx['config'];
    if (trim((string) ($config['id'] ?? '')) === '') {
        try {
            $config = $ctx['subjectType'] === 'file'
                ? PoffConfig::ensureFileConfig($ctx['targetDir'], (string) $ctx['targetFile'])
                : PoffConfig::ensure($ctx['targetDir']);
        } catch (Throwable) {
            cmsJsonResponse(['allowed' => true, 'error' => 'Could not establish a stable Work identity before save.'], 503);
        }
    }
    $before = $config;
    $configPath = $ctx['subjectType'] === 'file'
        ? PoffConfig::fileConfigPath($ctx['targetDir'], (string) $ctx['targetFile'])
        : PoffConfig::configPath($ctx['targetDir']);
    $hasTreeVisibility = $ctx['subjectType'] === 'file'
        && (array_key_exists('treeVisible', $data) || array_key_exists('tree_visible', $data));
    $parentSyncTransactionId = PoffParentTreeSyncRecovery::begin(
        $ctx['rootDir'],
        (string) $ctx['subjectRelativePath'],
        (string) $ctx['subjectType'],
        $configPath,
        trim((string) ($config['id'] ?? '')),
        $data['treeVisible'] ?? $data['tree_visible'] ?? null,
        $hasTreeVisibility
    );
    if ($parentSyncTransactionId === '') {
        cmsJsonResponse(['allowed' => true, 'error' => 'Could not safely prepare Parentfolder recovery before save.'], 500);
    }
    $layoutSnapshot = cmsEditSaveCaptureLayoutSnapshot($ctx, $layout, $originalLayout);
    if ($layoutSnapshot === false) {
        PoffParentTreeSyncRecovery::recover($ctx['rootDir']);
        cmsJsonResponse(['allowed' => true, 'error' => 'Could not safely snapshot layout files before save.'], 500);
    }
    $transactionId = PoffLayoutMutationRecovery::begin(
        $ctx['rootDir'],
        $layoutSnapshot,
        $configPath,
        trim((string) ($config['id'] ?? ''))
    );
    if ($transactionId === '') {
        PoffParentTreeSyncRecovery::recover($ctx['rootDir']);
        cmsJsonResponse(['allowed' => true, 'error' => 'Could not safely prepare layout recovery before save.'], 500);
    }

    try {
        cmsEditSaveApplyBasicFields($config, $data, $ctx['subjectType'], $ctx['targetFile']);
        cmsEditSaveApplyExternalSubmissionSettings($config, $data, $ctx['subjectType']);
        cmsEditSaveApplyWorkFields($config, $data, $ctx['targetDir']);
        cmsEditSaveApplyLayoutFields($config, $data, $ctx['subjectType'], $ctx['targetDir'], $ctx['targetFile'], $layout, $originalLayout);
        $finalizeError = cmsEditSaveFinalize(
            $config,
            $ctx['targetDir'],
            $ctx['subjectType'],
            $ctx['targetFile'],
            $before,
            $data,
            $ctx['rootDir'],
            $transactionId,
            $parentSyncTransactionId
        );
    } catch (Throwable) {
        $restored = $transactionId === null
            ? cmsEditSaveRestoreLayoutSnapshot($layoutSnapshot)
            : PoffLayoutMutationRecovery::recover($ctx['rootDir']);
        $parentRestored = PoffParentTreeSyncRecovery::recover($ctx['rootDir']);
        cmsJsonResponse([
            'allowed' => true,
            'error' => $restored
                ? ($parentRestored ? 'Save failed; layout files were restored.' : 'Save failed; Parentfolder recovery remains pending.')
                : 'Save failed and layout rollback was incomplete. Inspect managed layout files before retrying.',
        ], 500);
    }
    if ($finalizeError !== null) {
        $restored = $transactionId === null
            ? cmsEditSaveRestoreLayoutSnapshot($layoutSnapshot)
            : PoffLayoutMutationRecovery::recover($ctx['rootDir']);
        $parentRestored = PoffParentTreeSyncRecovery::recover($ctx['rootDir']);
        cmsJsonResponse([
            'allowed' => true,
            'error' => $restored
                ? ($parentRestored ? $finalizeError . ' Layout files were restored.' : $finalizeError . ' Parentfolder recovery remains pending.')
                : $finalizeError . ' Layout rollback was incomplete. Inspect managed layout files before retrying.',
        ], 500);
    }
    $recoveryWarning = null;
    if (is_string($transactionId)
        && !PoffLayoutMutationRecovery::complete($ctx['rootDir'], $transactionId)
        && !PoffLayoutMutationRecovery::recover($ctx['rootDir'])) {
        $recoveryWarning = 'Work and layout were saved, but recovery journal cleanup failed.';
    }
    cmsEditClearFolderViewerCachesForSave($ctx);
    $parentTreeSynced = cmsSyncParentTreeItemMeta($ctx['rootDir'], $ctx['subjectRelativePath'], $ctx['subjectType'], $config);
    $visibilitySynced = true;
    if ($ctx['subjectType'] === 'file' && (array_key_exists('treeVisible', $data) || array_key_exists('tree_visible', $data))) {
        $visibilitySynced = cmsApplyParentTreeVisible($ctx['rootDir'], $ctx['subjectRelativePath'], $ctx['subjectType'], $ctx['targetDir'], $data['treeVisible'] ?? $data['tree_visible'] ?? null);
    }
    if (is_string($parentSyncTransactionId)) {
        $parentTreeSynced = PoffParentTreeSyncRecovery::recover($ctx['rootDir']) && $parentTreeSynced;
        $visibilitySynced = $visibilitySynced && PoffParentTreeSyncRecovery::recover($ctx['rootDir']);
    }

    $responseConfig = PoffConfig::hydrateConfigLayout(
        $config,
        $ctx['targetDir'],
        $ctx['subjectType'] === 'file' ? (string) $ctx['targetFile'] : null
    );
    $responseConfig = cmsAnnotateConfigWorktypeCatalog($responseConfig, $ctx['subjectType'], $ctx['targetDir'], $ctx['targetFile'], $ctx['subjectType'] === 'folder' ? ($ctx['folderViewData'] ?? []) : [], $ctx['rootDir']);

    cmsJsonResponse([
        'allowed' => true,
        'target' => $ctx['isLayoutTarget'] ? 'layout' : $ctx['subjectType'],
        'subjectTarget' => $ctx['subjectType'],
        'routePath' => $ctx['subjectRelativePath'],
        'routeSlug' => (string) ($responseConfig['slug'] ?? $config['slug'] ?? ''),
        'saved' => true,
        'warning' => implode(' ', array_filter([
            !$parentTreeSynced || !$visibilitySynced
                ? 'Work saved, but Parentfolder tree metadata could not be synchronized.'
                : null,
            $recoveryWarning,
        ])) ?: null,
        'config' => $responseConfig,
    ]);
}
