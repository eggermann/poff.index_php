<?php
/**
 * Reset helpers for edit actions.
 */

require_once __DIR__ . '/../utils.php';
require_once __DIR__ . '/../../PoffConfig.php';
require_once __DIR__ . '/delete.php';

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

    $layoutDir = PoffConfig::folderLayoutDir($targetDir);
    if (is_dir($layoutDir) && !cmsDeletePathRecursive($layoutDir)) {
        return [
            'reset' => [],
            'errors' => ['Failed to remove the local .layout override.'],
        ];
    }

    $defaultWork = Worktype::definition('folder');
    $update = PoffConfig::updateFolderConfig(
        $targetDir,
        static function (array $config) use ($defaultWork): array {
            $config['work'] = $defaultWork;
            $config['updatedAt'] = date('c');
            return ['config' => $config, 'error' => null];
        }
    );
    if (($update['error'] ?? null) !== null) {
        return [
            'reset' => [],
            'errors' => ['Failed to write config file safely.'],
        ];
    }
    $config = is_array($update['config'] ?? null) ? $update['config'] : [];

    return [
        'reset' => [
            [
                'name' => '.layout',
                'path' => trim((string) $relativePath, "/\\") === '' ? '.layout' : trim((string) $relativePath, "/\\") . '/.layout',
                'type' => 'layout',
            ],
        ],
        'errors' => [],
        'config' => $config,
    ];
}
