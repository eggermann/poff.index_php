<?php

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/../src/includes/functions.php';
require_once __DIR__ . '/../src/includes/MediaType.php';
require_once __DIR__ . '/../src/includes/Worktype.php';
require_once __DIR__ . '/../src/includes/PoffConfig.php';
require_once __DIR__ . '/../src/includes/viewer/utils.php';
require_once __DIR__ . '/../src/includes/viewer/edit/delete.php';
require_once __DIR__ . '/../src/includes/viewer/edit/reset.php';
require_once __DIR__ . '/../src/includes/viewer/edit/action/dispatch.php';
require_once __DIR__ . '/../src/includes/viewer/edit/action/save-action.php';
require_once __DIR__ . '/../src/includes/viewer/edit/action/reset-action.php';

$targetDir = $argv[1] ?? '';
$relativePath = $argv[2] ?? '';
$mode = $argv[3] ?? '';

if ($targetDir === '') {
    fwrite(STDERR, "Usage: php_reset_folder.php <targetDir> <relativePath>\n");
    exit(1);
}

if ($mode === 'fail-config-write') {
    $GLOBALS['__poff_config_json_writer'] = static fn(string $path, string $contents): int => max(0, strlen($contents) - 1);
}

if ($mode === 'fail-layout-cleanup') {
    $GLOBALS['__poff_reset_layout_cleanup'] = static fn(string $path): bool => false;
}

if ($mode === 'crash-after-stage') {
    $GLOBALS['__poff_reset_after_stage'] = static function (): void {
        exit(73);
    };
}

if ($mode === 'recover-only') {
    echo json_encode(cmsResetFolderRecoverStagedLayouts($targetDir), JSON_UNESCAPED_SLASHES);
    exit(0);
}

if ($mode === 'change-config') {
    $updated = PoffConfig::updateFolderConfig($targetDir, static function (array $config): array {
        $config['title'] = 'Changed after interrupted reset';
        return ['config' => $config, 'error' => null];
    });
    echo json_encode($updated, JSON_UNESCAPED_SLASHES);
    exit(0);
}

if ($mode === 'stale-action') {
    $oldTargetDir = $targetDir . DIRECTORY_SEPARATOR . $relativePath;
    $oldConfig = PoffConfig::ensure($oldTargetDir);
    $oldLayout = PoffConfig::folderLayoutDir($oldTargetDir);
    mkdir($oldLayout, 0755, true);
    file_put_contents($oldLayout . DIRECTORY_SEPARATOR . 'template.hbs', 'original layout');
    rename($oldTargetDir, $targetDir . DIRECTORY_SEPARATOR . 'moved-folder');

    mkdir($oldTargetDir, 0755, true);
    $replacementConfig = PoffConfig::ensure($oldTargetDir);
    $replacementLayout = PoffConfig::folderLayoutDir($oldTargetDir);
    mkdir($replacementLayout, 0755, true);
    file_put_contents($replacementLayout . DIRECTORY_SEPARATOR . 'template.hbs', 'replacement layout');
    $_SERVER['REQUEST_METHOD'] = 'POST';
    cmsHandleEditResetAction([
        'rootDir' => $targetDir,
        'path' => $relativePath,
        'targetType' => 'folder',
        'subjectType' => 'folder',
        'subjectRelativePath' => $relativePath,
        'targetDir' => $oldTargetDir,
        'config' => $oldConfig,
        'data' => ['workId' => (string) ($oldConfig['id'] ?? '')],
    ]);
    exit(1);
}

$result = cmsResetFolderTarget($targetDir, $relativePath);
echo json_encode($result, JSON_UNESCAPED_SLASHES);
