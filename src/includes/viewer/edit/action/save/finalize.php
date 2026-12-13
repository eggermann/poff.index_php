<?php

function cmsEditFolderViewerCacheDirectory(): string
{
    $rootHash = function_exists('cmsProjectRootDir')
        ? sha1(cmsProjectRootDir())
        : sha1((string) getcwd());

    return rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'poff-folder-viewer-cache' . DIRECTORY_SEPARATOR . $rootHash;
}

function cmsEditFolderViewerCachePath(string $fullPath, string $relativePath): string
{
    return cmsEditFolderViewerCacheDirectory() . DIRECTORY_SEPARATOR . sha1($fullPath . '|' . $relativePath) . '.json';
}

function cmsEditClearFolderViewerCache(string $fullPath, string $relativePath): void
{
    $cachePath = cmsEditFolderViewerCachePath($fullPath, $relativePath);
    if (is_file($cachePath)) {
        @unlink($cachePath);
    }
}

function cmsEditClearFolderViewerCachesForSave(array $ctx): void
{
    $targetDir = rtrim((string) ($ctx['targetDir'] ?? ''), DIRECTORY_SEPARATOR);
    $subjectRelativePath = trim(str_replace('\\', '/', (string) ($ctx['subjectRelativePath'] ?? '')), '/');
    $subjectType = (string) ($ctx['subjectType'] ?? '');
    $targetFile = (string) ($ctx['targetFile'] ?? '');

    if ($targetDir === '') {
        return;
    }

    $subjectFullPath = $subjectType === 'file'
        ? ($targetDir . DIRECTORY_SEPARATOR . trim($targetFile, "/\\"))
        : $targetDir;
    cmsEditClearFolderViewerCache($subjectFullPath, $subjectRelativePath);

    if ($subjectRelativePath === '') {
        return;
    }

    $parentRelativePath = dirname($subjectRelativePath);
    if ($parentRelativePath === '.' || $parentRelativePath === DIRECTORY_SEPARATOR) {
        $parentRelativePath = '';
    }

    $parentFullPath = $subjectType === 'file'
        ? $targetDir
        : dirname($targetDir);
    $parentFullPath = rtrim($parentFullPath, DIRECTORY_SEPARATOR);
    if ($parentFullPath !== '' && is_dir($parentFullPath)) {
        cmsEditClearFolderViewerCache($parentFullPath, $parentRelativePath);
    }
}

/** Capture only managed sidecars Save can mutate, before any write starts. */
function cmsEditSaveCaptureLayoutSnapshot(array $ctx, ?array $layout, ?array $originalLayout): array|false
{
    $directories = [];
    if ($layout !== null && cmsEditSaveIsSectionOnly($layout)) {
        $targetDir = (string) $ctx['targetDir'];
        $directories[] = $ctx['subjectType'] === 'file'
            ? PoffConfig::fileLayoutDir($targetDir, (string) $ctx['targetFile'])
            : PoffConfig::folderLayoutDir($targetDir);
    }
    if ($originalLayout !== null) {
        $directories[] = $originalLayout['directory'];
    }

    return PoffConfig::snapshotManagedLayoutDirectories($directories);
}

function cmsEditSaveRestoreLayoutSnapshot(array $snapshot): bool
{
    return PoffConfig::restoreManagedLayoutDirectories($snapshot);
}

function cmsEditSaveIsMetadataMap(array $value): bool
{
    if ($value === []) {
        return false;
    }
    return array_keys($value) !== range(0, count($value) - 1);
}

/** Merge only fields changed by this editor snapshot into the latest locked config. */
function cmsEditSaveMergeMetadataChanges(array $before, array $after, array $current): array
{
    if (!cmsEditSaveIsMetadataMap($before)
        && !cmsEditSaveIsMetadataMap($after)
        && !cmsEditSaveIsMetadataMap($current)) {
        return $after;
    }

    $merged = $current;
    foreach (array_unique(array_merge(array_keys($before), array_keys($after))) as $key) {
        if (!array_key_exists($key, $after)) {
            unset($merged[$key]);
            continue;
        }
        if (!array_key_exists($key, $before)) {
            $merged[$key] = $after[$key];
            continue;
        }
        if ($before[$key] === $after[$key]) {
            continue;
        }

        $beforeValue = $before[$key];
        $afterValue = $after[$key];
        $currentValue = $current[$key] ?? null;
        if (is_array($beforeValue) && is_array($afterValue) && is_array($currentValue)
            && (cmsEditSaveIsMetadataMap($beforeValue)
                || cmsEditSaveIsMetadataMap($afterValue)
                || cmsEditSaveIsMetadataMap($currentValue))) {
            $merged[$key] = cmsEditSaveMergeMetadataChanges($beforeValue, $afterValue, $currentValue);
            continue;
        }

        // Same-field conflicts retain editor last-writer behavior; unchanged sibling fields survive.
        $merged[$key] = $afterValue;
    }
    return $merged;
}

