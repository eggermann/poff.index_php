<?php
declare(strict_types=1);

require_once __DIR__ . '/../src/includes/PoffConfig.php';
require_once __DIR__ . '/../src/includes/viewer/utils.php';
require_once __DIR__ . '/../src/includes/viewer/edit/action/context.php';
require_once __DIR__ . '/../src/mcp/helpers.php';

$root = sys_get_temp_dir() . '/poff-work-mutation-identity-' . bin2hex(random_bytes(6));
mkdir($root, 0700);
mkdir($root . '/.works', 0700);
$checks = [];
$check = static function (string $name, bool $result) use (&$checks): void {
    if (!$result) {
        throw new RuntimeException($name);
    }
    $checks[] = $name;
};

try {
    foreach (['file' => 'note.txt', 'folder' => 'collection'] as $type => $relativePath) {
        $path = $root . '/' . $relativePath;
        $isFile = $type === 'file';
        $create = static function () use ($path, $isFile): void {
            if ($isFile) {
                file_put_contents($path, 'Work content');
            } else {
                mkdir($path, 0700);
            }
        };
        $create();
        $configPath = $isFile ? PoffConfig::fileConfigPath($root, $relativePath) : PoffConfig::configPath($path);
        $capture = $isFile ? 'mcpFileMutationTargetSnapshot' : 'mcpFolderMutationTargetSnapshot';
        $matches = $isFile ? 'mcpFileMutationTargetMatchesSnapshot' : 'mcpFolderMutationTargetMatchesSnapshot';
        $unassigned = $capture($root, $relativePath);
        $check($type . ' captures missing Work ID without persisting it', $unassigned['workId'] === '' && !file_exists($configPath));

        $id = 'poff_original_' . $type;
        $config = json_encode(['id' => $id], JSON_THROW_ON_ERROR);
        file_put_contents($configPath, $config);
        $snapshot = $capture($root, $relativePath);
        $viewer = cmsEditActionContextTargetIdentity(cmsResolveTarget($root, $relativePath));
        $physical = array_diff_key($snapshot, ['workId' => true]);
        $check($type . ' uses the same physical identity as the viewer', array_intersect_key($viewer, $physical) === $physical);
        $check($type . ' matches the original', $snapshot['workId'] === $id && $matches($root, $relativePath, $snapshot));
        $check($type . ' can establish a previously missing Work ID', $matches($root, $relativePath, $unassigned));

        file_put_contents($configPath, json_encode(['id' => 'poff_changed_' . $type], JSON_THROW_ON_ERROR));
        $check($type . ' rejects a changed Work ID', !$matches($root, $relativePath, $snapshot));

        rename($configPath, $configPath . '.retained');
        symlink($configPath . '.retained', $configPath);
        $check($type . ' refuses linked metadata', $capture($root, $relativePath) === null);
        unlink($configPath);
        rename($configPath . '.retained', $configPath);

        rename($path, $path . '.retained');
        $create();
        file_put_contents($configPath, $config);
        $replacement = $capture($root, $relativePath);
        $check($type . ' rejects a replacement with the same Work ID',
            $replacement['workId'] === $id && !$matches($root, $relativePath, $snapshot));
        $check($type . ' requires the expected physical type',
            PoffFilesystemPathPolicy::captureIdentity($path, $isFile ? 'folder' : 'file') === null);
    }

    echo json_encode(['checks' => $checks], JSON_THROW_ON_ERROR);
} finally {
    $entries = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($entries as $entry) {
        if ($entry->isDir() && !$entry->isLink()) {
            rmdir($entry->getPathname());
        } else {
            unlink($entry->getPathname());
        }
    }
    rmdir($root);
}
