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
        $parent = PoffFilesystemPathPolicy::captureIdentity($target['dir'], 'folder');
        return $parent === null ? null : [
            'type' => 'remote-reference',
            'parent' => $parent,
            'nodeId' => $target['nodeId'],
            'workId' => $target['workId'],
            'referencePath' => $target['referencePath'],
        ];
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

function cmsEditReferenceTarget(string $root, string $path): ?array
{
    $reference = cmsResolveConfiguredRemoteTreeReference($root, $path);
    if (empty($reference['directEdge'])) {
        return null;
    }
    return [
        'type' => 'remote-reference',
        'dir' => $reference['parent']['dir'],
        'virtual' => true,
        'nodeId' => $reference['remoteNodeId'],
        'workId' => $reference['remoteWorkId'],
        'referencePath' => $reference['referencePath'],
    ];
}

/** Recheck a mounted edge after acquiring the Node mutation lock. */
function cmsEditReferenceMatchesSnapshot(array $ctx): bool
{
    $current = cmsEditReferenceTarget($ctx['rootDir'], $ctx['path']);
    return $current !== null && isset($ctx['subjectTargetIdentity'])
        && cmsEditActionContextTargetIdentity($current) === $ctx['subjectTargetIdentity']
        && cmsEditModeAllowedForDirectory($current['dir'], $ctx['rootDir']);
}

function cmsEditActionRoot(?string $rootDir): string
{
    // The single-file adapter passes its resolved Node. Legacy direct callers use their working directory.
    $rootDir ??= getcwd() ?: '';
    $root = $rootDir !== '' ? realpath($rootDir) : false;
    if ($root === false || !is_dir($root)) {
        cmsJsonResponse(['allowed' => false, 'error' => 'Node root unavailable.'], 503);
    }
    return $root;
}

function cmsBuildEditActionContext(?string $runtimeRootDir = null): array
{
    $action = (string) ($_GET['edit'] ?? '');
    $runtimeRootDir ??= cmsEditActionRoot(null);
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
    $isEdgeOperation = $action === 'move' || ($action === 'delete' && !empty($data['unmountOnly']));
    $runtimeTarget = $isEdgeOperation ? cmsEditReferenceTarget($runtimeRootDir, $path) : null;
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
        $submissionFolder = PoffConfig::read(
            (string) ($runtimeTarget['dir'] ?? $runtimeRootDir),
            PoffConfig::MAX_FOLDER_DIRECTORY_ENTRIES
        );
        if (!$editorAuthenticated && isset($submissionFolder['work']['capabilities']['host'])) {
            cmsJsonResponse(['allowed' => false, 'error' => 'Submit a direct reference through this Host.'], 403);
        }
        $externalSubmissionSettings = cmsExternalSubmissionSettings($submissionFolder);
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
    $subjectTargetIdentity = $targetType === 'remote-reference' ? $targetSnapshotIdentity : null;
    if ($isEdgeOperation && array_key_exists('reference', $data)) {
        $expected = $data['reference'];
        if ($targetType !== 'remote-reference' || !is_array($expected)
            || ($expected['nodeId'] ?? null) !== $target['nodeId']
            || ($expected['workId'] ?? null) !== $target['workId']) {
            cmsJsonResponse(['allowed' => true, 'staleTarget' => true, 'error' => 'Mounted reference changed. Reload before continuing.'], 409);
        }
    }
    if (in_array($subjectType, ['file', 'folder'], true)) {
        $subjectTarget = cmsResolvePhysicalTarget($runtimeRootDir, $subjectRelativePath);
        $subjectTargetIdentity = cmsEditActionContextTargetIdentity($subjectTarget);
        if ($subjectTargetIdentity === null) {
            cmsJsonResponse(['allowed' => true, 'staleTarget' => true, 'error' => 'Work changed before its editor context could be loaded.'], 409);
        }
    }

    if ($action === 'move') {
        // The move handler validates both paths under the Node lock before preparing metadata.
        $config = [];
    } elseif ($subjectType === 'file') {
        try {
            $prepared = PoffConfig::withNodeMutationLock($runtimeRootDir, static function () use (
                $runtimeRootDir,
                $path,
                $targetSnapshotIdentity,
                $targetDir,
                $targetFile,
                $action
            ): array {
                $currentTarget = cmsResolveTarget($runtimeRootDir, $path);
                if ($targetSnapshotIdentity === null || cmsEditActionContextTargetIdentity($currentTarget) !== $targetSnapshotIdentity) {
                    return ['staleTarget' => true];
                }
                $prepared = ['config' => PoffConfig::ensureFileConfig($targetDir, (string) $targetFile)];
                if ($action === 'config') {
                    // A file imports into its physical parent. Do not create
                    // parent metadata merely to display the editor.
                    $parentPath = PoffConfig::configPath($targetDir);
                    $parentId = '';
                    if (file_exists($parentPath) || is_link($parentPath)) {
                        try {
                            $parent = PoffConfig::readStoredConfigFile($parentPath);
                        } catch (LengthException) {
                            $parent = null;
                        }
                        $parentId = is_array($parent) ? ($parent['id'] ?? '') : null;
                    }
                    $prepared['parentId'] = $parentId;
                }
                return $prepared;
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

    $folderViewData = $subjectType === 'folder' && $action !== 'move'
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
        'importFolderId' => $subjectType === 'file' ? ($prepared['parentId'] ?? null) : ($config['id'] ?? null),
        'editorAuthenticated' => $editorAuthenticated,
        'publicExternalLinkSubmission' => $publicExternalLinkSubmission,
        'externalSubmissionSettings' => $externalSubmissionSettings,
    ];
}
