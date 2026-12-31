<?php
/**
 * Reset helpers for edit actions.
 */

require_once __DIR__ . '/../utils.php';
require_once __DIR__ . '/../../PoffConfig.php';
require_once __DIR__ . '/delete.php';

function cmsResetFolderReadTransactionState(string $targetDir): ?array
{
    $configPath = PoffConfig::configPath($targetDir);
    if (is_link($configPath)) {
        return null;
    }
    if (!file_exists($configPath)) {
        return ['exists' => false, 'hash' => '', 'config' => []];
    }

    $stream = @fopen($configPath, 'rb');
    if (!is_resource($stream)) {
        return null;
    }
    try {
        $stat = fstat($stream);
        if (!is_array($stat)
            || (($stat['mode'] ?? 0) & 0170000) !== 0100000
            || (int) ($stat['size'] ?? 0) > PoffConfig::MAX_FOLDER_CONFIG_BYTES) {
            return null;
        }
        $contents = stream_get_contents($stream, PoffConfig::MAX_FOLDER_CONFIG_BYTES + 1);
    } finally {
        fclose($stream);
    }
    if (!is_string($contents) || strlen($contents) > PoffConfig::MAX_FOLDER_CONFIG_BYTES) {
        return null;
    }
    $config = json_decode($contents, true);
    if (!is_array($config)) {
        return null;
    }

    return ['exists' => true, 'hash' => hash('sha256', $contents), 'config' => $config];
}

function cmsResetFolderPersistJournal(string $targetDir, string $token, array $journal): bool
{
    if (preg_match('/^[a-f0-9]{16}$/D', $token) !== 1) {
        return false;
    }
    $journalPath = $targetDir . DIRECTORY_SEPARATOR . '.poff-reset-layout.journal.json';
    if (file_exists($journalPath) || is_link($journalPath)) {
        return false;
    }
    $encoded = json_encode($journal, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    if (!is_string($encoded) || strlen($encoded) > 4096) {
        return false;
    }
    $temporaryPath = @tempnam($targetDir, '.poff-reset-journal-');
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

function cmsResetFolderRemoveJournal(string $journalPath): bool
{
    if (!file_exists($journalPath) && !is_link($journalPath)) {
        return true;
    }
    return !is_link($journalPath) && is_file($journalPath) && @unlink($journalPath);
}

function cmsResetFolderReadJournal(string $journalPath): ?array
{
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
            || (int) ($stat['size'] ?? 0) > 4096) {
            return null;
        }
        $contents = stream_get_contents($stream, 4097);
    } finally {
        fclose($stream);
    }
    if (!is_string($contents) || strlen($contents) > 4096) {
        return null;
    }
    $journal = json_decode($contents, true);
    return is_array($journal) ? $journal : null;
}

function cmsResetFolderCleanupStage(string $stagePath): bool
{
    $cleanup = $GLOBALS['__poff_reset_layout_cleanup'] ?? null;
    return is_callable($cleanup)
        ? $cleanup($stagePath) === true
        : cmsDeletePathRecursive($stagePath);
}