function cmsEditSaveMergeTreeVisibility(array &$config, array $before, array $data): void
{
    $treeVisible = $data['treeVisible'] ?? $data['tree_visible'] ?? null;
    $visibleKeys = [];
    foreach (is_array($treeVisible) ? $treeVisible : [] as $key) {
        if (is_scalar($key)) {
            $visibleKeys[(string) $key] = true;
        }
    }

    $snapshotKeys = [];
    foreach (is_array($before['tree'] ?? null) ? $before['tree'] : [] as $item) {
        if (!is_array($item)) {
            continue;
        }
        $key = $item['path'] ?? $item['name'] ?? null;
        if (is_scalar($key)) {
            $snapshotKeys[(string) $key] = true;
        }
    }

    $tree = is_array($config['tree'] ?? null) ? $config['tree'] : [];
    foreach ($tree as &$item) {
        if (!is_array($item)) {
            continue;
        }
        $key = $item['path'] ?? $item['name'] ?? null;
        if (!is_scalar($key) || !isset($snapshotKeys[(string) $key])) {
            continue;
        }
        $nextVisible = isset($visibleKeys[(string) $key]);
        $item['visible'] = $nextVisible;
        if ($nextVisible && (string) ($item['approvalStatus'] ?? '') === 'pending') {
            $item['approvalStatus'] = 'approved';
            $item['approvedAt'] = date('c');
        }
    }
    unset($item);
    $config['tree'] = $tree;
}

function cmsEditSaveFinalize(
    array &$config,
    string $targetDir,
    string $subjectType,
    ?string $targetFile,
    array $before,
    array $data,
    string $nodeRoot = '',
    ?string $transactionId = null,
    ?string $parentSyncTransactionId = null
): ?string
{
    $beforeCommit = null;
    if ($transactionId !== null || $parentSyncTransactionId !== null) {
        $beforeCommit = static function (string $configPath, array $updatedConfig) use (
            $nodeRoot,
            $transactionId,
            $parentSyncTransactionId
        ): bool {
            if ($transactionId !== null
                && !PoffLayoutMutationRecovery::markCommitting($nodeRoot, $transactionId, $configPath, $updatedConfig)) {
                return false;
            }
            if ($parentSyncTransactionId !== null
                && !PoffParentTreeSyncRecovery::markCommitting($nodeRoot, $parentSyncTransactionId, $configPath, $updatedConfig)) {
                return false;
            }
            return true;
        };
    }
    $update = $subjectType === 'file'
        ? PoffConfig::updateFileConfig(
            $targetDir,
            (string) $targetFile,
            static function (array $current) use ($before, $config): array {
                return [
                    'config' => cmsEditSaveMergeMetadataChanges($before, $config, $current),
                    'error' => null,
                ];
            },
            $beforeCommit
        )
        : PoffConfig::updateFolderConfig(
            $targetDir,
            static function (array $current) use ($before, $config, $data): array {
                $base = $before;
                $edited = $config;
                unset($base['tree'], $base['treeHash'], $edited['tree'], $edited['treeHash']);
                $merged = cmsEditSaveMergeMetadataChanges($base, $edited, $current);
                if (array_key_exists('treeVisible', $data) || array_key_exists('tree_visible', $data)) {
                    cmsEditSaveMergeTreeVisibility($merged, $before, $data);
                }
                $merged['treeHash'] = hash('sha256', json_encode($merged['tree'] ?? []));
                return ['config' => $merged, 'error' => null];
            },
            PoffConfig::MAX_FOLDER_DIRECTORY_ENTRIES,
            $beforeCommit
        );

    if (($update['error'] ?? null) !== null) {
        return 'Failed to write config JSON safely.';
    }
    $config = is_array($update['config'] ?? null) ? $update['config'] : $config;
    return null;
}
