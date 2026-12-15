<?php
/**
 * Shared edit action request context.
 */

require_once __DIR__ . '/../../../Core/FilesystemPathPolicy.php';

function cmsEditActionContextTargetIdentity(?array $target): ?array
{
    if (!is_array($target)) {
        return null;
    }
    if (($target['type'] ?? '') === 'remote-reference') {
        $parent = realpath((string) ($target['dir'] ?? ''));
        return is_string($parent) ? ['type' => 'remote-reference', 'parent' => $parent] : null;
    }
    $path = (string) ($target['path'] ?? $target['dir'] ?? '');
    $identity = PoffFilesystemPathPolicy::captureIdentity($path);
    if ($identity === null) {
        return null;
    }
    return [
        'type' => (string) ($target['type'] ?? ''),
        'subjectType' => (string) ($target['subjectType'] ?? ''),
    ] + $identity + [
        'file' => (string) ($target['file'] ?? ''),
    ];
}

function cmsBuildEditActionContext(): array
{
    $action = (string) ($_GET['edit'] ?? '');
    $runtimeRootDir = realpath(getcwd() ?: '.') ?: '.';
    $data = cmsReadJsonBody();
    if ($data === []) {
        $data = $_POST;
    }
    if (!empty($data['__poffRequestTooLarge'])) {
        cmsJsonResponse(['allowed' => false, 'error' => 'Request body exceeds the allowed size.'], 413);
    }
    if (!empty($data['__poffRequestTooComplex'])) {
        cmsJsonResponse(['allowed' => false, 'error' => 'Request body exceeds the allowed structure limit.'], 413);
    }
    $path = isset($_GET['path']) ? (string) $_GET['path'] : '';
    if ($path === '' && isset($data['path'])) {
        $path = (string) $data['path'];
    }
    $runtimeTarget = null;
    if ($action === 'delete' && !empty($data['unmountOnly'])) {
        $remoteReference = cmsResolveConfiguredRemoteTreeReference($runtimeRootDir, $path);
        if (is_array($remoteReference)) {
            $runtimeTarget = [
                'type' => 'remote-reference',
                'dir' => (string) ($remoteReference['parent']['dir'] ?? ''),
                'virtual' => true,
            ];
        }
    }
    if ($runtimeTarget === null) {
        $runtimeTarget = cmsResolveTarget($runtimeRootDir, $path);
    }
    $runtimeAllowDir = $runtimeTarget['dir'] ?? $runtimeRootDir;
    $editModeAllowed = cmsEditModeAllowedForDirectory((string) $runtimeAllowDir, $runtimeRootDir);
    $editorAuthenticated = cmsAuthBypassEnabled() || cmsIsEditorAuthenticated($runtimeRootDir);
    $isExternalLinkUpload = $action === 'upload' && trim((string) ($data['source'] ?? '')) === 'url';
    $directExternalLinkSubmission = $isExternalLinkUpload
        && trim((string) ($data['submissionIntent'] ?? '')) === 'external-link';
    $publicExternalLinkSubmission = $isExternalLinkUpload;
    $externalSubmissionSettings = [];
    if ($publicExternalLinkSubmission && is_array($runtimeTarget) && ($runtimeTarget['type'] ?? '') === 'folder' && class_exists('PoffConfig')) {
        $externalSubmissionSettings = cmsExternalSubmissionSettings(PoffConfig::read(
            (string) ($runtimeTarget['dir'] ?? $runtimeRootDir),
            PoffConfig::MAX_FOLDER_DIRECTORY_ENTRIES
        ));
        $publicExternalLinkSubmission = !empty($externalSubmissionSettings['enabled']) || $directExternalLinkSubmission;
        if ($directExternalLinkSubmission && empty($externalSubmissionSettings['enabled'])) {
            $externalSubmissionSettings = [
                'enabled' => true,
                'whitelistEnabled' => false,
                'whitelist' => [],
                'maxPending' => 5,
            ];
        }
    }

    if ($action === 'auth') {
        if (!cmsRequestOriginIsAllowed()) {
            cmsJsonResponse(['allowed' => false, 'error' => 'Cross-origin request denied.'], 403);
        }

        return [
            'action' => $action,
            'runtimeRootDir' => $runtimeRootDir,
            'rootDir' => $runtimeRootDir,
            'data' => $data,
            'path' => $path,
            'target' => $runtimeTarget,
            'targetDir' => is_array($runtimeTarget) ? (string) ($runtimeTarget['dir'] ?? $runtimeRootDir) : $runtimeRootDir,
            'editModeAllowed' => $editModeAllowed,
        ];
    }

    if (($editorAuthenticated || !$publicExternalLinkSubmission) && !cmsRequestOriginIsAllowed()) {
        cmsJsonResponse(['allowed' => false, 'error' => 'Cross-origin request denied.'], 403);
    }

    if (!$editModeAllowed) {
        cmsJsonResponse([
            'allowed' => false,
            'error' => 'Edit mode not enabled.',
            'auth' => cmsBuildEditorAuthView($runtimeRootDir, false),
        ], 403);
    }

    if (!$editorAuthenticated && !$publicExternalLinkSubmission) {
        cmsRequireEditorAccess($runtimeRootDir, true);
    }

    // Reject wrong-method requests before config/identity preparation can persist anything.
    if ($action !== 'config' && cmsEditRequestMethod() !== 'POST') {
        $label = $action === 'delete' && !empty($data['unmountOnly']) ? 'Unmount' : ucfirst($action);
        cmsEditRequirePost($label);
    }

    if (!class_exists('PoffConfig')) {
        cmsJsonResponse(['allowed' => true, 'error' => 'PoffConfig unavailable.', 'auth' => cmsBuildEditorAuthView($runtimeRootDir, true)]);
    }

    $target = $runtimeTarget;
    if ($target === null) {
        cmsJsonResponse(['allowed' => true, 'error' => 'Invalid folder path.', 'auth' => cmsBuildEditorAuthView($runtimeRootDir, true)]);
    }

    $targetType = (string) $target['type'];
    $isLayoutTarget = $targetType === 'layout';
    $subjectType = $isLayoutTarget ? (string) ($target['subjectType'] ?? 'folder') : $targetType;
    $subjectRelativePath = $isLayoutTarget ? (string) ($target['subjectRelativePath'] ?? '') : trim($path, "/\\");
    $targetDir = (string) $target['dir'];
    $targetFile = $target['file'] ?? null;
    $targetSnapshotIdentity = cmsEditActionContextTargetIdentity($target);
    $subjectTargetIdentity = null;
    if (in_array($subjectType, ['file', 'folder'], true)) {
        $subjectTarget = cmsResolvePhysicalTarget($runtimeRootDir, $subjectRelativePath);
        $subjectTargetIdentity = cmsEditActionContextTargetIdentity($subjectTarget);
        if ($subjectTargetIdentity === null) {
            cmsJsonResponse(['allowed' => true, 'staleTarget' => true, 'error' => 'Work changed before its editor context could be loaded.'], 409);
        }
    }

    if ($subjectType === 'file') {
        try {
            $prepared = PoffConfig::withNodeMutationLock($runtimeRootDir, static function () use (
                $runtimeRootDir,
                $path,
                $targetSnapshotIdentity,
                $targetDir,
                $targetFile
            ): array {
                $currentTarget = cmsResolveTarget($runtimeRootDir, $path);
                if ($targetSnapshotIdentity === null || cmsEditActionContextTargetIdentity($currentTarget) !== $targetSnapshotIdentity) {
                    return ['staleTarget' => true];
                }
                return ['config' => PoffConfig::ensureFileConfig($targetDir, (string) $targetFile)];
            });
        } catch (RuntimeException) {
            cmsJsonResponse(['allowed' => true, 'error' => 'Could not safely load this File Work.'], 503);
        }
        if (!empty($prepared['staleTarget'])) {
            cmsJsonResponse(['allowed' => true, 'staleTarget' => true, 'error' => 'File Work moved or changed before it could be loaded.'], 409);
        }
        $config = is_array($prepared['config'] ?? null) ? $prepared['config'] : [];
    } elseif ($action === 'config') {
        try {
            $prepared = PoffConfig::withNodeMutationLock($runtimeRootDir, static function () use (
                $runtimeRootDir,
                $path,
                $targetSnapshotIdentity,
                $targetDir
            ): array {
                $currentTarget = cmsResolveTarget($runtimeRootDir, $path);
                if ($targetSnapshotIdentity === null || cmsEditActionContextTargetIdentity($currentTarget) !== $targetSnapshotIdentity) {
                    return ['staleTarget' => true];
                }
                return ['config' => PoffConfig::ensure($targetDir)];
            });
        } catch (RuntimeException) {
            cmsJsonResponse(['allowed' => true, 'error' => 'Could not safely persist this Folder Work identity.'], 503);
        }
        if (!empty($prepared['staleTarget'])) {
            cmsJsonResponse(['allowed' => true, 'staleTarget' => true, 'error' => 'Folder Work moved or changed before it could be loaded.'], 409);
        }
        $config = is_array($prepared['config'] ?? null) ? $prepared['config'] : [];
    } else {
        $config = PoffConfig::read($targetDir, PoffConfig::MAX_FOLDER_DIRECTORY_ENTRIES);
    }

    $folderViewData = $subjectType === 'folder'
        ? cmsPromptFolderViewData(
            $subjectRelativePath,
            $targetDir,
            $config,
            [
                'name' => (string) ($config['folderName'] ?? basename($subjectRelativePath)),
                'title' => (string) ($config['title'] ?? $config['folderName'] ?? basename($subjectRelativePath)),
                'slug' => (string) ($config['slug'] ?? PoffConfig::slugify((string) ($config['folderName'] ?? basename($subjectRelativePath)))),
            ]
        )
        : [];

    return [
        'action' => $action,
        'runtimeRootDir' => $runtimeRootDir,
        'rootDir' => $runtimeRootDir,
        'data' => $data,
        'path' => $path,
        'target' => $target,
        'subjectTargetIdentity' => $subjectTargetIdentity,
        'editModeAllowed' => $editModeAllowed,
        'targetType' => $targetType,
        'isLayoutTarget' => $isLayoutTarget,
        'subjectType' => $subjectType,
        'subjectRelativePath' => $subjectRelativePath,
        'targetDir' => $targetDir,
        'targetFile' => $targetFile,
        'config' => $config,
        'folderViewData' => $folderViewData,
        'editorAuthenticated' => $editorAuthenticated,
        'publicExternalLinkSubmission' => $publicExternalLinkSubmission,
        'externalSubmissionSettings' => $externalSubmissionSettings,
    ];
}
