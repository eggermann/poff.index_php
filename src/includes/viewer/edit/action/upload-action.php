<?php

function cmsHandleEditUploadAction(array $ctx): void
{
    cmsEditRequirePost('Upload');

    $rootDir = (string) ($ctx['rootDir'] ?? $ctx['targetDir'] ?? getcwd() ?: '.');
    try {
        $operation = PoffConfig::withNodeMutationLock(
            $rootDir,
            static function () use ($ctx): array {
                $subjectType = (string) ($ctx['subjectType'] ?? '');
                if (in_array($subjectType, ['file', 'folder'], true)) {
                    $snapshotContext = $ctx;
                    $snapshotContext['rootDir'] = (string) ($ctx['rootDir'] ?? $ctx['targetDir'] ?? '.');
                    $snapshotContext['subjectRelativePath'] = (string) ($ctx['subjectRelativePath'] ?? $ctx['path'] ?? '');
                    $snapshotContext['config'] = is_array($ctx['config'] ?? null)
                        ? $ctx['config']
                        : PoffConfig::read((string) ($ctx['targetDir'] ?? $ctx['rootDir'] ?? '.'));
                    if (!cmsEditSaveTargetMatchesSnapshot($snapshotContext)) {
                        return ['staleTarget' => true];
                    }
                }

                cmsHandleEditUploadActionLocked($ctx);
                return ['completed' => true];
            }
        );
    } catch (RuntimeException) {
        cmsJsonResponse(['allowed' => true, 'error' => 'Could not acquire the Node mutation lock.'], 503);
    }

    if (!empty($operation['staleTarget'])) {
        cmsJsonResponse([
            'allowed' => true,
            'error' => 'This destination Work moved or changed while the upload was being prepared. Reload before uploading.',
        ], 409);
    }
}