function cmsResetFolderRecoverStagedLayouts(string $targetDir): array
{
    $journalPath = $targetDir . DIRECTORY_SEPARATOR . '.poff-reset-layout.journal.json';
    if (!file_exists($journalPath) && !is_link($journalPath)) {
        return ['ok' => true, 'warnings' => []];
    }
    if (is_link($journalPath)) {
        return ['ok' => false, 'warnings' => ['A previous Folder Reset journal is unsafe; staged layout was kept.']];
    }

    $journal = cmsResetFolderReadJournal($journalPath);
    $stageName = is_array($journal) ? (string) ($journal['stageName'] ?? '') : '';
    $validJournal = is_array($journal)
        && ($journal['schemaVersion'] ?? null) === 1
        && preg_match('/^\.poff-reset-layout-[a-f0-9]{16}$/D', $stageName) === 1
        && PoffConfig::isNormalizedWorkId($journal['workId'] ?? null)
        && is_bool($journal['beforeExists'] ?? null)
        && is_string($journal['beforeHash'] ?? null)
        && ($journal['beforeHash'] === '' || preg_match('/^[a-f0-9]{64}$/D', $journal['beforeHash']) === 1)
        && is_string($journal['afterHash'] ?? null)
        && preg_match('/^[a-f0-9]{64}$/D', $journal['afterHash']) === 1
        && is_int($journal['stageDevice'] ?? null)
        && is_int($journal['stageInode'] ?? null);
    if (!$validJournal) {
        return ['ok' => false, 'warnings' => ['A previous Folder Reset journal is invalid; staged layout was kept.']];
    }

    $stagePath = $targetDir . DIRECTORY_SEPARATOR . $stageName;
    $layoutPath = PoffConfig::folderLayoutDir($targetDir);
    $state = cmsResetFolderReadTransactionState($targetDir);
    if ($state === null) {
        return ['ok' => false, 'warnings' => ['Could not verify a previous Folder Reset; staged layout was kept.']];
    }
    $currentId = trim((string) ($state['config']['id'] ?? ''));
    $sameWork = $currentId !== '' && hash_equals($journal['workId'], $currentId);
    $matchesBefore = $sameWork
        && $state['exists'] === $journal['beforeExists']
        && $state['hash'] === $journal['beforeHash'];
    $matchesAfter = $sameWork && $state['exists'] && $state['hash'] === $journal['afterHash'];
    $hasStage = file_exists($stagePath) || is_link($stagePath);
    $stageStat = $hasStage ? @lstat($stagePath) : false;
    $stageMatches = !$hasStage
        || (is_array($stageStat)
            && (int) ($stageStat['dev'] ?? -1) === $journal['stageDevice']
            && (int) ($stageStat['ino'] ?? -1) === $journal['stageInode']);
    if (!$stageMatches) {
        return ['ok' => false, 'warnings' => ['A previous Folder Reset stage changed; its data was kept for manual recovery.']];
    }

    if ($matchesBefore) {
        if ($hasStage && (file_exists($layoutPath) || is_link($layoutPath) || !cmsDeleteMovePath($stagePath, $layoutPath))) {
            return ['ok' => false, 'warnings' => ['A previous Folder Reset could not restore its staged layout; data was kept.']];
        }
        if (!cmsResetFolderRemoveJournal($journalPath)) {
            return ['ok' => false, 'warnings' => ['Restored layout, but previous Folder Reset journal cleanup remains pending.']];
        }
        return ['ok' => true, 'warnings' => []];
    }

    if ($matchesAfter) {
        if ($hasStage && !cmsResetFolderCleanupStage($stagePath)) {
            return ['ok' => false, 'warnings' => ['Reset metadata is committed, but staged layout cleanup remains pending.']];
        }
        if (!cmsResetFolderRemoveJournal($journalPath)) {
            return ['ok' => false, 'warnings' => ['Reset completed, but journal cleanup remains pending.']];
        }
        return ['ok' => true, 'warnings' => []];
    }

    if (!$hasStage) {
        if (!cmsResetFolderRemoveJournal($journalPath)) {
            return ['ok' => false, 'warnings' => ['Previous Folder Reset journal cleanup remains pending.']];
        }
        return ['ok' => true, 'warnings' => []];
    }
    return ['ok' => false, 'warnings' => ['A previous Folder Reset has an ambiguous state; staged layout was kept for manual recovery.']];
}

