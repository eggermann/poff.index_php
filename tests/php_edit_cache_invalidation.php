<?php
declare(strict_types=1);

require_once __DIR__ . '/../src/includes/project-root.php';
require_once __DIR__ . '/../src/includes/viewer/render/data.php';
require_once __DIR__ . '/../src/includes/viewer/edit/action/save/finalize.php';

$root = realpath(sys_get_temp_dir()) . '/poff-edit-cache-' . bin2hex(random_bytes(8));
mkdir($root, 0700);
define('POFF_RUNTIME_NODE_ROOT', $root);
mkdir($root . '/nested', 0700);
$rootSave = ['rootDir' => $root, 'targetDir' => $root, 'subjectRelativePath' => '', 'subjectType' => 'folder'];
cmsEditClearFolderViewerCachesForSave($rootSave);
$empty = cmsFolderViewerCacheDirectory(false);
$cacheDir = cmsFolderViewerCacheDirectory();
$paths = [];
try {
    foreach (['', 'nested', 'nested/example.txt', 'sibling'] as $relative) {
        $fullPath = $relative === '' ? $root : $root . '/' . $relative;
        cmsFolderViewerCacheStore($fullPath, $relative, ['source' => $relative], []);
        $paths[$relative] = cmsFolderViewerCachePath($fullPath, $relative);
        if (cmsFolderViewerCacheLoad($fullPath, $relative) !== ['source' => $relative]) {
            throw new RuntimeException('Cannot seed viewer cache');
        }
    }
    $ctx = [
        'rootDir' => $root,
        'targetDir' => $root . '/nested',
        'subjectRelativePath' => 'nested/example.txt',
        'subjectType' => 'file',
        'targetFile' => 'example.txt',
    ];
    cmsEditClearFolderViewerCachesForSave($ctx);
    $remaining = array_keys(array_filter($paths, 'is_file'));
    cmsFolderViewerCacheStore($root, '', ['title' => 'previous'], []);
    cmsEditClearFolderViewerCachesForSave($rootSave);
    $rootCleared = !file_exists($paths['']);
    if (!file_exists($paths['nested'])) {
        symlink($paths['sibling'], $paths['nested']);
    }
    cmsEditClearFolderViewerCachesForSave($ctx);
    echo json_encode([
        'absentBeforeStore' => $empty === '',
        'remaining' => $remaining,
        'rootCleared' => $rootCleared,
        'linkIntact' => is_link($paths['nested']),
        'sibling' => cmsFolderViewerCacheLoad($root . '/sibling', 'sibling'),
    ], JSON_THROW_ON_ERROR);
} finally {
    foreach ($paths as $path) {
        if (is_link($path) || is_file($path)) unlink($path);
    }
    if ($cacheDir !== '') rmdir($cacheDir);
    rmdir($root . '/nested');
    rmdir($root);
}
