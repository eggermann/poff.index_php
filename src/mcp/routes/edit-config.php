<?php
declare(strict_types=1);

require_once __DIR__ . '/../../includes/edit-mode.php';
require_once __DIR__ . '/../helpers.php';
require_once __DIR__ . '/edit-config/payload.php';
require_once __DIR__ . '/edit-config/apply.php';

function mcpSaveEditConfigWithSnapshot(string $rootDir, string $path, array $targetSnapshot, array $payload): array
{
    try {
        $writeState = PoffConfig::withNodeMutationLock($rootDir, static function () use (
            $rootDir,
            $path,
            $targetSnapshot,
            $payload
        ): array {
            $currentAccess = mcpEditorAccessState($rootDir, $path);
            if (!$currentAccess['allowed']) {
                return ['access' => $currentAccess];
            }
            if (!mcpFolderMutationTargetMatchesSnapshot($rootDir, $path, $targetSnapshot)) {
                return [
                    'staleTarget' => true,
                    'error' => 'Folder Work moved or changed before its configuration could be saved.',
                ];
            }

            $currentDir = mcpResolveDirectoryInsideRoot($rootDir, $path);
            if (!is_string($currentDir)) {
                return ['staleTarget' => true, 'error' => 'Folder Work is no longer available.'];
            }
            $layoutDirectories = [PoffConfig::folderLayoutDir($currentDir)];
            $originalDirectory = null;
            if (($payload['originalLayoutTarget'] ?? '') !== ''
                && (($payload['originalLayoutTemplateProvided'] ?? false)
                    || ($payload['originalLayoutCssProvided'] ?? false)
                    || ($payload['originalLayoutJsProvided'] ?? false))) {
                $originalDirectory = PoffConfig::resolveOriginalLayoutDirectory((string) $payload['originalLayoutTarget'], $rootDir);
                if ($originalDirectory === null) {
                    return ['error' => 'Invalid layout source path.'];
                }
                $layoutDirectories[] = $originalDirectory;
            }
            $layoutSnapshot = PoffConfig::snapshotManagedLayoutDirectories($layoutDirectories);
            if ($layoutSnapshot === false) {
                return ['error' => 'Could not safely snapshot layout files before configuration save.'];
            }
            $workId = trim((string) ($targetSnapshot['workId'] ?? ''));
            if ($workId === '') {
                $currentConfig = PoffConfig::ensure($currentDir);
                $workId = trim((string) ($currentConfig['id'] ?? ''));
            }
            if ($workId === '') {
                return ['error' => 'Could not establish a stable Folder Work identity before configuration save.'];
            }
            $transactionId = PoffLayoutMutationRecovery::begin(
                $rootDir,
                $layoutSnapshot,
                PoffConfig::configPath($currentDir),
                $workId
            );
            if ($transactionId === '') {
                return ['error' => 'Could not safely prepare layout recovery before configuration save.'];
            }
            try {
                $result = PoffConfig::updateFolderConfig(
                    $currentDir,
                    static fn(array $config): array => mcpApplyEditConfigPayload($config, $payload, $currentDir, $originalDirectory),
                    PoffConfig::MAX_FOLDER_DIRECTORY_ENTRIES,
                    $transactionId === null
                        ? null
                        : static fn(string $configPath, array $updatedConfig): bool => PoffLayoutMutationRecovery::markCommitting(
                            $rootDir,
                            $transactionId,
                            $configPath,
                            $updatedConfig
                        )
                );
            } catch (Throwable $error) {
                $restored = $transactionId === null
                    ? PoffConfig::restoreManagedLayoutDirectories($layoutSnapshot)
                    : PoffLayoutMutationRecovery::recover($rootDir);
                return [
                    'error' => $restored
                        ? $error->getMessage()
                        : $error->getMessage() . ' Layout rollback was incomplete.',
                ];
            }
            if (($result['error'] ?? null) !== null) {
                $restored = $transactionId === null
                    ? PoffConfig::restoreManagedLayoutDirectories($layoutSnapshot)
                    : PoffLayoutMutationRecovery::recover($rootDir);
                if (!$restored) {
                    $result['error'] = (string) $result['error'] . ' Layout rollback was incomplete.';
                }
                return $result;
            }
            if (is_string($transactionId)
                && !PoffLayoutMutationRecovery::complete($rootDir, $transactionId)
                && !PoffLayoutMutationRecovery::recover($rootDir)) {
                $result['recoveryWarning'] = 'Work and layout were saved, but recovery journal cleanup failed.';
            }
            return $result;
        });
    } catch (Throwable $error) {
        return [
            'route' => 'edit-config',
            'allowed' => true,
            'error' => $error->getMessage(),
        ];
    }
    if (is_array($writeState['access'] ?? null) && !$writeState['access']['allowed']) {
        return array_merge(['route' => 'edit-config'], $writeState['access']);
    }
    if (!empty($writeState['staleTarget'])) {
        return [
            'route' => 'edit-config',
            'allowed' => true,
            'saved' => false,
            'staleTarget' => true,
            'error' => (string) ($writeState['error'] ?? 'Folder Work moved or changed.'),
        ];
    }
    if (($writeState['error'] ?? null) !== null) {
        return [
            'route' => 'edit-config',
            'allowed' => true,
            'error' => $writeState['error'],
        ];
    }

    return [
        'route' => 'edit-config',
        'allowed' => true,
        'saved' => true,
        'warning' => $writeState['recoveryWarning'] ?? null,
        'config' => $writeState['config'],
    ];
}

function handleEditConfig(array $opts): array
{
    $rootDir = $opts['rootDir'];
    $path = $opts['path'] ?? '';
    $access = mcpEditorAccessState($rootDir, (string) $path);

    if (!class_exists('PoffConfig')) {
        return [
            'route' => 'edit-config',
            'allowed' => true,
            'error' => 'PoffConfig unavailable.',
        ];
    }

    $targetDir = mcpResolveDirectoryInsideRoot($rootDir, (string) $path);
    if ($targetDir === null) {
        return [
            'route' => 'edit-config',
            'allowed' => true,
            'error' => 'Invalid folder path.',
        ];
    }

    $allowed = cmsEditModeAllowedForDirectory($targetDir, $rootDir);
    if (!$allowed) {
        return [
            'route' => 'edit-config',
            'allowed' => false,
            'error' => 'Edit mode not enabled.',
            'auth' => cmsBuildEditorAuthView($rootDir, false),
        ];
    }
    if (!$access['allowed']) {
        return array_merge(['route' => 'edit-config'], $access);
    }

    $method = strtoupper((string) ($opts['method'] ?? 'GET'));
    if ($method === 'POST') {
        $data = is_array($opts['input'] ?? null) ? $opts['input'] : [];
        $payload = mcpParseEditConfigPayload($data);
        $targetSnapshot = mcpFolderMutationTargetSnapshot($rootDir, (string) $path);
        if (!is_array($targetSnapshot)) {
            return [
                'route' => 'edit-config',
                'allowed' => true,
                'saved' => false,
                'staleTarget' => true,
                'error' => 'Folder Work changed or could not be verified.',
            ];
        }
        return mcpSaveEditConfigWithSnapshot($rootDir, (string) $path, $targetSnapshot, $payload);
    }

    $config = PoffConfig::read($targetDir, PoffConfig::MAX_FOLDER_DIRECTORY_ENTRIES);
    return [
        'route' => 'edit-config',
        'allowed' => true,
        'config' => $config,
        'auth' => cmsBuildEditorAuthView($rootDir, true),
    ];
}
