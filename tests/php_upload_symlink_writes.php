<?php
declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/../src/includes/functions.php';
require_once __DIR__ . '/../src/includes/MediaType.php';
require_once __DIR__ . '/../src/includes/Worktype.php';
require_once __DIR__ . '/../src/includes/PoffConfig.php';
require_once __DIR__ . '/../src/includes/viewer/utils.php';
require_once __DIR__ . '/../src/includes/viewer/edit.php';

$baseDir = realpath(sys_get_temp_dir()) . DIRECTORY_SEPARATOR . 'poff-upload-symlink-' . bin2hex(random_bytes(6));
$nodeDir = $baseDir . DIRECTORY_SEPARATOR . 'node';
$outsidePath = $baseDir . DIRECTORY_SEPARATOR . 'outside.txt';
$uploadSource = $baseDir . DIRECTORY_SEPARATOR . 'upload-source.txt';
mkdir($nodeDir, 0700, true);
file_put_contents($outsidePath, 'outside-marker');
file_put_contents($uploadSource, 'uploaded-content');
file_put_contents($nodeDir . DIRECTORY_SEPARATOR . 'existing.txt', 'existing-marker');
$blankLinkCreated = symlink($outsidePath, $nodeDir . DIRECTORY_SEPARATOR . 'blank-link.txt');
$htaccessLinkCreated = symlink($outsidePath, $nodeDir . DIRECTORY_SEPARATOR . '.htaccess');
$uploadLinkCreated = symlink($outsidePath, $nodeDir . DIRECTORY_SEPARATOR . 'upload-link.txt');

try {
    $blankLink = cmsCreateBlankFile($nodeDir, 'blank-link.txt', 'attacker-content');
    $blankExisting = cmsCreateBlankFile($nodeDir, 'existing.txt', 'attacker-content');
    cmsEnsureHtaccessFrameAncestorForUrl($nodeDir, 'https://embed.example/path');
    $blankHtaccess = cmsCreateBlankFile($nodeDir, '.htaccess');
    $uploadedLink = cmsStoreUploadEntries($nodeDir, [[
        'name' => 'upload-link.txt',
        'tmp_name' => $uploadSource,
        'error' => UPLOAD_ERR_OK,
    ]]);

    echo json_encode([
        'blankLinkRejected' => ($blankLink['stored'] ?? []) === [] && $blankLinkCreated,
        'existingBlankRejected' => ($blankExisting['stored'] ?? []) === [],
        'htaccessLinkRejected' => ($blankHtaccess['stored'] ?? []) === [] && $htaccessLinkCreated,
        'uploadLinkRejected' => ($uploadedLink['stored'] ?? []) === [] && $uploadLinkCreated,
        'outsideUnchanged' => file_get_contents($outsidePath) === 'outside-marker',
        'existingFileUnchanged' => file_get_contents($nodeDir . DIRECTORY_SEPARATOR . 'existing.txt') === 'existing-marker',
        'symlinksRemain' => is_link($nodeDir . DIRECTORY_SEPARATOR . 'blank-link.txt')
            && is_link($nodeDir . DIRECTORY_SEPARATOR . '.htaccess')
            && is_link($nodeDir . DIRECTORY_SEPARATOR . 'upload-link.txt'),
    ], JSON_UNESCAPED_SLASHES);
} finally {
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($baseDir, RecursiveDirectoryIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($iterator as $entry) {
        if ($entry->isLink() || !$entry->isDir()) {
            @unlink($entry->getPathname());
        } else {
            @rmdir($entry->getPathname());
        }
    }
    @rmdir($baseDir);
}
