<?php

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/../src/includes/functions.php';
require_once __DIR__ . '/../src/includes/MediaType.php';
require_once __DIR__ . '/../src/includes/Worktype.php';
require_once __DIR__ . '/../src/includes/PoffConfig.php';
require_once __DIR__ . '/../src/includes/viewer/utils.php';
require_once __DIR__ . '/../src/includes/viewer/edit.php';

$parentDir = rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR)
    . DIRECTORY_SEPARATOR
    . 'poff-folder-visibility-' . bin2hex(random_bytes(6));
if (!mkdir($parentDir, 0700, true)) {
    fwrite(STDERR, "Could not create folder visibility fixture.\n");
    exit(1);
}

try {
    mkdir($parentDir . DIRECTORY_SEPARATOR . 'work-folder', 0700);
    mkdir($parentDir . DIRECTORY_SEPARATOR . 'sibling', 0700);
    file_put_contents(PoffConfig::configPath($parentDir), json_encode([
        'folderName' => 'visibility-parent',
        'slug' => 'visibility-parent',
        'tree' => [
            ['name' => 'work-folder', 'type' => 'folder', 'visible' => true],
            ['name' => 'sibling', 'type' => 'folder', 'visible' => true],
        ],
        'operatorExtension' => ['preserve' => 'this'],
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

    cmsSetFolderVisibleState($parentDir, 'work-folder', false);
    $storedConfig = json_decode((string) file_get_contents(PoffConfig::configPath($parentDir)), true);
    echo json_encode(['config' => $storedConfig], JSON_UNESCAPED_SLASHES);
} finally {
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($parentDir, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($iterator as $entry) {
        if ($entry->isDir() && !$entry->isLink()) {
            rmdir($entry->getPathname());
        } else {
            unlink($entry->getPathname());
        }
    }
    rmdir($parentDir);
}
