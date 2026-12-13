<?php
declare(strict_types=1);

define('CMS_FOLDER_VIEWER_CACHE_MAX_BYTES', 128);
require_once __DIR__ . '/../src/includes/project-root.php';
require_once __DIR__ . '/../src/includes/viewer/render/data.php';

$oldDirectory = getcwd() ?: '.';
$temporaryRoot = realpath(sys_get_temp_dir()) . DIRECTORY_SEPARATOR . 'poff-viewer-cache-permissions-' . bin2hex(random_bytes(6));
$cacheDir = '';
mkdir($temporaryRoot, 0700, true);
$outsidePath = $temporaryRoot . '-outside.txt';
$outsideConfigPath = $temporaryRoot . '-outside-config.json';
file_put_contents($outsidePath, 'outside-cache-marker');
file_put_contents($outsideConfigPath, json_encode(['title' => 'outside-config-marker']));
$linkedConfigDir = $temporaryRoot . DIRECTORY_SEPARATOR . 'linked-folder';
mkdir($linkedConfigDir, 0700);
$linkedConfigPath = $linkedConfigDir . DIRECTORY_SEPARATOR . 'poff.config.json';
$linkedConfig = symlink($outsideConfigPath, $linkedConfigPath);
$configCache = [];
$linkedConfigRead = cmsReadFolderViewerConfigFile($linkedConfigPath, $configCache);

try {
    chdir($temporaryRoot);
    $cacheDir = cmsFolderViewerCacheDirectory();
    $regularPath = cmsFolderViewerCachePath($temporaryRoot, 'regular');
    $linkedPath = cmsFolderViewerCachePath($temporaryRoot, 'linked');
    $linked = symlink($outsidePath, $linkedPath);

    cmsFolderViewerCacheStore($temporaryRoot, 'regular', ['value' => 'cached'], []);
    cmsFolderViewerCacheStore($temporaryRoot, 'linked', ['value' => 'attacker-write'], []);
    $regularContents = file_get_contents($regularPath);
    $cacheFilePrivate = is_file($regularPath) && ((fileperms($regularPath) & 0777) === 0600);
    $cachePayloadValid = cmsFolderViewerCacheLoad($temporaryRoot, 'regular') === ['value' => 'cached'];
    cmsFolderViewerCacheStore($temporaryRoot, 'regular', ['value' => str_repeat('x', 256)], []);
    $oversizedStoreIgnored = file_get_contents($regularPath) === $regularContents;
    file_put_contents($regularPath, str_repeat('x', CMS_FOLDER_VIEWER_CACHE_MAX_BYTES + 1));
    $oversizedCacheIgnored = cmsFolderViewerCacheLoad($temporaryRoot, 'regular') === null;

    echo json_encode([
        'cacheDirectoryPrivate' => is_dir($cacheDir) && ((fileperms($cacheDir) & 0777) === 0700),
        'cacheFilePrivate' => $cacheFilePrivate,
        'cachePayloadValid' => $cachePayloadValid,
        'oversizedStoreIgnored' => $oversizedStoreIgnored,
        'oversizedCacheIgnored' => $oversizedCacheIgnored,
        'linkedCachePreserved' => $linked && is_link($linkedPath),
        'outsideCacheUnchanged' => file_get_contents($outsidePath) === 'outside-cache-marker',
        'linkedConfigPreserved' => $linkedConfig && is_link($linkedConfigPath),
        'linkedConfigIgnored' => $linkedConfigRead === null,
        'outsideConfigUnchanged' => file_get_contents($outsideConfigPath) === json_encode(['title' => 'outside-config-marker']),
    ], JSON_UNESCAPED_SLASHES);
} finally {
    chdir($oldDirectory);
    if ($cacheDir !== '' && is_dir($cacheDir) && !is_link($cacheDir)) {
        foreach (new FilesystemIterator($cacheDir) as $entry) {
            @unlink($entry->getPathname());
        }
        @rmdir($cacheDir);
    }
    @unlink($linkedConfigPath);
    @rmdir($linkedConfigDir);
    @rmdir($temporaryRoot);
    @unlink($outsidePath);
    @unlink($outsideConfigPath);
}
