<?php
/**
 * Delete helpers for edit actions.
 */

require_once __DIR__ . '/../utils.php';
require_once __DIR__ . '/../../PoffConfig.php';

function cmsDeletePathWithinLimits(string $path): bool
{
    if (is_link($path) || is_file($path)) {
        return true;
    }
    if (!is_dir($path)) {
        return false;
    }

    $entryLimit = class_exists('PoffConfig') ? PoffConfig::MAX_FOLDER_TREE_ITEMS : 5000;
    $depthLimit = class_exists('PoffConfig') ? PoffConfig::MAX_FOLDER_TREE_DEPTH : 24;
    try {
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::SELF_FIRST,
            RecursiveIteratorIterator::CATCH_GET_CHILD
        );
        // Count root and child depths exactly as the mutation pass does.
        $entriesSeen = 1;
        foreach ($iterator as $_entry) {
            $entriesSeen++;
            if ($entriesSeen > $entryLimit || $iterator->getDepth() + 1 > $depthLimit) {
                return false;
            }
            if ($_entry->isDir() && PoffFilesystemPathPolicy::hasNodeBoundaryMarker($_entry->getPathname())) {
                return false;
            }
        }
    } catch (Throwable) {
        return false;
    }

    return true;
}

function cmsDeletePathRecursiveBounded(string $path, int $depth, int &$entriesSeen): bool
{
    $entryLimit = class_exists('PoffConfig') ? PoffConfig::MAX_FOLDER_TREE_ITEMS : 5000;
    $depthLimit = class_exists('PoffConfig') ? PoffConfig::MAX_FOLDER_TREE_DEPTH : 24;
    $entriesSeen++;
    if ($entriesSeen > $entryLimit || $depth > $depthLimit) {
        return false;
    }
    if ($path === '' || (!file_exists($path) && !is_link($path))) {
        return false;
    }

    if (is_link($path) || is_file($path)) {
        return @unlink($path);
    }

    if (!is_dir($path)) {
        return false;
    }

    try {
        $entries = new FilesystemIterator($path, FilesystemIterator::SKIP_DOTS);
    } catch (Throwable) {
        return false;
    }

    foreach ($entries as $entry) {
        if (!cmsDeletePathRecursiveBounded($entry->getPathname(), $depth + 1, $entriesSeen)) {
            return false;
        }
    }

    return @rmdir($path);
}

function cmsDeletePathRecursive(string $path): bool
{
    if ($path === '' || (!file_exists($path) && !is_link($path)) || !cmsDeletePathWithinLimits($path)) {
        return false;
    }

    $entriesSeen = 0;
    return cmsDeletePathRecursiveBounded($path, 0, $entriesSeen);
}

function cmsDeleteMovePath(string $source, string $destination): bool
{
    $renamer = $GLOBALS['__poff_delete_renamer'] ?? null;
    return is_callable($renamer)
        ? $renamer($source, $destination) === true
        : @rename($source, $destination);
}

function cmsDeleteJournalPath(string $stageParent): string
{
    return rtrim($stageParent, '/\\') . DIRECTORY_SEPARATOR . '.poff-delete.journal.json';
}

