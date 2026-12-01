<?php

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/../src/includes/functions.php';
require_once __DIR__ . '/../src/includes/MediaType.php';
require_once __DIR__ . '/../src/includes/Worktype.php';
require_once __DIR__ . '/../src/includes/PoffConfig.php';
require_once __DIR__ . '/../src/includes/viewer/utils.php';
require_once __DIR__ . '/../src/includes/viewer/edit.php';

$rootDir = rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR)
    . DIRECTORY_SEPARATOR
    . 'poff-active-work-folder-' . bin2hex(random_bytes(6));
$folderPath = $rootDir . DIRECTORY_SEPARATOR . 'work-folder';
if (!mkdir($folderPath, 0700, true)) {
    fwrite(STDERR, "Could not create active-work-folder fixture.\n");
    exit(1);
}

try {
    file_put_contents(PoffConfig::configPath($folderPath), json_encode([
        'folderName' => 'work-folder',
        'slug' => 'work-folder',
        'tree' => [
            ['name' => 'keep-link', 'type' => 'file', 'path' => 'https://example.test/keep', 'visible' => false],
        ],
        'operatorExtension' => ['preserve' => true],
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

    cmsConfigureActiveWorkFolder($folderPath, 'work-folder', 'Selected Work', 'source/selected.txt', true);
    $config = json_decode((string) file_get_contents(PoffConfig::configPath($folderPath)), true);
    echo json_encode(['config' => $config], JSON_UNESCAPED_SLASHES);
} finally {
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($rootDir, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($iterator as $entry) {
        if ($entry->isDir() && !$entry->isLink()) {
            rmdir($entry->getPathname());
        } else {
            unlink($entry->getPathname());
        }
    }
    rmdir($rootDir);
}