function cmsHandleEditUploadActionLocked(array $ctx): void
{
    if (!$ctx['isLayoutTarget'] && $ctx['subjectType'] !== 'folder') {
        cmsJsonResponse(['allowed' => true, 'error' => 'Uploads are only supported for folders.'], 400);
    }

    $data = $ctx['data'];
    $rootDir = (string) ($ctx['rootDir'] ?? $ctx['targetDir'] ?? getcwd() ?: '.');
    $targetDir = $ctx['isLayoutTarget']
        ? ($ctx['subjectType'] === 'file'
            ? PoffConfig::fileLayoutDir($ctx['targetDir'], (string) $ctx['targetFile'])
            : PoffConfig::folderLayoutDir($ctx['targetDir']))
        : $ctx['targetDir'];
    $source = trim((string) ($data['source'] ?? 'upload'));
    if (!in_array($source, ['upload', 'blank', 'folder', 'url'], true)) {
        cmsJsonResponse(['allowed' => true, 'error' => 'Unsupported add-content source.'], 400);
    }

    $uploadEntries = [];
    $uploadParserErrors = [];
    if ($source === 'upload') {
        $uploadFiles = $_FILES['files'] ?? [];
        if (is_array($uploadFiles)) {
            $uploadEntries = cmsCollectUploadedEntries($uploadFiles);
            $uploadParserErrors = cmsCollectUploadParserErrors($uploadFiles);
        }
        if ($uploadEntries === [] && $uploadParserErrors !== []) {
            cmsJsonResponse([
                'allowed' => true,
                'error' => $uploadParserErrors[0],
                'errors' => $uploadParserErrors,
            ], 400);
        }
    }

    $editorAuthenticated = !empty($ctx['editorAuthenticated']);
    $publicExternalLinkSubmission = !empty($ctx['publicExternalLinkSubmission']);
    if ($publicExternalLinkSubmission && ($ctx['isLayoutTarget'] || $ctx['subjectType'] !== 'folder' || $source !== 'url')) {
        cmsJsonResponse(['allowed' => false, 'error' => 'External link submissions are only supported for folders.', 'auth' => cmsBuildEditorAuthView($rootDir, (bool) ($ctx['editModeAllowed'] ?? true))], 403);
    }

    // Guests can submit a link to this Folder. Destination setup is an editor action.
    $targetOptions = $editorAuthenticated ? $data : [];
    $uploadTarget = cmsResolveUploadTargetDir($targetDir, $targetOptions, $source);
    if (is_array($uploadTarget['error'] ?? null)) {
        cmsJsonResponse(['allowed' => true, 'error' => $uploadTarget['error']['errors'][0] ?? 'Failed to prepare upload target.'], 400);
    }
    $targetDir = (string) ($uploadTarget['dir'] ?? $targetDir);

    $result = match ($source) {
        'blank' => cmsCreateBlankFile($targetDir, (string) ($data['fileName'] ?? $data['filename'] ?? ''), (string) ($data['contents'] ?? '')),
        'folder' => cmsCreateFolder($targetDir, (string) ($data['fileName'] ?? $data['folderName'] ?? $data['filename'] ?? '')),
        'url' => cmsCreateLinkEntry(
            $targetDir,
            (string) ($data['linkName'] ?? $data['fileName'] ?? $data['filename'] ?? ''),
            (string) ($data['linkUrl'] ?? $data['url'] ?? ''),
            [
                'pendingApproval' => !$editorAuthenticated,
                'htaccessDir' => $rootDir,
                'categories' => $data['categories'] ?? [],
                'poffNode' => $data['poffNode'] ?? [],
                'externalSubmissionSettings' => $ctx['externalSubmissionSettings'] ?? [],
            ]
        ),
        default => function () use ($targetDir, $uploadTarget, $uploadEntries, $uploadParserErrors): array {
            $entries = $uploadEntries;
            if ($entries === []) {
                if (!empty($uploadTarget['createdWorkFolder']) && (string) ($uploadTarget['folderName'] ?? '') !== '') {
                    return cmsUploadStoredResult((string) $uploadTarget['folderName'], [
                        'path' => (string) $uploadTarget['folderName'],
                        'type' => 'folder',
                    ]);
                }
                cmsJsonResponse(['allowed' => true, 'error' => 'No files selected.'], 400);
            }
            $result = cmsStoreUploadEntries($targetDir, $entries);
            $result['errors'] = array_merge($uploadParserErrors, $result['errors'] ?? []);
            return $result;
        },
    };
    if (is_callable($result)) {
        $result = $result();
    }

    if (($result['stored'] ?? []) === []) {
        cmsJsonResponse(['allowed' => true, 'error' => $result['errors'][0] ?? 'Upload failed.'], 400);
    }

    $warnings = [];
    if ($editorAuthenticated && !empty($data['hideTargetFolder'])) {
        $nodeRoot = realpath($rootDir);
        $destination = realpath($targetDir);
        $canUpdateParent = is_string($nodeRoot) && is_string($destination)
            && $destination !== $nodeRoot
            && str_starts_with($destination, rtrim($nodeRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR);
        if (!$canUpdateParent || !cmsSetFolderVisibleState(dirname($destination), basename($destination), false)) {
            $warnings[] = 'Upload completed, but destination folder visibility could not be updated.';
        }
    }

    $updatedConfig = $ctx['subjectType'] === 'file'
        ? PoffConfig::ensureFileConfig($ctx['targetDir'], (string) $ctx['targetFile'])
        : PoffConfig::read($ctx['targetDir']);

    cmsJsonResponse([
        'allowed' => true,
        'target' => $ctx['isLayoutTarget'] ? 'layout' : 'folder',
        'subjectTarget' => $ctx['subjectType'],
        'uploaded' => $result['stored'],
        'errors' => $result['errors'],
        'warnings' => $warnings,
        'config' => $updatedConfig,
        'createdWorkFolder' => !empty($uploadTarget['createdWorkFolder']),
        'workFolderName' => (string) ($uploadTarget['folderName'] ?? ''),
        'uploadLimits' => cmsUploadLimits(),
        'pendingApproval' => !empty($result['stored'][0]['pendingApproval']),
        'auth' => cmsBuildEditorAuthView($rootDir, (bool) ($ctx['editModeAllowed'] ?? true)),
    ]);
}
