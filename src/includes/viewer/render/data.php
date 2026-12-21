<?php

if (!defined('CMS_FOLDER_VIEWER_CACHE_MAX_BYTES')) {
    define('CMS_FOLDER_VIEWER_CACHE_MAX_BYTES', 33554432);
}

function cmsFolderViewerCacheDirectory(): string
{
    static $cacheDir = null;

    if (is_string($cacheDir) && $cacheDir !== '') {
        return $cacheDir;
    }

    $temporaryRoot = realpath(sys_get_temp_dir());
    $projectRoot = function_exists('cmsProjectRootDir')
        ? realpath(cmsProjectRootDir())
        : realpath(getcwd() ?: '.');
    if (!is_string($temporaryRoot) || !is_string($projectRoot)) {
        return '';
    }

    $rootHash = sha1($projectRoot);
    $cacheDir = $temporaryRoot . DIRECTORY_SEPARATOR . 'poff-folder-viewer-cache-' . $rootHash;
    if (is_link($cacheDir)
        || (!is_dir($cacheDir) && !@mkdir($cacheDir, 0700) && !is_dir($cacheDir))
        || is_link($cacheDir)
        || !@chmod($cacheDir, 0700)) {
        $cacheDir = null;
        return '';
    }

    $resolvedCacheDir = realpath($cacheDir);
    if (!is_string($resolvedCacheDir)
        || !str_starts_with($resolvedCacheDir, rtrim($temporaryRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR)) {
        $cacheDir = null;
        return '';
    }
    $cacheDir = $resolvedCacheDir;
    return $cacheDir;
}

function cmsFolderViewerCachePath(string $fullPath, string $relativePath): string
{
    $cacheDir = cmsFolderViewerCacheDirectory();
    return $cacheDir === '' ? '' : $cacheDir . DIRECTORY_SEPARATOR . sha1('tree-v2|' . $fullPath . '|' . $relativePath) . '.json';
}

function cmsFolderViewerTrackDependency(array &$dependencies, string $path): void
{
    if ($path === '') {
        return;
    }

    clearstatcache(false, $path);
    $mtime = @filemtime($path);
    if ($mtime === false) {
        return;
    }

    $dependencies[$path] = (int) $mtime;
}

function cmsFolderViewerCollectDependencies(array $dependencies): array
{
    ksort($dependencies, SORT_STRING);

    $resolved = [];
    foreach ($dependencies as $path => $mtime) {
        $resolved[] = [
            'path' => $path,
            'mtime' => (int) $mtime,
        ];
    }

    return $resolved;
}

function cmsFolderViewerCacheIsFresh(array $dependencies): bool
{
    foreach ($dependencies as $dependency) {
        if (!is_array($dependency)) {
            return false;
        }

        $path = (string) ($dependency['path'] ?? '');
        $expectedMtime = (int) ($dependency['mtime'] ?? 0);
        if ($path === '' || $expectedMtime <= 0) {
            return false;
        }

        clearstatcache(false, $path);
        if (!file_exists($path)) {
            return false;
        }

        $currentMtime = @filemtime($path);
        if ($currentMtime === false || (int) $currentMtime !== $expectedMtime) {
            return false;
        }
    }

    return true;
}

function cmsFolderViewerCacheLoad(string $fullPath, string $relativePath): ?array
{
    $cachePath = cmsFolderViewerCachePath($fullPath, $relativePath);
    if ($cachePath === '' || is_link($cachePath) || !is_file($cachePath)) {
        return null;
    }

    $stream = @fopen($cachePath, 'rb');
    if (!is_resource($stream)) {
        return null;
    }
    try {
        $stat = fstat($stream);
        if (!is_array($stat) || (($stat['mode'] ?? 0) & 0170000) !== 0100000) {
            return null;
        }
        $contents = stream_get_contents($stream, CMS_FOLDER_VIEWER_CACHE_MAX_BYTES + 1);
    } finally {
        fclose($stream);
    }
    if (!is_string($contents) || strlen($contents) > CMS_FOLDER_VIEWER_CACHE_MAX_BYTES) {
        return null;
    }

    $decoded = json_decode($contents, true);
    if (!is_array($decoded)) {
        return null;
    }

    if (!isset($decoded['dependencies']) || !is_array($decoded['dependencies'])) {
        return null;
    }

    if (!cmsFolderViewerCacheIsFresh($decoded['dependencies'])) {
        return null;
    }

    return is_array($decoded['data'] ?? null) ? $decoded['data'] : null;
}

function cmsFolderViewerCacheStore(string $fullPath, string $relativePath, array $data, array $dependencies): void
{
    $cachePath = cmsFolderViewerCachePath($fullPath, $relativePath);
    if ($cachePath === '' || is_link($cachePath)) {
        return;
    }
    $payload = [
        'data' => $data,
        'dependencies' => cmsFolderViewerCollectDependencies($dependencies),
    ];
    $json = json_encode($payload, JSON_UNESCAPED_SLASHES);
    if (!is_string($json) || strlen($json) > CMS_FOLDER_VIEWER_CACHE_MAX_BYTES) {
        return;
    }
    $cacheDir = dirname($cachePath);
    $temporaryPath = @tempnam($cacheDir, '.viewer-cache-');
    if (!is_string($temporaryPath) || $temporaryPath === '') {
        return;
    }
    $written = @file_put_contents($temporaryPath, $json, LOCK_EX);
    $ok = $written === strlen($json)
        && @chmod($temporaryPath, 0600)
        && !is_link($cachePath)
        && @rename($temporaryPath, $cachePath);
    if (!$ok) {
        @unlink($temporaryPath);
    }
}

function cmsFolderViewerNormalizedMaxDepth(array $options): ?int
{
    if (!array_key_exists('maxDepth', $options) || $options['maxDepth'] === null || $options['maxDepth'] === '') {
        return null;
    }

    return max(0, (int) $options['maxDepth']);
}

function cmsFolderViewerResourceOptions(string $relativePath, int $initialConfigBytes = 0): array
{
    $isRootFolder = trim($relativePath, '/\\') === '';
    $maxItems = class_exists('PoffConfig') ? PoffConfig::MAX_FOLDER_TREE_ITEMS : 5000;
    $maxConfigBytes = class_exists('PoffConfig') ? PoffConfig::MAX_FOLDER_CONFIG_BYTES : 8388608;

    return [
        'maxDepth' => $isRootFolder
            ? 0
            : (class_exists('PoffConfig') ? PoffConfig::MAX_FOLDER_TREE_DEPTH : 24),
        'maxItems' => $maxItems,
        'maxEntriesPerFolder' => $maxItems,
        'maxConfigBytes' => $maxConfigBytes,
        'maxTotalConfigBytes' => class_exists('PoffConfig') ? PoffConfig::MAX_FOLDER_TOTAL_CONFIG_BYTES : 33554432,
        'initialConfigBytes' => max(0, $initialConfigBytes),
        'failOnDepthLimit' => !$isRootFolder,
    ];
}

function cmsFolderViewerResolveNodeRoot(string $relativePath, string $fullPath, array $options): string
{
    $configuredRoot = trim((string) ($options['rootDir'] ?? ''));
    if ($configuredRoot !== '') {
        $resolvedConfiguredRoot = realpath($configuredRoot);
        if (is_string($resolvedConfiguredRoot) && is_dir($resolvedConfiguredRoot)) {
            return $resolvedConfiguredRoot;
        }
    }

    $normalizedRelativePath = str_replace('\\', '/', trim($relativePath, '/\\'));
    $segments = $normalizedRelativePath === '' ? [] : explode('/', $normalizedRelativePath);
    $rootCandidate = $fullPath;
    foreach ($segments as $segment) {
        if ($segment === '' || $segment === '.') {
            continue;
        }
        if ($segment === '..') {
            return '';
        }
        $rootCandidate = dirname($rootCandidate);
    }

    $resolvedRoot = realpath($rootCandidate);
    return is_string($resolvedRoot) && is_dir($resolvedRoot) ? $resolvedRoot : '';
}

function buildFolderViewerData(string $relativePath, string $fullPath, ?array $folderConfig, array $rootMeta, array $options = []): array
{
    $useCache = $options === [];
    if ($useCache) {
        $maxItems = class_exists('PoffConfig') ? PoffConfig::MAX_FOLDER_TREE_ITEMS : 5000;
        $options = [
            'maxDepth' => class_exists('PoffConfig') ? PoffConfig::MAX_FOLDER_TREE_DEPTH : 24,
            'maxItems' => $maxItems,
            'maxEntriesPerFolder' => $maxItems,
            'maxConfigBytes' => class_exists('PoffConfig') ? PoffConfig::MAX_FOLDER_CONFIG_BYTES : 8388608,
            'maxTotalConfigBytes' => class_exists('PoffConfig') ? PoffConfig::MAX_FOLDER_TOTAL_CONFIG_BYTES : 33554432,
            'failOnDepthLimit' => true,
        ];
    }
    $nodeRootDir = cmsFolderViewerResolveNodeRoot($relativePath, $fullPath, $options);
    $dependencies = [];
    cmsFolderViewerTrackDependency($dependencies, $fullPath);
    if (class_exists('PoffConfig')) {
        $rootConfigPath = PoffConfig::configPath($fullPath);
        if (is_file($rootConfigPath)) {
            cmsFolderViewerTrackDependency($dependencies, $rootConfigPath);
        }
    }

    if ($useCache) {
        $cached = cmsFolderViewerCacheLoad($fullPath, $relativePath);
        if (is_array($cached)) {
            return $cached;
        }
    }

    $visited = [];
    $realPath = realpath($fullPath);
    if (is_string($realPath) && $realPath !== '') {
        $visited[$realPath] = true;
    }

    $flatItems = [];
    $budget = [
        'items' => 0,
        'configBytes' => max(0, (int) ($options['initialConfigBytes'] ?? 0)),
        'configPaths' => [],
    ];
    $tree = buildFolderViewerItems(
        $relativePath,
        $fullPath,
        $folderConfig,
        $flatItems,
        $visited,
        $dependencies,
        cmsFolderViewerNormalizedMaxDepth($options),
        $nodeRootDir,
        $options,
        $budget
    );
    $allFiles = array_values(array_filter($flatItems, static fn(array $item): bool => !empty($item['isFile'])));
    $allFolders = array_values(array_filter($flatItems, static fn(array $item): bool => !empty($item['isFolder'])));

    $data = [
        'tree' => $tree,
        'workTree' => [
            'name' => (string) ($rootMeta['name'] ?? basename($fullPath)),
            'title' => (string) ($rootMeta['title'] ?? $rootMeta['name'] ?? basename($fullPath)),
            'slug' => (string) ($rootMeta['slug'] ?? 'item'),
            'type' => 'folder',
            'kind' => 'folder',
            'path' => $relativePath,
            'displayPath' => $relativePath === '' ? '.' : $relativePath,
            'viewerHref' => '?view=1&path=' . rawurlencode($relativePath),
            'viewUrl' => '?view=1&path=' . rawurlencode($relativePath),
            'workUrl' => '?view=1&path=' . rawurlencode($relativePath),
            'rawHref' => '?path=' . rawurlencode($relativePath),
            'assetUrl' => '?path=' . rawurlencode($relativePath),
            'isFolder' => true,
            'isFile' => false,
            'childCount' => count($tree),
            'children' => $tree,
        ],
        'allItems' => $flatItems,
        'allFiles' => $allFiles,
        'allFolders' => $allFolders,
        'allImages' => filterFolderViewerItemsByKind($allFiles, 'image'),
        'allVideos' => filterFolderViewerItemsByKind($allFiles, 'video'),
        'allAudio' => filterFolderViewerItemsByKind($allFiles, 'audio'),
        'allPdfs' => filterFolderViewerItemsByKind($allFiles, 'pdf'),
        'allTexts' => filterFolderViewerItemsByKind($allFiles, 'text'),
        'allLinks' => filterFolderViewerItemsByKind($allFiles, 'link'),
        'allOther' => filterFolderViewerItemsByKind($allFiles, 'other'),
    ];

    if ($useCache) {
        cmsFolderViewerCacheStore($fullPath, $relativePath, $data, $dependencies);
    }

    return $data;
}

function buildFolderViewerItems(string $relativePath, string $fullPath, ?array $folderConfig, array &$flatItems, array &$visited, array &$dependencies, ?int $depthRemaining = null, string $nodeRootDir = '', array $options = [], array &$budget = []): array
{
    $maxItems = isset($options['maxItems']) ? max(1, (int) $options['maxItems']) : null;
    $maxEntriesPerFolder = isset($options['maxEntriesPerFolder']) ? max(1, (int) $options['maxEntriesPerFolder']) : null;
    $maxConfigBytes = isset($options['maxConfigBytes']) ? max(1, (int) $options['maxConfigBytes']) : null;
    $maxTotalConfigBytes = isset($options['maxTotalConfigBytes']) ? max(1, (int) $options['maxTotalConfigBytes']) : null;
    $tree = resolveFolderViewerTree($fullPath, $folderConfig, $maxEntriesPerFolder);
    $items = [];

    foreach ($tree as $entry) {
        if (!is_array($entry) || (($entry['visible'] ?? true) === false)) {
            continue;
        }
        $entryName = trim((string) ($entry['name'] ?? ''));
        if ($entryName === '') {
            continue;
        }

        $entryRelativePath = cmsConfiguredTreeDisplayPath($relativePath, $entry, $entryName);
        $filesystemRelativePath = cmsConfiguredTreeFilesystemRelativePath($relativePath, $entry, $entryName);
        $entryTarget = cmsConfiguredTreeLinkTarget($entry);
        $directLinkTarget = cmsConfiguredTreeDirectLinkTarget($entry);
        $entryLinkUrl = cmsConfiguredTreeExternalLinkUrl($entry);
        $unsafeFilesystemPath = $nodeRootDir === ''
            || cmsIsHiddenSystemPath($filesystemRelativePath)
            || cmsPathHasSymlinkComponent($nodeRootDir, $filesystemRelativePath);
        $physicalTarget = !$unsafeFilesystemPath
            ? cmsResolvePhysicalTarget($nodeRootDir, $filesystemRelativePath)
            : null;
        $hasPhysicalTarget = is_array($physicalTarget);
        if ($unsafeFilesystemPath) {
            $entryRelativePath = cmsJoinBaseRelativePath($relativePath, $entryName);
            $filesystemRelativePath = $entryRelativePath;
            $entry['routePath'] = $filesystemRelativePath;
        }
        $entryFullPath = '';
        if ($hasPhysicalTarget) {
            $entryFullPath = (string) ($physicalTarget['path'] ?? $physicalTarget['dir'] ?? '');
        }
        if (!$hasPhysicalTarget && $entryTarget === '') {
            continue;
        }

        if ($maxItems !== null) {
            $budget['items'] = (int) ($budget['items'] ?? 0);
            if ($budget['items'] >= $maxItems) {
                throw new LengthException('Folder tree exceeds the export item limit.');
            }
            $budget['items']++;
        }

        if ($hasPhysicalTarget) {
            cmsFolderViewerTrackDependency($dependencies, $entryFullPath);
        }

        $configuredType = strtolower(trim((string) ($entry['type'] ?? '')));
        $isParentLink = !$hasPhysicalTarget && $configuredType === 'parentlink';
        if ($isParentLink) {
            if ($directLinkTarget === '') {
                continue;
            }
            $entryTarget = $directLinkTarget;
        }
        $isFolder = $hasPhysicalTarget ? is_dir($entryFullPath) : ($configuredType === 'folder');
        $entryType = $isFolder ? 'folder' : ($isParentLink ? 'parentlink' : 'file');
        $entryKind = $isFolder
            ? 'folder'
            : (($configuredType === 'link' || (!$hasPhysicalTarget && $entryTarget !== '')) ? 'link' : detectFileType($entryFullPath));
        $preferLocalViewer = !$isFolder && ($hasPhysicalTarget || ($entryTarget !== '' && $directLinkTarget === ''));
        $viewerHref = $preferLocalViewer
            ? cmsBuildViewerHrefFromRelativePath($filesystemRelativePath, true)
            : ($entryTarget !== ''
                ? $entryTarget
                : cmsBuildViewerHrefFromRelativePath($filesystemRelativePath, !$isFolder));
        $rawHref = $preferLocalViewer
            ? ($hasPhysicalTarget
                ? cmsBuildAssetHrefFromRelativePath($filesystemRelativePath, true)
                : ($entryTarget !== '' ? $entryTarget : cmsBuildAssetHrefFromRelativePath($filesystemRelativePath, true)))
            : ($entryTarget !== ''
                ? $entryTarget
                : cmsBuildAssetHrefFromRelativePath($filesystemRelativePath, !$isFolder));
        $item = array_merge($entry, [
            'name' => $entryName,
            'title' => $entry['title'] ?? $entryName,
            'type' => $entryType,
            'kind' => $entryKind,
            'path' => $entryRelativePath !== '' ? $entryRelativePath : $filesystemRelativePath,
            'relativePath' => $filesystemRelativePath !== '' ? $filesystemRelativePath : $entryRelativePath,
            'basename' => $entryName,
            'depth' => substr_count($filesystemRelativePath !== '' ? $filesystemRelativePath : $entryRelativePath, '/'),
            'viewerHref' => $viewerHref,
            'viewUrl' => $viewerHref,
            'workUrl' => $viewerHref,
            'pageLink' => $viewerHref,
            'pageUrl' => $viewerHref,
            'rawHref' => $rawHref,
            'assetUrl' => $rawHref,
            'assetLink' => $rawHref,
            'srcUrl' => $rawHref,
            'sourceUrl' => $rawHref,
            'linkUrl' => $entryLinkUrl,
            'isFolder' => $isFolder,
            'isFile' => !$isFolder,
            'isImage' => !$isFolder && $entryKind === 'image',
            'isVideo' => !$isFolder && $entryKind === 'video',
            'isAudio' => !$isFolder && $entryKind === 'audio',
            'isPdf' => !$isFolder && $entryKind === 'pdf',
            'isText' => !$isFolder && in_array($entryKind, ['text', 'htaccess'], true),
            'isLink' => !$isFolder && $entryKind === 'link',
            'isParentLink' => $isParentLink,
            'isOther' => !$isFolder && $entryKind === 'other',
            'isVirtual' => !$hasPhysicalTarget,
        ]);

        if ($isFolder && $hasPhysicalTarget) {
            $childConfig = cmsReadFolderViewerConfig($entryFullPath, $maxConfigBytes, $maxTotalConfigBytes, $budget);
            cmsApplyFolderViewerConfigMeta($item, $childConfig);
            cmsTrackFolderViewerConfigPath($dependencies, class_exists('PoffConfig') ? PoffConfig::configPath($entryFullPath) : null);
            $children = [];
            $realChildPath = realpath($entryFullPath);
            $nextDepthRemaining = $depthRemaining === null ? null : max(0, $depthRemaining - 1);
            $canDescend = $depthRemaining === null || $depthRemaining > 0;
            if (!$canDescend && !empty($options['failOnDepthLimit'])) {
                throw new LengthException('Folder tree exceeds the export depth limit.');
            }
            if (
                $canDescend
                && (!is_string($realChildPath) || $realChildPath === '' || !isset($visited[$realChildPath]))
            ) {
                if (is_string($realChildPath) && $realChildPath !== '') {
                    $visited[$realChildPath] = true;
                }
                $children = buildFolderViewerItems($entryRelativePath, $entryFullPath, $childConfig, $flatItems, $visited, $dependencies, $nextDepthRemaining, $nodeRootDir, $options, $budget);
            }
            $item['children'] = $children;
            $item['childCount'] = count($children);
        } elseif ($isFolder) {
            $item['children'] = [];
            $item['childCount'] = 0;
        } else {
            $item['extension'] = strtolower((string) pathinfo($entryName, PATHINFO_EXTENSION));
            if ($hasPhysicalTarget) {
                cmsFolderViewerTrackDependency($dependencies, $entryFullPath);
                $item['mimeType'] = MediaType::detectMimeType($entryFullPath, $entryName) ?? '';
                $fileConfig = cmsReadFolderViewerFileConfig($fullPath, $entryName, $maxConfigBytes, $maxTotalConfigBytes, $budget);
                cmsApplyFolderViewerConfigMeta($item, $fileConfig);
                cmsTrackFolderViewerConfigPath($dependencies, class_exists('PoffConfig') ? PoffConfig::fileConfigPath($fullPath, $entryName) : null);
            }
        }

        $flatItem = $item;
        unset($flatItem['children']);
        $flatItems[] = $flatItem;
        $items[] = $item;
    }

    return $items;
}

function resolveFolderViewerTree(string $fullPath, ?array $folderConfig, ?int $maxEntries = null): array
{
    if (is_array($folderConfig) && isset($folderConfig['tree']) && is_array($folderConfig['tree'])) {
        return $folderConfig['tree'];
    }
    if (class_exists('PoffConfig')) {
        return PoffConfig::buildFirstLevelTree($fullPath, $maxEntries);
    }

    return [];
}

function cmsReadFolderViewerConfigFile(string $configPath, array &$cache, ?int $maxBytes = null, ?int $maxTotalBytes = null, array &$budget = []): ?array
{
    if (is_link($configPath)
        || (basename(dirname($configPath)) === '.works' && is_link(dirname($configPath)))
        || !is_file($configPath)) {
        return null;
    }

    $cacheKey = $configPath . '|' . (string) (@filemtime($configPath) ?: 0);
    if (array_key_exists($cacheKey, $cache)) {
        return $cache[$cacheKey];
    }

    $effectiveMaxBytes = max(0, $maxBytes ?? (class_exists('PoffConfig') ? PoffConfig::MAX_FOLDER_CONFIG_BYTES : 8388608));
    $pathWasCounted = isset($budget['configPaths'][$cacheKey]);
    if ($maxTotalBytes !== null && !$pathWasCounted) {
        $remainingBytes = max(0, $maxTotalBytes - (int) ($budget['configBytes'] ?? 0));
        $effectiveMaxBytes = min($effectiveMaxBytes, $remainingBytes);
    }

    if (!class_exists('PoffConfig')) {
        return null;
    }
    $bytesRead = 0;
    $decoded = PoffConfig::readStoredConfigFile($configPath, $effectiveMaxBytes, $bytesRead);
    if ($maxTotalBytes !== null && !$pathWasCounted) {
        $nextTotal = (int) ($budget['configBytes'] ?? 0) + $bytesRead;
        if ($nextTotal > $maxTotalBytes) {
            throw new LengthException('Folder configurations exceed the export total size limit.');
        }
        $budget['configBytes'] = $nextTotal;
        $budget['configPaths'][$cacheKey] = true;
    }

    $cache[$cacheKey] = $decoded;

    return $cache[$cacheKey];
}

function cmsApplyFolderViewerConfigMeta(array &$item, ?array $config): void
{
    if (!is_array($config)) {
        return;
    }

    foreach (['title', 'slug', 'description'] as $field) {
        if (!isset($config[$field]) || !is_string($config[$field])) {
            continue;
        }
        if (($field === 'title' || $field === 'slug') && trim($config[$field]) === '') {
            continue;
        }
        $item[$field] = $config[$field];
    }
}

function cmsTrackFolderViewerConfigPath(array &$dependencies, ?string $configPath): void
{
    if (!is_string($configPath) || $configPath === '' || !is_file($configPath)) {
        return;
    }
    cmsFolderViewerTrackDependency($dependencies, $configPath);
}

function cmsReadFolderViewerConfig(string $dir, ?int $maxBytes = null, ?int $maxTotalBytes = null, array &$budget = []): ?array
{
    static $cache = [];

    if (!class_exists('PoffConfig')) {
        return null;
    }

    return cmsReadFolderViewerConfigFile(PoffConfig::configPath($dir), $cache, $maxBytes, $maxTotalBytes, $budget);
}

function cmsReadFolderViewerFileConfig(string $dir, string $fileName, ?int $maxBytes = null, ?int $maxTotalBytes = null, array &$budget = []): ?array
{
    static $cache = [];

    if (!class_exists('PoffConfig')) {
        return null;
    }

    return cmsReadFolderViewerConfigFile(PoffConfig::fileConfigPath($dir, $fileName), $cache, $maxBytes, $maxTotalBytes, $budget);
}

function filterFolderViewerItemsByKind(array $items, string $kind): array
{
    return array_values(array_filter($items, static fn(array $item): bool => ($item['kind'] ?? '') === $kind));
}

function viewerAssetHref(string $relativePath): string
{
    return cmsBuildAssetHrefFromRelativePath($relativePath, true);
}