function cmsResetFolderTarget(string $rootDir, string $relativePath): array
{
    $rootReal = realpath($rootDir);
    if ($rootReal === false) {
        return [
            'reset' => [],
            'errors' => ['Workspace root unavailable.'],
        ];
    }

    $target = cmsResolveTarget($rootReal, $relativePath);
    if (
        is_array($target)
        && ($target['type'] ?? '') === 'layout'
        && ($target['subjectType'] ?? '') === 'folder'
    ) {
        $relativePath = (string) ($target['subjectRelativePath'] ?? '');
        $target = [
            'type' => 'folder',
            'dir' => $target['dir'] ?? '',
        ];
    }

    if ($target === null || ($target['type'] ?? '') !== 'folder') {
        return [
            'reset' => [],
            'errors' => ['Invalid reset target.'],
        ];
    }

    $targetDir = (string) ($target['dir'] ?? '');
    if ($targetDir === '' || !is_dir($targetDir)) {
        return [
            'reset' => [],
            'errors' => ['Reset target not found.'],
        ];
    }

    $recovery = cmsResetFolderRecoverStagedLayouts($targetDir);
    if (!$recovery['ok']) {
        return [
            'reset' => [],
            'errors' => ['A previous Folder Reset needs recovery before this Folder can be reset.'],
            'warnings' => $recovery['warnings'],
        ];
    }

    $layoutDir = PoffConfig::folderLayoutDir($targetDir);
    $stagedLayoutDir = '';
    $journalPath = '';

    $defaultWork = Worktype::definition('folder');
    try {
        $update = PoffConfig::updateFolderConfig(
            $targetDir,
            static function (array $config) use ($targetDir, $layoutDir, $defaultWork, &$stagedLayoutDir, &$journalPath): array {
                $hasLayout = file_exists($layoutDir) || is_link($layoutDir);
                if ($hasLayout && !cmsDeletePathWithinLimits($layoutDir)) {
                    return ['config' => $config, 'error' => 'The local .layout override exceeds the safe removal limits.'];
                }

                $nextConfig = $config;
                $nextConfig['work'] = $defaultWork;
                if (isset($config['work']['capabilities']['host'])) {
                    $nextConfig['work']['capabilities']['host'] = $config['work']['capabilities']['host'];
                }
                $nextConfig['updatedAt'] = date('c');
                if ($hasLayout) {
                    $state = cmsResetFolderReadTransactionState($targetDir);
                    $layoutStat = @lstat($layoutDir);
                    $encodedNext = json_encode($nextConfig, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
                    $workId = trim((string) ($config['id'] ?? ''));
                    if ($state === null
                        || $workId === ''
                        || trim((string) ($state['config']['id'] ?? '')) !== $workId
                        || !is_array($layoutStat)
                        || !is_string($encodedNext)
                        || strlen($encodedNext) > PoffConfig::MAX_FOLDER_CONFIG_BYTES) {
                        return ['config' => $config, 'error' => 'Could not safely prepare Folder Reset recovery.'];
                    }
                    try {
                        $token = bin2hex(random_bytes(8));
                    } catch (Throwable) {
                        return ['config' => $config, 'error' => 'Could not safely stage the local .layout override.'];
                    }
                    $stageName = '.poff-reset-layout-' . $token;
                    $stagedLayoutDir = $targetDir . DIRECTORY_SEPARATOR . $stageName;
                    $journalPath = $targetDir . DIRECTORY_SEPARATOR . '.poff-reset-layout.journal.json';
                    if (file_exists($stagedLayoutDir) || is_link($stagedLayoutDir)
                        || !cmsResetFolderPersistJournal($targetDir, $token, [
                            'schemaVersion' => 1,
                            'stageName' => $stageName,
                            'workId' => $workId,
                            'beforeExists' => $state['exists'],
                            'beforeHash' => $state['hash'],
                            'afterHash' => hash('sha256', $encodedNext),
                            'stageDevice' => (int) ($layoutStat['dev'] ?? -1),
                            'stageInode' => (int) ($layoutStat['ino'] ?? -1),
                        ])) {
                        $stagedLayoutDir = '';
                        $journalPath = '';
                        return ['config' => $config, 'error' => 'Could not safely journal Folder Reset.'];
                    }
                    if (!cmsDeleteMovePath($layoutDir, $stagedLayoutDir)) {
                        cmsResetFolderRemoveJournal($journalPath);
                        $stagedLayoutDir = '';
                        $journalPath = '';
                        return ['config' => $config, 'error' => 'Could not safely stage the local .layout override.'];
                    }
                    $afterStage = $GLOBALS['__poff_reset_after_stage'] ?? null;
                    if (is_callable($afterStage)) {
                        $afterStage($stagedLayoutDir, $journalPath);
                    }
                }
                return ['config' => $nextConfig, 'error' => null];
            }
        );
    } catch (Throwable) {
        $update = ['error' => 'Could not update Folder Work metadata.'];
    }
    if (($update['error'] ?? null) !== null) {
        $restored = $stagedLayoutDir === '' || cmsDeleteMovePath($stagedLayoutDir, $layoutDir);
        $journalRemoved = $journalPath === '' || ($restored && cmsResetFolderRemoveJournal($journalPath));
        return [
            'reset' => [],
            'errors' => [$restored && $journalRemoved
                ? 'Failed to write config file safely; original layout was restored.'
                : 'Failed to write config file safely; layout rollback or recovery journal cleanup was incomplete.'],
        ];
    }
    $config = is_array($update['config'] ?? null) ? $update['config'] : [];
    $warnings = [];
    $cleanupComplete = $stagedLayoutDir === ''
        || cmsResetFolderCleanupStage($stagedLayoutDir);
    if ($cleanupComplete && $journalPath !== '' && !cmsResetFolderRemoveJournal($journalPath)) {
        $cleanupComplete = false;
    }
    if (!$cleanupComplete) {
        $warnings[] = 'Reset completed, but temporary layout cleanup remains pending.';
    }

    return [
        'reset' => [
            [
                'name' => '.layout',
                'path' => trim((string) $relativePath, "/\\") === '' ? '.layout' : trim((string) $relativePath, "/\\") . '/.layout',
                'type' => 'layout',
            ],
        ],
        'warnings' => $warnings,
        'errors' => [],
        'config' => $config,
    ];
}
