<?php
/**
 * Work move helpers for edit actions.
 */

require_once __DIR__ . '/../utils.php';
require_once __DIR__ . '/../../PoffConfig.php';

function cmsMoveRelativePath(string $rootDir, string $absolutePath): string
{
    $root = rtrim(str_replace('\\', '/', $rootDir), '/');
    $path = str_replace('\\', '/', $absolutePath);
    return ltrim(substr($path, strlen($root)), '/');
}

function cmsMovePathIsInsideRoot(string $rootDir, string $path): bool
{
    $root = rtrim(str_replace('\\', '/', $rootDir), '/');
    $path = rtrim(str_replace('\\', '/', $path), '/');
    return $path === $root || str_starts_with($path, $root . '/');
}

function cmsMovePathHasSymlink(string $rootDir, string $relativePath): bool
{
    return PoffFilesystemPathPolicy::hasSymlinkComponent($rootDir, $relativePath);
}

function cmsMoveWriteConfig(string $path, array $config): bool
{
    // Test seam for exercising write failures; normal requests do not set this guard.
    $writeGuard = $GLOBALS['__poff_move_write_guard'] ?? null;
    if (is_callable($writeGuard) && !$writeGuard($path, $config)) {
        return false;
    }
    $encoded = json_encode($config, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    if (!is_string($encoded)) {
        return false;
    }
    try {
        $temporaryPath = $path . '.move-' . bin2hex(random_bytes(6)) . '.tmp';
    } catch (Throwable) {
        return false;
    }
    $writer = $GLOBALS['__poff_move_config_writer'] ?? null;
    $written = is_callable($writer)
        ? $writer($temporaryPath, $encoded)
        : @file_put_contents($temporaryPath, $encoded, LOCK_EX);
    if (!is_int($written) || $written !== strlen($encoded)) {
        @unlink($temporaryPath);
        return false;
    }
    if (@rename($temporaryPath, $path)) {
        return true;
    }
    @unlink($temporaryPath);
    return false;
}

function cmsMoveRename(string $from, string $to, bool $rollback = false): bool
{
    $guard = $GLOBALS['__poff_move_rename_guard'] ?? null;
    if (is_callable($guard) && !$guard($from, $to, $rollback)) {
        return false;
    }
    if ($rollback && (file_exists($to) || is_link($to))) {
        return false;
    }
    return @rename($from, $to);
}

function cmsMoveApplyTreeMetadata(string $destinationParent, string $newName, string $sourceName, ?array $sourceEntry): bool
{
    if (!is_array($sourceEntry) || cmsConfiguredTreeLinkTarget($sourceEntry) !== '') {
        return true;
    }

    $configPath = PoffConfig::configPath($destinationParent);
    $update = PoffConfig::updateFolderConfig(
        $destinationParent,
        static function (array $destinationConfig) use ($configPath, $newName, $sourceName, $sourceEntry): array {
            $tree = is_array($destinationConfig['tree'] ?? null) ? $destinationConfig['tree'] : [];
            $matchIndex = null;
            foreach ($tree as $index => $item) {
                if (is_array($item) && (string) ($item['name'] ?? '') === $newName) {
                    $matchIndex = $index;
                    break;
                }
            }
            if ($matchIndex === null) {
                return ['config' => $destinationConfig, 'error' => 'Moved Work is missing from destination tree.'];
            }

            $physicalFields = ['name', 'type', 'path', 'modifiedAt'];
            foreach ($sourceEntry as $key => $value) {
                if (!in_array($key, $physicalFields, true)) {
                    $tree[$matchIndex][$key] = $value;
                }
            }
            if ((string) ($sourceEntry['slug'] ?? '') === PoffConfig::slugify($sourceName)) {
                $tree[$matchIndex]['slug'] = PoffConfig::slugify($newName);
            }

            $destinationConfig['tree'] = $tree;
            $destinationConfig['treeHash'] = hash('sha256', json_encode($tree));
            $destinationConfig['updatedAt'] = date('c');

            // Keep the move failure seam while the real write stays under the config transaction lock.
            $writeGuard = $GLOBALS['__poff_move_write_guard'] ?? null;
            if (is_callable($writeGuard) && !$writeGuard($configPath, $destinationConfig)) {
                return ['config' => $destinationConfig, 'error' => 'Could not update destination tree.'];
            }

            return ['config' => $destinationConfig, 'error' => null];
        }
    );
    return ($update['error'] ?? null) === null;
}

function cmsMoveTarget(
    string $rootDir,
    string $relativePath,
    string $destinationDirectory,
    string $newName = '',
    ?callable $stillCurrent = null
): array {
    try {
        return PoffConfig::withNodeMutationLock(
            $rootDir,
            static fn(): array => $stillCurrent !== null && !$stillCurrent()
                ? ['staleTarget' => true, 'errors' => ['Work changed before Move. Reload before continuing.']]
                : cmsMoveTargetUnlocked($rootDir, $relativePath, $destinationDirectory, $newName)
        );
    } catch (RuntimeException $error) {
        $message = $error->getMessage();
        if ($message === 'Could not lock PageOff Node mutations.') {
            return ['errors' => ['Could not acquire the Node mutation lock.']];
        }
        if ($message === 'Failed to persist folder Work identity.') {
            return ['errors' => ['Could not persist Folder Work identity before Move.']];
        }
        return ['errors' => ['Could not read or persist Work metadata before Move.']];
    }
}

function cmsMoveTargetUnlocked(string $rootDir, string $relativePath, string $destinationDirectory, string $newName = ''): array
{
    $root = realpath($rootDir);
    if (!is_string($root) || $root === '') {
        return ['errors' => ['Workspace root unavailable.']];
    }

    $sourceRelative = trim($relativePath, "/\\");
    if ($sourceRelative === '' || cmsIsVirtualLayoutPath($sourceRelative)) {
        return ['errors' => ['Move requires a physical Work target.']];
    }
    if (cmsMovePathHasSymlink($root, $sourceRelative) || cmsMovePathHasSymlink($root, $destinationDirectory)) {
        return ['errors' => ['Move does not follow symbolic links.']];
    }

    $source = cmsResolvePhysicalTarget($root, $sourceRelative);
    if (!PoffFilesystemPathPolicy::allowsWorkMove(
        $sourceRelative, $destinationDirectory, $newName, $source['type'] ?? 'remote-reference'
    )) {
        return ['errors' => ['Move path or name is reserved or unsafe.']];
    }
    $destination = cmsResolvePhysicalTarget($root, trim($destinationDirectory, "/\\"));
    if (!is_array($destination) || ($destination['type'] ?? '') !== 'folder') {
        return ['errors' => ['Move source or destination folder is invalid.']];
    }
    if (!cmsEditModeAllowedForDirectory($destination['dir'], $root)) {
        return ['errors' => ['Edit mode is disabled in the destination folder.']];
    }
    if (!is_array($source)) {
        return cmsMoveRemoteTreeReference($root, $sourceRelative, (string) $destination['dir'], $newName);
    }

    $type = (string) ($source['type'] ?? '');
    if (!in_array($type, ['file', 'folder'], true)) {
        return ['errors' => ['Unsupported move target.']];
    }

    $sourcePath = $type === 'folder' ? (string) ($source['dir'] ?? '') : (string) ($source['path'] ?? '');
    $sourceParent = $type === 'folder' ? dirname($sourcePath) : (string) ($source['dir'] ?? '');
    $sourcePathReal = realpath($sourcePath);
    $destinationParentReal = realpath((string) ($destination['dir'] ?? ''));
    if (!is_string($sourcePathReal) || !is_string($destinationParentReal) || !cmsMovePathIsInsideRoot($root, $sourcePathReal) || !cmsMovePathIsInsideRoot($root, $destinationParentReal)) {
        return ['errors' => ['Move source or destination leaves the workspace.']];
    }
    if ($type === 'folder' && PoffFilesystemPathPolicy::containsNodeBoundaryBelow(
        $sourcePathReal,
        PoffConfig::MAX_FOLDER_TREE_ITEMS,
        PoffConfig::MAX_FOLDER_TREE_DEPTH
    )) {
        return ['errors' => ['A folder containing an independently owned Node cannot be moved.']];
    }
    $sourceName = basename($sourcePath);
    if ($type === 'file') {
        $layout = PoffConfig::fileLayoutDir($sourceParent, $sourceName);
        if (is_link(dirname($layout)) || is_link($layout) || is_link($destinationParentReal . DIRECTORY_SEPARATOR . '.works')) {
            return ['errors' => ['Move does not follow symbolic links in Work metadata.']];
        }
        if (PoffFilesystemPathPolicy::crossesNodeBoundary($root, cmsMoveRelativePath($root, $layout))
            || PoffFilesystemPathPolicy::hasNodeBoundaryMarker($destinationParentReal . DIRECTORY_SEPARATOR . '.works')
            || (is_dir($layout) && PoffFilesystemPathPolicy::containsNodeBoundaryBelow($layout))) {
            return ['errors' => ['Move cannot carry or enter an independent Node in Work metadata.']];
        }
    }
    $sourceParentConfigBefore = PoffConfig::ensure($sourceParent);
    $destinationParentConfigBefore = $sourceParent === (string) ($destination['dir'] ?? '')
        ? $sourceParentConfigBefore
        : PoffConfig::ensure((string) ($destination['dir'] ?? ''));
    $sourceTreeEntry = null;
    foreach (is_array($sourceParentConfigBefore['tree'] ?? null) ? $sourceParentConfigBefore['tree'] : [] as $treeEntry) {
        if (is_array($treeEntry) && (string) ($treeEntry['name'] ?? '') === $sourceName) {
            $sourceTreeEntry = $treeEntry;
            break;
        }
    }
    $newName = trim($newName) === '' ? $sourceName : trim($newName);
    foreach ($destinationParentConfigBefore['tree'] ?? [] as $entry) {
        if (is_array($entry) && (($entry['name'] ?? '') === $newName
            || cmsNormalizeRelativeViewerPath((string) ($entry['path'] ?? '')) === $newName)) {
            return ['errors' => ['Move destination already exists.']];
        }
    }

    $destinationPath = rtrim((string) ($destination['dir'] ?? ''), DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $newName;
    if ($type === 'folder') {
        if ($sourcePathReal === $root || str_starts_with($destinationParentReal . DIRECTORY_SEPARATOR, rtrim($sourcePathReal, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR)) {
            return ['errors' => ['Cannot move the workspace root or move a folder inside itself.']];
        }
    }

    $sourceConfig = $type === 'folder'
        ? PoffConfig::ensure($sourcePath)
        : PoffConfig::ensureFileConfig($sourceParent, $sourceName);
    $workId = (string) ($sourceConfig['id'] ?? '');
    if ($workId === '') {
        return ['errors' => ['Source Work identity is unavailable.']];
    }

    $moves = [[$sourcePath, $destinationPath]];
    if ($type === 'file') {
        $sourceConfigPath = PoffConfig::fileConfigPath($sourceParent, $sourceName);
        $destinationConfigPath = PoffConfig::fileConfigPath((string) $destination['dir'], $newName);
        $sourceLayoutPath = PoffConfig::fileLayoutDir($sourceParent, $sourceName);
        $destinationLayoutPath = PoffConfig::fileLayoutDir((string) $destination['dir'], $newName);

        if (is_link(dirname($sourceConfigPath)) || is_link(dirname($destinationConfigPath)) || is_link($sourceConfigPath) || is_link($sourceLayoutPath)) {
            return ['errors' => ['Move does not follow symbolic links in Work metadata.']];
        }

        if (is_file($sourceConfigPath)) {
            $moves[] = [$sourceConfigPath, $destinationConfigPath];
        }
        if (is_dir($sourceLayoutPath)) {
            $moves[] = [$sourceLayoutPath, $destinationLayoutPath];
        }
    }

    foreach ($moves as [, $moveDestination]) {
        if (file_exists($moveDestination) || is_link($moveDestination)) {
            return ['errors' => ['Move destination already exists.']];
        }
    }
    if ($type === 'file' && count($moves) > 1 && !is_dir(dirname($destinationConfigPath)) && !@mkdir(dirname($destinationConfigPath), 0755, true) && !is_dir(dirname($destinationConfigPath))) {
        return ['errors' => ['Failed to prepare destination Work metadata.']];
    }

    $sourceMetadataPath = $type === 'folder'
        ? PoffConfig::configPath($sourcePath)
        : PoffConfig::fileConfigPath($sourceParent, $sourceName);
    $sourceMetadataSnapshot = $sourceConfig;
    if (!is_array($sourceMetadataSnapshot)) {
        return ['errors' => ['Source Work metadata is unavailable.']];
    }

    if (!is_array($sourceTreeEntry)) {
        return ['errors' => ['Source Work is missing from its Parentfolder tree.']];
    }
    $finalWorkConfig = $sourceConfig;
    if ($type === 'folder') {
        $finalWorkConfig['folderName'] = $newName;
        if ((string) ($finalWorkConfig['slug'] ?? '') === PoffConfig::slugify($sourceName)) {
            $finalWorkConfig['slug'] = PoffConfig::slugify($newName);
        }
    } else {
        $newDefaults = PoffConfig::defaultFileConfig($sourceParent, $sourceName, $newName);
        $finalWorkConfig['name'] = $newName;
        if ((string) ($finalWorkConfig['slug'] ?? '') === PoffConfig::slugify($sourceName)) {
            $finalWorkConfig['slug'] = PoffConfig::slugify($newName);
        }
        $finalWorkConfig['path'] = $newName;
        foreach (['kind', 'mimeType', 'size', 'modifiedAt', 'hash'] as $derivedField) {
            if (array_key_exists($derivedField, $newDefaults)) {
                $finalWorkConfig[$derivedField] = $newDefaults[$derivedField];
            }
        }
    }
    $finalWorkConfig['id'] = $workId;
    $finalWorkConfig['updatedAt'] = date('c');

    $journalResources = [];
    foreach ($moves as [$moveSource, $moveDestination]) {
        $stat = @lstat($moveSource);
        if (!is_array($stat) || is_link($moveSource)) {
            return ['errors' => ['Could not verify Work resources before Move.']];
        }
        $journalResources[] = [
            'from' => cmsMoveRelativePath($root, $moveSource),
            'to' => cmsMoveRelativePath($root, $moveDestination),
            'device' => (int) ($stat['dev'] ?? -1),
            'inode' => (int) ($stat['ino'] ?? -1),
        ];
    }
    $sourceParentRelative = cmsMoveRelativePath($root, $sourceParent);
    $destinationParentRelative = cmsMoveRelativePath($root, (string) $destination['dir']);
    $finalWorkConfigPath = $type === 'folder'
        ? PoffConfig::configPath($destinationPath)
        : PoffConfig::fileConfigPath((string) $destination['dir'], $newName);
    $journal = [
        'schemaVersion' => 1,
        'workId' => $workId,
        'type' => $type,
        'sourceParent' => $sourceParentRelative,
        'destinationParent' => $destinationParentRelative,
        'sourceParentId' => (string) ($sourceParentConfigBefore['id'] ?? ''),
        'destinationParentId' => (string) ($destinationParentConfigBefore['id'] ?? ''),
        'sourceName' => $sourceName,
        'destinationName' => $newName,
        'sourceTreeEntry' => $sourceTreeEntry,
        'workConfigPath' => cmsMoveRelativePath($root, $finalWorkConfigPath),
        'workConfig' => $finalWorkConfig,
        'resources' => $journalResources,
    ];
    if (!PoffNodeMutationRecovery::begin($root, $journal)) {
        return ['errors' => ['Could not safely journal Work Move.']];
    }

    $moved = [];
    foreach ($moves as $moveIndex => [$moveSource, $moveDestination]) {
        if (!cmsMoveRename($moveSource, $moveDestination)) {
            $rollbackFailed = false;
            foreach (array_reverse($moved) as [$rollbackSource, $rollbackDestination]) {
                if (!cmsMoveRename($rollbackDestination, $rollbackSource, true)) {
                    $rollbackFailed = true;
                }
            }
            if (!$rollbackFailed) {
                PoffNodeMutationRecovery::remove($root);
            }
            return ['errors' => [$rollbackFailed ? 'Move failed and rollback was incomplete.' : 'Move failed; previous paths were restored.']];
        }
        $moved[] = [$moveSource, $moveDestination];
        $afterRename = $GLOBALS['__poff_move_after_rename'] ?? null;
        if (is_callable($afterRename)) {
            $afterRename($moveIndex + 1, $moveSource, $moveDestination);
        }
    }

    if ($type === 'folder') {
        $movedConfigPath = PoffConfig::configPath($destinationPath);
        $movedConfig = PoffConfig::read($destinationPath);
        if (!is_array($movedConfig)) {
            $movedConfig = $sourceConfig;
        }
        $movedConfig['folderName'] = $newName;
        if ((string) ($movedConfig['slug'] ?? '') === PoffConfig::slugify($sourceName)) {
            $movedConfig['slug'] = PoffConfig::slugify($newName);
        }
        $movedConfig['updatedAt'] = date('c');
        $metadataUpdated = cmsMoveWriteConfig($movedConfigPath, $movedConfig);
    } else {
        $movedConfigPath = PoffConfig::fileConfigPath((string) $destination['dir'], $newName);
        $movedConfig = PoffConfig::readFileConfig((string) $destination['dir'], $newName);
        $movedConfig = is_array($movedConfig) ? $movedConfig : $sourceConfig;
        $newDefaults = PoffConfig::defaultFileConfig((string) $destination['dir'], $newName);
        $movedConfig['name'] = $newName;
        if ((string) ($movedConfig['slug'] ?? '') === PoffConfig::slugify($sourceName)) {
            $movedConfig['slug'] = PoffConfig::slugify($newName);
        }
        $movedConfig['path'] = $newName;
        foreach (['kind', 'mimeType', 'size', 'modifiedAt', 'hash'] as $derivedField) {
            if (array_key_exists($derivedField, $newDefaults)) {
                $movedConfig[$derivedField] = $newDefaults[$derivedField];
            }
        }
        $movedConfig['id'] = $workId;
        $movedConfig['updatedAt'] = date('c');
        $metadataUpdated = cmsMoveWriteConfig($movedConfigPath, $movedConfig);
    }

    if (!$metadataUpdated) {
        $rollbackFailed = false;
        foreach (array_reverse($moved) as [$rollbackSource, $rollbackDestination]) {
            if (!cmsMoveRename($rollbackDestination, $rollbackSource, true)) {
                $rollbackFailed = true;
            }
        }
        if (!$rollbackFailed) {
            PoffNodeMutationRecovery::remove($root);
        }
        return ['errors' => [$rollbackFailed ? 'Move failed and rollback was incomplete.' : 'Move metadata update failed; previous paths were restored.']];
    }

    $sourceParentConfig = PoffConfig::ensure($sourceParent);
    $destinationParentConfig = $sourceParent === (string) $destination['dir']
        ? $sourceParentConfig
        : PoffConfig::ensure((string) $destination['dir']);
    if (!cmsMoveApplyTreeMetadata((string) $destination['dir'], $newName, $sourceName, $sourceTreeEntry)) {
        $rollbackFailed = false;
        foreach (array_reverse($moved) as [$rollbackSource, $rollbackDestination]) {
            if (!cmsMoveRename($rollbackDestination, $rollbackSource, true)) {
                $rollbackFailed = true;
            }
        }
        if (!$rollbackFailed && !cmsMoveWriteConfig($sourceMetadataPath, $sourceMetadataSnapshot)) {
            $rollbackFailed = true;
        }
        if (!$rollbackFailed) {
            PoffConfig::ensure($sourceParent);
            if ($sourceParent !== (string) $destination['dir']) {
                PoffConfig::ensure((string) $destination['dir']);
            }
            if (!cmsMoveApplyTreeMetadata($sourceParent, $sourceName, $sourceName, $sourceTreeEntry)) {
                $rollbackFailed = true;
            }
        }
        if (!$rollbackFailed) {
            PoffNodeMutationRecovery::remove($root);
        }
        return ['errors' => [$rollbackFailed ? 'Move failed and rollback was incomplete.' : 'Move tree update failed; previous paths were restored.']];
    }
    $sourceParentConfig = PoffConfig::ensure($sourceParent);
    $destinationParentConfig = $sourceParent === (string) $destination['dir']
        ? $sourceParentConfig
        : PoffConfig::ensure((string) $destination['dir']);

    $warnings = PoffNodeMutationRecovery::remove($root)
        ? []
        : ['Move completed; recovery journal cleanup remains pending.'];
    return [
        'errors' => [],
        'warnings' => $warnings,
        'moved' => [[
            'id' => $workId,
            'type' => $type,
            'from' => $sourceRelative,
            'to' => trim(($destinationParentRelative !== '' ? $destinationParentRelative . '/' : '') . $newName, '/'),
        ]],
        'refreshDir' => (string) $destination['dir'],
        'sourceParentConfig' => $sourceParentConfig,
        'destinationParentConfig' => $destinationParentConfig,
        'sourceParentPath' => $sourceParentRelative,
    ];
}

/** Move one locally stored remote graph edge without moving or copying its origin. */
function cmsMoveRemoteTreeReference(string $rootDir, string $relativePath, string $destinationDir, string $newName = ''): array
{
    $reference = cmsResolveConfiguredRemoteTreeReference($rootDir, $relativePath);
    if (!is_array($reference)) {
        return ['errors' => ['Move source is not a local Work or a mounted reference.']];
    }

    $configured = $reference['configured'] ?? null;
    $sourceParent = $reference['parent']['dir'] ?? null;
    $referencePath = (string) ($reference['referencePath'] ?? '');
    if (!is_array($configured) || !is_string($sourceParent) || $referencePath === '') {
        return ['errors' => ['Mounted reference could not be resolved safely.']];
    }

    $sourceParentConfig = PoffConfig::ensure($sourceParent);
    $destinationParentConfig = $sourceParent === $destinationDir
        ? $sourceParentConfig
        : PoffConfig::ensure($destinationDir);
    $sourceName = trim((string) ($configured['name'] ?? ''));
    $sourceEntry = null;
    foreach (is_array($sourceParentConfig['tree'] ?? null) ? $sourceParentConfig['tree'] : [] as $entry) {
        if (!is_array($entry) || trim((string) ($entry['name'] ?? '')) !== $sourceName) {
            continue;
        }
        $entryPath = cmsNormalizeRelativeViewerPath((string) ($entry['path'] ?? $entry['relativePath'] ?? $entry['name'] ?? ''));
        if ($entryPath === $referencePath) {
            if ($sourceEntry !== null) {
                return ['errors' => ['Mounted reference is ambiguous in its Parentfolder.']];
            }
            $sourceEntry = $entry;
        }
    }
    if (!is_array($sourceEntry) || $sourceName === '') {
        return ['errors' => ['Only a direct mounted reference can be moved.']];
    }

    $newName = trim($newName) === '' ? $sourceName : trim($newName);
    if ($newName === '' || $newName === '.' || $newName === '..'
        || str_contains($newName, '/') || str_contains($newName, '\\') || str_contains($newName, "\0")) {
        return ['errors' => ['Move name must be a single path segment.']];
    }
    $destinationEntry = $sourceEntry;
    $destinationEntry['name'] = $newName;
    $destinationEntry['path'] = $newName;
    if ((string) ($destinationEntry['title'] ?? '') === $sourceName) {
        $destinationEntry['title'] = $newName;
    }
    if ((string) ($destinationEntry['slug'] ?? '') === PoffConfig::slugify($sourceName)) {
        $destinationEntry['slug'] = PoffConfig::slugify($newName);
    }

    if ($sourceParent === $destinationDir && $sourceEntry === $destinationEntry) {
        return ['errors' => [], 'moved' => [], 'sourceParentConfig' => $sourceParentConfig,
            'destinationParentConfig' => $destinationParentConfig, 'sourceParentPath' => $sourceParent];
    }

    $destinationTree = is_array($destinationParentConfig['tree'] ?? null) ? $destinationParentConfig['tree'] : [];
    $physicalDestination = $destinationDir . DIRECTORY_SEPARATOR . $newName;
    if (file_exists($physicalDestination) || is_link($physicalDestination)) {
        return ['errors' => ['Move destination already exists.']];
    }
    foreach ($destinationTree as $entry) {
        if (!is_array($entry) || ($sourceParent === $destinationDir && $entry === $sourceEntry)) {
            continue;
        }
        $entryName = trim((string) ($entry['name'] ?? ''));
        $entryPath = trim(str_replace('\\', '/', (string) ($entry['path'] ?? $entryName)), '/');
        if ($entryName === $newName || $entryPath === $newName) {
            return ['errors' => ['Move destination already exists.']];
        }
    }

    $journal = [
        'schemaVersion' => 1,
        'sourceParent' => cmsMoveRelativePath($rootDir, $sourceParent),
        'destinationParent' => cmsMoveRelativePath($rootDir, $destinationDir),
        'sourceParentId' => (string) ($sourceParentConfig['id'] ?? ''),
        'destinationParentId' => (string) ($destinationParentConfig['id'] ?? ''),
        'sourceEntry' => $sourceEntry,
        'destinationEntry' => $destinationEntry,
    ];
    if (!PoffRemoteReferenceMoveRecovery::begin($rootDir, $journal)
        || !PoffRemoteReferenceMoveRecovery::recover($rootDir)) {
        return ['errors' => ['Could not complete the mounted reference move; recovery is pending.']];
    }

    $sourceParentConfig = PoffConfig::read($sourceParent);
    $destinationParentConfig = $sourceParent === $destinationDir
        ? $sourceParentConfig
        : PoffConfig::read($destinationDir);
    return [
        'errors' => [],
        'moved' => [[
            'id' => (string) ($sourceEntry['remoteWorkId'] ?? $sourceEntry['remoteNodeId'] ?? ''),
            'type' => (string) ($sourceEntry['type'] ?? 'file'),
            'from' => $relativePath,
            'to' => trim(cmsMoveRelativePath($rootDir, $destinationDir) . '/' . $newName, '/'),
            'reference' => true,
        ]],
        'sourceParentConfig' => $sourceParentConfig,
        'destinationParentConfig' => $destinationParentConfig,
        'sourceParentPath' => $sourceParent,
    ];
}