function cmsDeleteWriteJournal(string $stageParent, array $journal): bool
{
    $journalPath = cmsDeleteJournalPath($stageParent);
    if (is_link($journalPath)) {
        return false;
    }
    $encoded = json_encode($journal, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    if (!is_string($encoded) || strlen($encoded) > 16384) {
        return false;
    }
    $temporaryPath = @tempnam($stageParent, '.poff-delete-journal-');
    if (!is_string($temporaryPath) || $temporaryPath === '') {
        return false;
    }
    $written = @file_put_contents($temporaryPath, $encoded, LOCK_EX);
    $ok = $written === strlen($encoded)
        && @chmod($temporaryPath, 0600)
        && !is_link($journalPath)
        && @rename($temporaryPath, $journalPath);
    if (!$ok) {
        @unlink($temporaryPath);
    }
    return $ok;
}

function cmsDeleteReadJournal(string $stageParent): ?array
{
    $journalPath = cmsDeleteJournalPath($stageParent);
    if (is_link($journalPath)) {
        return null;
    }
    $stream = @fopen($journalPath, 'rb');
    if (!is_resource($stream)) {
        return null;
    }
    try {
        $stat = fstat($stream);
        if (!is_array($stat)
            || (($stat['mode'] ?? 0) & 0170000) !== 0100000
            || (int) ($stat['size'] ?? 0) > 16384) {
            return null;
        }
        $contents = stream_get_contents($stream, 16385);
    } finally {
        fclose($stream);
    }
    if (!is_string($contents) || strlen($contents) > 16384) {
        return null;
    }
    $journal = json_decode($contents, true);
    return is_array($journal) ? $journal : null;
}

function cmsDeleteRemoveJournal(string $stageParent): bool
{
    $journalPath = cmsDeleteJournalPath($stageParent);
    if (!file_exists($journalPath) && !is_link($journalPath)) {
        return true;
    }
    return !is_link($journalPath) && is_file($journalPath) && @unlink($journalPath);
}

function cmsDeleteRelativeResourcePath(string $path, string $stageParent): ?string
{
    $parent = rtrim($stageParent, '/\\');
    $prefix = $parent . DIRECTORY_SEPARATOR;
    if (!str_starts_with($path, $prefix)) {
        return null;
    }
    $relative = substr($path, strlen($prefix));
    $segments = explode(DIRECTORY_SEPARATOR, $relative);
    if ($relative === '' || in_array('', $segments, true) || in_array('.', $segments, true) || in_array('..', $segments, true)) {
        return null;
    }
    return $relative;
}

function cmsDeleteRecoverStagedResources(string $stageParent): array
{
    $journalPath = cmsDeleteJournalPath($stageParent);
    if (!file_exists($journalPath) && !is_link($journalPath)) {
        return ['ok' => true, 'warning' => ''];
    }
    $journal = cmsDeleteReadJournal($stageParent);
    $stageName = is_array($journal) ? (string) ($journal['stageName'] ?? '') : '';
    $entries = is_array($journal) ? ($journal['entries'] ?? null) : null;
    if (!is_array($journal)
        || ($journal['schemaVersion'] ?? null) !== 1
        || preg_match('/^\.poff-delete-[a-f0-9]{16}$/D', $stageName) !== 1
        || !is_bool($journal['committed'] ?? null)
        || !is_array($entries)
        || $entries === []
        || count($entries) > 16) {
        return ['ok' => false, 'warning' => 'Previous Delete journal is invalid; staged data was kept.'];
    }

    $stageDir = rtrim($stageParent, '/\\') . DIRECTORY_SEPARATOR . $stageName;
    $hasStage = file_exists($stageDir) || is_link($stageDir);
    $stageStat = $hasStage ? @lstat($stageDir) : false;
    $recordedStageDevice = $journal['stageDevice'] ?? null;
    $recordedStageInode = $journal['stageInode'] ?? null;
    if ($hasStage && !$journal['committed'] && $recordedStageDevice === null && $recordedStageInode === null) {
        try {
            $stageEntries = new FilesystemIterator($stageDir, FilesystemIterator::SKIP_DOTS);
            if (!$stageEntries->valid() && @rmdir($stageDir)) {
                foreach ($entries as $entry) {
                    if (!is_array($entry) || !is_string($entry['path'] ?? null)
                        || !is_int($entry['device'] ?? null) || !is_int($entry['inode'] ?? null)) {
                        return ['ok' => false, 'warning' => 'Previous Delete journal is invalid; data was kept.'];
                    }
                    $originalPath = rtrim($stageParent, '/\\') . DIRECTORY_SEPARATOR . $entry['path'];
                    $originalStat = @lstat($originalPath);
                    if (!is_array($originalStat)
                        || (int) ($originalStat['dev'] ?? -1) !== $entry['device']
                        || (int) ($originalStat['ino'] ?? -1) !== $entry['inode']) {
                        return ['ok' => false, 'warning' => 'Previous Delete state is ambiguous; data was kept for manual recovery.'];
                    }
                }
                return cmsDeleteRemoveJournal($stageParent)
                    ? ['ok' => true, 'warning' => '']
                    : ['ok' => false, 'warning' => 'Delete journal cleanup remains pending.'];
            }
        } catch (Throwable) {
            return ['ok' => false, 'warning' => 'Could not verify interrupted Delete staging; data was kept.'];
        }
        return ['ok' => false, 'warning' => 'Previous Delete staging is ambiguous; data was kept for manual recovery.'];
    }
    if ($hasStage && (!is_array($stageStat)
        || !is_int($recordedStageDevice)
        || !is_int($recordedStageInode)
        || (($stageStat['mode'] ?? 0) & 0170000) !== 0040000
        || (int) ($stageStat['dev'] ?? -1) !== $recordedStageDevice
        || (int) ($stageStat['ino'] ?? -1) !== $recordedStageInode)) {
        return ['ok' => false, 'warning' => 'Previous Delete staging changed; data was kept for manual recovery.'];
    }
    if (!$hasStage && ($recordedStageDevice !== null || $recordedStageInode !== null)) {
        if ($journal['committed']) {
            return cmsDeleteRemoveJournal($stageParent)
                ? ['ok' => true, 'warning' => '']
                : ['ok' => false, 'warning' => 'Delete completed, but journal cleanup remains pending.'];
        }
        // The entire uncommitted stage was already restored or never created.
        foreach ($entries as $entry) {
            if (!is_array($entry) || !is_string($entry['path'] ?? null) || !is_int($entry['device'] ?? null) || !is_int($entry['inode'] ?? null)) {
                return ['ok' => false, 'warning' => 'Previous Delete journal is invalid; data was kept.'];
            }
            $originalPath = rtrim($stageParent, '/\\') . DIRECTORY_SEPARATOR . $entry['path'];
            $originalStat = @lstat($originalPath);
            if (!is_array($originalStat)
                || (int) ($originalStat['dev'] ?? -1) !== $entry['device']
                || (int) ($originalStat['ino'] ?? -1) !== $entry['inode']) {
                return ['ok' => false, 'warning' => 'Previous Delete state is ambiguous; data was kept for manual recovery.'];
            }
        }
        return cmsDeleteRemoveJournal($stageParent)
            ? ['ok' => true, 'warning' => '']
            : ['ok' => false, 'warning' => 'Delete journal cleanup remains pending.'];
    }
    if (!$hasStage && $recordedStageDevice === null && $recordedStageInode === null) {
        foreach ($entries as $entry) {
            if (!is_array($entry) || !is_string($entry['path'] ?? null)) {
                return ['ok' => false, 'warning' => 'Previous Delete journal is invalid; data was kept.'];
            }
            $originalPath = rtrim($stageParent, '/\\') . DIRECTORY_SEPARATOR . $entry['path'];
            if (!file_exists($originalPath) && !is_link($originalPath)) {
                return ['ok' => false, 'warning' => 'Previous Delete state is ambiguous; data was kept for manual recovery.'];
            }
        }
        return cmsDeleteRemoveJournal($stageParent)
            ? ['ok' => true, 'warning' => '']
            : ['ok' => false, 'warning' => 'Delete journal cleanup remains pending.'];
    }

    $stagedByKey = [];
    foreach ($entries as $key => $entry) {
        if (!is_string($key)
            || preg_match('/^[a-z0-9_-]{1,32}$/iD', $key) !== 1
            || !is_array($entry)
            || !is_string($entry['path'] ?? null)
            || cmsDeleteRelativeResourcePath(rtrim($stageParent, '/\\') . DIRECTORY_SEPARATOR . $entry['path'], $stageParent) !== $entry['path']
            || !is_int($entry['device'] ?? null)
            || !is_int($entry['inode'] ?? null)) {
            return ['ok' => false, 'warning' => 'Previous Delete journal is invalid; staged data was kept.'];
        }
        $stagedPath = $stageDir . DIRECTORY_SEPARATOR . $key;
        $originalPath = rtrim($stageParent, '/\\') . DIRECTORY_SEPARATOR . $entry['path'];
        $stagedExists = file_exists($stagedPath) || is_link($stagedPath);
        $originalExists = file_exists($originalPath) || is_link($originalPath);
        $stagedStat = $stagedExists ? @lstat($stagedPath) : false;
        $originalStat = $originalExists ? @lstat($originalPath) : false;
        if ($stagedExists && (!is_array($stagedStat)
            || (int) ($stagedStat['dev'] ?? -1) !== $entry['device']
            || (int) ($stagedStat['ino'] ?? -1) !== $entry['inode'])) {
            return ['ok' => false, 'warning' => 'Previous Delete stage changed; staged data was kept.'];
        }
        if ($originalExists && (!is_array($originalStat)
            || (int) ($originalStat['dev'] ?? -1) !== $entry['device']
            || (int) ($originalStat['ino'] ?? -1) !== $entry['inode'])) {
            return ['ok' => false, 'warning' => 'Previous Delete target changed; staged data was kept.'];
        }
        if ($journal['committed'] && $stagedExists && $originalExists) {
            return ['ok' => false, 'warning' => 'Committed Delete target reappeared; staged data was kept for manual recovery.'];
        }
        if (!$stagedExists && !$originalExists) {
            if ($journal['committed']) {
                continue;
            }
            return ['ok' => false, 'warning' => 'Previous Delete state is ambiguous; staged data was kept.'];
        }
        $stagedByKey[$key] = ['staged' => $stagedExists, 'originalPath' => $originalPath, 'stagedPath' => $stagedPath];
    }

    if ($journal['committed']) {
        foreach ($stagedByKey as $item) {
            if ($item['staged'] && !cmsDeletePathRecursive($item['stagedPath'])) {
                return ['ok' => false, 'warning' => 'Delete committed, but private staging cleanup remains pending.'];
            }
        }
        if (is_dir($stageDir) && !@rmdir($stageDir)) {
            return ['ok' => false, 'warning' => 'Delete committed, but private staging cleanup remains pending.'];
        }
        return cmsDeleteRemoveJournal($stageParent)
            ? ['ok' => true, 'warning' => '']
            : ['ok' => false, 'warning' => 'Delete completed, but journal cleanup remains pending.'];
    }

    foreach (array_reverse($stagedByKey, true) as $item) {
        if ($item['staged'] && !cmsDeleteMovePath($item['stagedPath'], $item['originalPath'])) {
            return ['ok' => false, 'warning' => 'Interrupted Delete rollback is incomplete; staged data was kept.'];
        }
    }
    if (is_dir($stageDir) && !@rmdir($stageDir)) {
        return ['ok' => false, 'warning' => 'Interrupted Delete restored resources, but staging cleanup remains pending.'];
    }
    return cmsDeleteRemoveJournal($stageParent)
        ? ['ok' => true, 'warning' => '']
        : ['ok' => false, 'warning' => 'Interrupted Delete restored resources, but journal cleanup remains pending.'];
}

function cmsDeleteStageAndRemove(array $paths, string $stageParent): array
{
    $recovery = cmsDeleteRecoverStagedResources($stageParent);
    if (!$recovery['ok']) {
        return ['ok' => false, 'error' => $recovery['warning']];
    }
    $existingPaths = [];
    foreach ($paths as $key => $path) {
        if (!is_string($key) || preg_match('/^[a-z0-9_-]+$/iD', $key) !== 1
            || !is_string($path) || $path === '') {
            return ['ok' => false, 'error' => 'Invalid delete resources.'];
        }
        if (!file_exists($path) && !is_link($path)) {
            continue;
        }
        if (is_dir($path) && PoffFilesystemPathPolicy::containsNodeBoundaryBelow(
            $path,
            class_exists('PoffConfig') ? PoffConfig::MAX_FOLDER_TREE_ITEMS : 5000,
            class_exists('PoffConfig') ? PoffConfig::MAX_FOLDER_TREE_DEPTH : 24
        )) {
            return ['ok' => false, 'error' => 'A folder containing an independently owned Node cannot be deleted.'];
        }
        if (!cmsDeletePathWithinLimits($path)) {
            return ['ok' => false, 'error' => 'Delete resources exceed safe limits.'];
        }
        $existingPaths[$key] = $path;
    }
    if ($existingPaths === []) {
        return ['ok' => false, 'error' => 'Delete resources not found.'];
    }

    try {
        $stageName = '.poff-delete-' . bin2hex(random_bytes(8));
    } catch (Throwable) {
        return ['ok' => false, 'error' => 'Could not create private delete staging.'];
    }
    $stageDir = rtrim($stageParent, '/\\') . DIRECTORY_SEPARATOR . $stageName;
    $journalEntries = [];
    foreach ($existingPaths as $key => $path) {
        $relative = cmsDeleteRelativeResourcePath($path, $stageParent);
        $stat = @lstat($path);
        if ($relative === null || !is_array($stat)) {
            return ['ok' => false, 'error' => 'Delete resources are not safely contained by their Parentfolder.'];
        }
        $journalEntries[$key] = [
            'path' => $relative,
            'device' => (int) ($stat['dev'] ?? -1),
            'inode' => (int) ($stat['ino'] ?? -1),
        ];
    }
    $journal = [
        'schemaVersion' => 1,
        'stageName' => $stageName,
        'stageDevice' => null,
        'stageInode' => null,
        'committed' => false,
        'entries' => $journalEntries,
    ];
    if (!cmsDeleteWriteJournal($stageParent, $journal)) {
        return ['ok' => false, 'error' => 'Could not safely journal Delete staging.'];
    }
    if (!@mkdir($stageDir, 0700)) {
        cmsDeleteRemoveJournal($stageParent);
        return ['ok' => false, 'error' => 'Could not create private delete staging.'];
    }
    $stageStat = @lstat($stageDir);
    if (!is_array($stageStat)
        || (($stageStat['mode'] ?? 0) & 0170000) !== 0040000) {
        @rmdir($stageDir);
        cmsDeleteRemoveJournal($stageParent);
        return ['ok' => false, 'error' => 'Could not verify private delete staging.'];
    }
    $journal['stageDevice'] = (int) ($stageStat['dev'] ?? -1);
    $journal['stageInode'] = (int) ($stageStat['ino'] ?? -1);
    if (!cmsDeleteWriteJournal($stageParent, $journal)) {
        @rmdir($stageDir);
        cmsDeleteRemoveJournal($stageParent);
        return ['ok' => false, 'error' => 'Could not safely record Delete staging identity.'];
    }

    $moved = [];
    foreach ($existingPaths as $key => $path) {
        $stagedPath = $stageDir . DIRECTORY_SEPARATOR . $key;
        if (!cmsDeleteMovePath($path, $stagedPath)) {
            $rollback = cmsDeleteRecoverStagedResources($stageParent);
            return [
                'ok' => false,
                'error' => ($rollback['ok'] ?? false)
                    ? 'Could not stage delete resources; original Works were restored.'
                    : 'Delete staging failed and rollback was incomplete.',
            ];
        }
        $moved[$key] = $stagedPath;
        $afterMove = $GLOBALS['__poff_delete_after_move'] ?? null;
        if (is_callable($afterMove)) {
            $afterMove($key, $stagedPath);
        }
    }

    $journal['committed'] = true;
    if (!cmsDeleteWriteJournal($stageParent, $journal)) {
        $rollback = cmsDeleteRecoverStagedResources($stageParent);
        return [
            'ok' => false,
            'error' => ($rollback['ok'] ?? false)
                ? 'Could not commit Delete journal; original Works were restored.'
                : 'Delete commit failed and rollback was incomplete.',
        ];
    }
    $afterCommit = $GLOBALS['__poff_delete_after_commit'] ?? null;
    if (is_callable($afterCommit)) {
        $afterCommit($stageDir);
    }

    $cleanupComplete = true;
    foreach ($moved as $stagedPath) {
        if (!cmsDeletePathRecursive($stagedPath)) {
            $cleanupComplete = false;
        }
    }
    if ($cleanupComplete && !@rmdir($stageDir)) {
        $cleanupComplete = false;
    }
    if ($cleanupComplete && !cmsDeleteRemoveJournal($stageParent)) {
        $cleanupComplete = false;
    }

    return [
        'ok' => true,
        'cleanupPending' => !$cleanupComplete,
    ];
}

/** Serialize reference resolution and removal with moves and other Node mutations. */
function cmsDeleteRemoteTreeReference(string $rootDir, string $relativePath, bool $nodeMutationLockHeld = false): ?array
{
    if ($nodeMutationLockHeld) {
        return cmsDeleteRemoteTreeReferenceUnlocked($rootDir, $relativePath);
    }

    if (!is_array(cmsResolveConfiguredRemoteTreeReference($rootDir, $relativePath))) {
        return null;
    }

    try {
        return PoffConfig::withNodeMutationLock(
            $rootDir,
            static fn(): ?array => cmsDeleteRemoteTreeReferenceUnlocked($rootDir, $relativePath)
        );
    } catch (RuntimeException) {
        return [
            'deleted' => [],
            'errors' => ['Could not acquire the Node mutation lock.'],
        ];
    }
}

/** Remove one remote edge from its owning Parentfolder without touching its origin. */
function cmsDeleteRemoteTreeReferenceUnlocked(string $rootDir, string $relativePath): ?array
{
    $trimmedPath = cmsNormalizeRelativeViewerPath($relativePath);
    if ($trimmedPath === '' || cmsIsVirtualLayoutPath($trimmedPath)) {
        return null;
    }

    $reference = cmsResolveConfiguredRemoteTreeReference($rootDir, $trimmedPath);
    if (!is_array($reference)) {
        return null;
    }

    $configured = $reference['configured'];
    $parent = $reference['parent'];
    $referencePath = (string) $reference['referencePath'];
    $remoteNodeId = (string) $reference['remoteNodeId'];
    $remoteWorkId = (string) $reference['remoteWorkId'];
    $hasStableReference = (bool) $reference['hasStableReference'];
    $hasStableNodeReference = (bool) ($reference['hasStableNodeReference'] ?? false);
    $name = trim((string) ($configured['name'] ?? ''));
    $type = ($configured['type'] ?? '') === 'folder' ? 'folder' : 'file';
    if ($name === '') {
        return null;
    }

    $update = PoffConfig::updateFolderConfig(
        (string) $parent['dir'],
        static function (array $config) use ($name, $remoteNodeId, $remoteWorkId, $hasStableReference, $hasStableNodeReference, $rootDir, $trimmedPath, $referencePath): array {
            if (cmsResolvePhysicalTarget($rootDir, $trimmedPath) !== null) {
                return ['config' => $config, 'error' => 'A local Work now occupies this reference path.'];
            }

            $tree = is_array($config['tree'] ?? null) ? $config['tree'] : [];
            foreach ($tree as $index => $item) {
                if (!is_array($item) || (string) ($item['name'] ?? '') !== $name) {
                    continue;
                }

                $currentNodeId = PoffNodeIdentity::normalizeId($item['remoteNodeId'] ?? null);
                $currentWorkId = PoffConfig::normalizeWorkId($item['remoteWorkId'] ?? null);
                $currentPath = cmsNormalizeRelativeViewerPath((string) ($item['path'] ?? $item['relativePath'] ?? $item['name'] ?? ''));
                $sameReference = $currentPath === $referencePath && ($hasStableReference
                    ? $currentNodeId === $remoteNodeId && $currentWorkId === $remoteWorkId
                    : ($hasStableNodeReference
                        ? ($item['externalNode'] ?? false) === true && $currentNodeId === $remoteNodeId
                        : ($item['externalWork'] ?? false) === true));
                if (!$sameReference) {
                    continue;
                }

                array_splice($tree, (int) $index, 1);
                $config['tree'] = array_values($tree);
                $config['treeHash'] = hash('sha256', json_encode($config['tree']));
                $config['updatedAt'] = date('c');
                return ['config' => $config, 'error' => null];
            }

            return ['config' => $config, 'error' => 'Remote reference changed before it could be unmounted.'];
        }
    );

    if (($update['error'] ?? null) !== null) {
        return ['deleted' => [], 'errors' => [(string) $update['error']]];
    }

    return [
        'deleted' => [[
            'name' => $name,
            'path' => $trimmedPath,
            'type' => $type,
        ]],
        'unmounted' => true,
        'errors' => [],
        'refreshDir' => (string) $parent['dir'],
        'remoteNodeId' => $remoteNodeId !== '' ? $remoteNodeId : null,
        'remoteWorkId' => $remoteWorkId !== '' ? $remoteWorkId : null,
    ];
}

function cmsDeleteTarget(
    string $rootDir,
    string $relativePath,
    bool $unmountOnly = false,
    bool $nodeMutationLockHeld = false
): array
{
    $rootReal = realpath($rootDir);
    if ($rootReal === false) {
        return [
            'deleted' => [],
            'errors' => ['Workspace root unavailable.'],
        ];
    }

    $unmountedReference = cmsDeleteRemoteTreeReference($rootReal, $relativePath, $nodeMutationLockHeld);
    if (is_array($unmountedReference)) {
        return $unmountedReference;
    }
    if ($unmountOnly) {
        return [
            'deleted' => [],
            'errors' => ['Remote reference is no longer available to unmount.'],
        ];
    }

    $target = cmsResolveTarget($rootReal, $relativePath);
    if ($target === null) {
        return [
            'deleted' => [],
            'errors' => ['Invalid delete target.'],
        ];
    }
    if (($target['type'] ?? '') === 'layout') {
        return [
            'deleted' => [],
            'errors' => ['Delete is not supported for layout targets.'],
        ];
    }

    $deleted = [];
    $refreshDir = null;

    if (($target['type'] ?? '') === 'file') {
        $targetPath = (string) ($target['path'] ?? '');
        $targetDir = (string) ($target['dir'] ?? '');
        $targetFile = (string) ($target['file'] ?? '');
        if ($targetPath === '' || $targetDir === '' || $targetFile === '') {
            return [
                'deleted' => [],
                'errors' => ['Invalid delete target.'],
            ];
        }
        if (!is_file($targetPath) && !is_link($targetPath)) {
            return [
                'deleted' => [],
                'errors' => ['Delete target not found.'],
            ];
        }
        if (is_link($targetDir . DIRECTORY_SEPARATOR . '.works')) {
            return [
                'deleted' => [],
                'errors' => ['Refusing to delete Work metadata through a linked sidecar directory.'],
            ];
        }
        $stagedDelete = cmsDeleteStageAndRemove([
            'content' => $targetPath,
            'metadata' => PoffConfig::fileConfigPath($targetDir, $targetFile),
            'layout' => PoffConfig::fileLayoutDir($targetDir, $targetFile),
        ], $targetDir);
        if (($stagedDelete['ok'] ?? false) !== true) {
            return [
                'deleted' => [],
                'errors' => [(string) ($stagedDelete['error'] ?? 'Failed to delete file.')],
            ];
        }

        $deleted[] = [
            'name' => $targetFile,
            'path' => trim((string) $relativePath, "/\\"),
            'type' => 'file',
        ];
        $refreshDir = $targetDir;

        if (($stagedDelete['cleanupPending'] ?? false) === true) {
            $warnings[] = 'Deleted Work has private staging residue that requires operator cleanup.';
        }
    } elseif (($target['type'] ?? '') === 'folder') {
        $targetDir = (string) ($target['dir'] ?? '');
        if ($targetDir === '' || !is_dir($targetDir)) {
            return [
                'deleted' => [],
                'errors' => ['Delete target not found.'],
            ];
        }
        if ($targetDir === $rootReal) {
            return [
                'deleted' => [],
                'errors' => ['Cannot delete the workspace root folder.'],
            ];
        }
        $stagedDelete = cmsDeleteStageAndRemove(['folder' => $targetDir], dirname($targetDir));
        if (($stagedDelete['ok'] ?? false) !== true) {
            return [
                'deleted' => [],
                'errors' => [(string) ($stagedDelete['error'] ?? 'Failed to delete folder.')],
            ];
        }

        $deleted[] = [
            'name' => basename($targetDir),
            'path' => trim((string) $relativePath, "/\\"),
            'type' => 'folder',
        ];
        $refreshDir = dirname($targetDir);
        if ($refreshDir === '.' || $refreshDir === '') {
            $refreshDir = $rootReal;
        }
        if (($stagedDelete['cleanupPending'] ?? false) === true) {
            $warnings[] = 'Deleted Folder Work has private staging residue that requires operator cleanup.';
        }
    } else {
        return [
            'deleted' => [],
            'errors' => ['Unsupported delete target.'],
        ];
    }

    return [
        'deleted' => $deleted,
        'errors' => [],
        'warnings' => $warnings ?? [],
        'refreshDir' => $refreshDir,
    ];
}
