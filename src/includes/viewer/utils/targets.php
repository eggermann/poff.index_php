<?php
require_once __DIR__ . '/../../Core/FilesystemPathPolicy.php';

function cmsResolvePhysicalTarget(string $rootDir, string $relativePath): ?array
{
    $trimmed = trim($relativePath, "/\\");
    if (strpos($trimmed, '..') !== false) {
        return null;
    }
    $base = realpath($rootDir);
    if (!is_string($base) || $base === '' || !is_dir($base)) {
        return null;
    }
    if (PoffFilesystemPathPolicy::crossesNodeBoundary($base, $relativePath)) {
        return null;
    }
    if ($trimmed === '') {
        $resolved = realpath($base);
        if ($resolved === false) {
            return null;
        }
        return [
            'type' => 'folder',
            'dir' => $resolved,
        ];
    }

    $pathInBase = $base . DIRECTORY_SEPARATOR . $trimmed;
    $candidate = realpath($pathInBase);
    if ($candidate === false) {
        return null;
    }

    $target = $candidate;
    $basePrefix = rtrim($base, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
    if ($target !== $base && strpos($target, $basePrefix) !== 0) {
        return null;
    }

    if (is_dir($target)) {
        return ['type' => 'folder', 'dir' => $target];
    }
    if (is_file($target)) {
        return [
            'type' => 'file',
            'dir' => dirname($target),
            'file' => basename($target),
            'path' => $target,
        ];
    }

    return null;
}

function cmsPathHasSymlinkComponent(string $rootDir, string $relativePath): bool
{
    return PoffFilesystemPathPolicy::hasSymlinkComponent($rootDir, $relativePath);
}

/** Resolve a direct external tree reference from the config of its physical Parentfolder. */
function cmsResolveConfiguredRemoteTreeReference(string $rootDir, string $relativePath): ?array
{
    $normalizedPath = cmsNormalizeRelativeViewerPath($relativePath);
    if ($normalizedPath === '' || cmsPathHasSymlinkComponent($rootDir, $normalizedPath)
        || PoffFilesystemPathPolicy::crossesNodeBoundary($rootDir, $normalizedPath)
        || cmsResolvePhysicalTarget($rootDir, $normalizedPath) !== null) {
        return null;
    }

    $segments = explode('/', $normalizedPath);
    $maxDepth = class_exists('PoffConfig') ? PoffConfig::MAX_FOLDER_TREE_DEPTH + 1 : 25;
    if (count($segments) > $maxDepth) {
        return null;
    }

    for ($parentDepth = count($segments) - 1; $parentDepth >= 0; $parentDepth--) {
        $parentRelativePath = implode('/', array_slice($segments, 0, $parentDepth));
        $referencePath = implode('/', array_slice($segments, $parentDepth));
        if ($referencePath === '') {
            continue;
        }

        $parent = cmsResolvePhysicalTarget($rootDir, $parentRelativePath);
        if (!is_array($parent) || ($parent['type'] ?? '') !== 'folder') {
            continue;
        }

        $configured = cmsResolveConfiguredTreeItem((string) $parent['dir'], $referencePath, true);
        if (!is_array($configured)
            || cmsNormalizeRelativeViewerPath((string) ($configured['resolvedPath'] ?? '')) !== $referencePath) {
            continue;
        }

        $remoteNodeId = class_exists('PoffNodeIdentity')
            ? PoffNodeIdentity::normalizeId($configured['remoteNodeId'] ?? null)
            : '';
        $remoteWorkId = class_exists('PoffConfig')
            ? PoffConfig::normalizeWorkId($configured['remoteWorkId'] ?? null)
            : '';
        $hasStableReference = $remoteNodeId !== '' && $remoteWorkId !== '';
        $hasStableNodeReference = $remoteNodeId !== '' && ($configured['externalNode'] ?? false) === true;
        if (!$hasStableReference && !$hasStableNodeReference && ($configured['externalWork'] ?? false) !== true) {
            continue;
        }

        $directEdge = false;
        $rootTree = $configured['rootConfig']['tree'] ?? null;
        foreach (is_array($rootTree) ? $rootTree : [] as $rootEntry) {
            if (!is_array($rootEntry)) {
                continue;
            }
            $rootEntryPath = cmsNormalizeRelativeViewerPath((string) ($rootEntry['path'] ?? $rootEntry['relativePath'] ?? $rootEntry['name'] ?? ''));
            $rootEntryNodeId = class_exists('PoffNodeIdentity')
                ? PoffNodeIdentity::normalizeId($rootEntry['remoteNodeId'] ?? null)
                : trim((string) ($rootEntry['remoteNodeId'] ?? ''));
            if (trim((string) ($rootEntry['name'] ?? '')) !== trim((string) ($configured['name'] ?? ''))
                || $rootEntryPath !== $referencePath
                || $rootEntryNodeId !== $remoteNodeId
                || PoffConfig::normalizeWorkId($rootEntry['remoteWorkId'] ?? null) !== $remoteWorkId
                || (bool) ($rootEntry['externalWork'] ?? false) !== (bool) ($configured['externalWork'] ?? false)
                || (bool) ($rootEntry['externalNode'] ?? false) !== (bool) ($configured['externalNode'] ?? false)) {
                continue;
            }
            $directEdge = true;
            break;
        }

        return [
            'configured' => $configured,
            'parent' => $parent,
            'parentRelativePath' => $parentRelativePath,
            'referencePath' => $referencePath,
            'relativePath' => $normalizedPath,
            'remoteNodeId' => $remoteNodeId,
            'remoteWorkId' => $remoteWorkId,
            'hasStableReference' => $hasStableReference,
            'hasStableNodeReference' => $hasStableNodeReference,
            'directEdge' => $directEdge,
        ];
    }

    return null;
}

function cmsResolveTarget(string $rootDir, string $relativePath): ?array
{
    $trimmed = trim($relativePath, "/\\");
    if (cmsPathHasSymlinkComponent($rootDir, $trimmed)) {
        return null;
    }

    if (cmsIsVirtualLayoutPath($trimmed)) {
        $subjectRelativePath = cmsVirtualLayoutSubjectPath($trimmed);
        $subject = cmsResolvePhysicalTarget($rootDir, $subjectRelativePath);
        if ($subject === null) {
            return null;
        }

        return [
            'type' => 'layout',
            'dir' => $subject['dir'],
            'file' => $subject['file'] ?? null,
            'path' => $subject['path'] ?? null,
            'subjectType' => $subject['type'],
            'subjectRelativePath' => $subjectRelativePath,
            'virtualPath' => $trimmed,
        ];
    }

    $physical = cmsResolvePhysicalTarget($rootDir, $trimmed);
    if ($physical !== null) {
        return $physical;
    }

    $configured = cmsResolveConfiguredTreeItem($rootDir, $trimmed, true);
    if (!is_array($configured)) {
        return null;
    }

    $resolvedPath = trim((string) ($configured['resolvedPath'] ?? $configured['path'] ?? $trimmed), "/\\");
    $configuredType = (string) ($configured['type'] ?? 'file');
    if ($configuredType === 'folder' || $resolvedPath === '') {
        return null;
    }

    $parentRelativePath = dirname($resolvedPath);
    if ($parentRelativePath === '.' || $parentRelativePath === DIRECTORY_SEPARATOR) {
        $parentRelativePath = '';
    }

    $parentTarget = cmsResolvePhysicalTarget($rootDir, $parentRelativePath);
    if (!is_array($parentTarget) || ($parentTarget['type'] ?? '') !== 'folder') {
        return null;
    }

    return [
        'type' => 'file',
        'dir' => (string) $parentTarget['dir'],
        'file' => basename($resolvedPath),
        'path' => rtrim($rootDir, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $resolvedPath),
        'virtual' => true,
        'configured' => $configured,
    ];
}

function cmsResolveViewerNavDirectory(string $rootDir, string $relativePath): ?array
{
    $trimmed = trim($relativePath, "/\\");
    if (cmsIsHiddenSystemPath($trimmed) || cmsPathHasSymlinkComponent($rootDir, $trimmed)) {
        return null;
    }

    $target = cmsResolvePhysicalTarget($rootDir, $trimmed);
    if (!is_array($target) || ($target['type'] ?? '') !== 'folder') {
        return null;
    }

    return [
        'relativePath' => str_replace('\\', '/', $trimmed),
        'dir' => (string) $target['dir'],
    ];
}

function cmsResolveViewerSnapshotTarget(string $rootDir, string $requestedPath): ?array
{
    $relativePath = trim($requestedPath, "/\\");
    if ($relativePath === '' || str_contains($relativePath, '..') || str_contains($relativePath, "\0")
        || cmsIsHiddenSystemPath($relativePath) || cmsPathHasSymlinkComponent($rootDir, $relativePath)) {
        return null;
    }

    // Public snapshots represent local Works only. Do not re-export virtual
    // edges or make protected server files readable through the JSON route.
    $name = basename(str_replace('\\', '/', $relativePath));
    if (str_starts_with($name, '.')
        || preg_match('/(?:\.config\.(?:json|toon)|^poff\.node\.json|\.(?:bak|backup|old|orig|save|tmp|temp|swp|swo|php[0-9]?|phtml|phar|phps|cgi|pl|fcgi|fpl))(?:\.|$)|~$/iD', $name)) {
        return null;
    }
    $resolved = cmsResolvePhysicalTarget($rootDir, $relativePath);
    if (!is_array($resolved) || ($resolved['type'] ?? '') !== 'file') {
        return null;
    }

    return [
        'relativePath' => $relativePath,
        'target' => $resolved,
    ];
}

function cmsNormalizeRelativeViewerPath(string $relativePath): string
{
    return trim(str_replace('\\', '/', $relativePath), '/');
}

function cmsResolveConfiguredTreeItemInList(
    array $tree,
    string $targetPath,
    string $prefix = '',
    bool $includeHidden = false,
    ?array &$budget = null,
    int $depth = 0
): ?array
{
    $budget ??= ['entries' => 0, 'overflow' => false];
    $maxEntries = class_exists('PoffConfig') ? PoffConfig::MAX_FOLDER_TREE_ITEMS : 5000;
    $maxDepth = class_exists('PoffConfig') ? PoffConfig::MAX_FOLDER_TREE_DEPTH : 24;
    if ($depth > $maxDepth) {
        $budget['overflow'] = true;
        return null;
    }

    $normalizedTarget = cmsNormalizeRelativeViewerPath($targetPath);
    if ($normalizedTarget === '') {
        return null;
    }

    $bestMatch = null;
    $bestScore = PHP_INT_MIN;
    foreach ($tree as $item) {
        $budget['entries']++;
        if ($budget['entries'] > $maxEntries) {
            $budget['overflow'] = true;
            return null;
        }
        if (!is_array($item) || (!$includeHidden && (($item['visible'] ?? true) === false))) {
            continue;
        }

        $name = trim((string) ($item['name'] ?? ''));
        if ($name === '' || (!$includeHidden && cmsIsHiddenSystemEntry($name))) {
            continue;
        }

        $rawPath = trim((string) ($item['path'] ?? $item['relativePath'] ?? $name), "/\\");
        $resolvedPath = cmsJoinBaseRelativePath($prefix, $rawPath);
        $slug = trim((string) ($item['slug'] ?? ''));
        $routeSlug = trim((string) ($item['routeSlug'] ?? ''));
        if ($routeSlug === '') {
            $routeBase = $resolvedPath !== '' ? $resolvedPath : ($rawPath !== '' ? $rawPath : $name);
            $routeSlug = cmsRouteSlugFromPath($routeBase);
        }
        $candidates = array_values(array_unique(array_filter([
            cmsNormalizeRelativeViewerPath($resolvedPath),
            cmsNormalizeRelativeViewerPath($rawPath),
            cmsNormalizeRelativeViewerPath($name),
            cmsNormalizeRelativeViewerPath(basename($rawPath)),
            cmsNormalizeRelativeViewerPath($slug),
            cmsNormalizeRelativeViewerPath($routeSlug),
        ])));

        if (in_array($normalizedTarget, $candidates, true)) {
            $item['resolvedPath'] = cmsNormalizeRelativeViewerPath($resolvedPath);
            $score = cmsConfiguredTreeItemScore($item);
            if ($score > $bestScore) {
                $bestMatch = $item;
                $bestScore = $score;
            }
        }

        if (is_array($item['children'] ?? null)) {
            $found = cmsResolveConfiguredTreeItemInList(
                $item['children'],
                $normalizedTarget,
                $resolvedPath,
                $includeHidden,
                $budget,
                $depth + 1
            );
            if (!empty($budget['overflow'])) {
                return null;
            }
            if (is_array($found)) {
                $score = cmsConfiguredTreeItemScore($found);
                if ($score > $bestScore) {
                    $bestMatch = $found;
                    $bestScore = $score;
                }
            }
        }
    }

    return $bestMatch;
}

function cmsConfiguredTreeItemScore(array $item): int
{
    $score = 0;
    foreach (['title', 'description', 'kind', 'pageLink', 'pageUrl', 'linkUrl', 'baseUrl', 'renderedHtml', 'template', 'work', 'routeSlug', 'routePath'] as $key) {
        if (!array_key_exists($key, $item)) {
            continue;
        }
        $value = $item[$key];
        if (is_array($value)) {
            $score += $value === [] ? 0 : 4;
        } elseif (is_string($value)) {
            $score += trim($value) === '' ? 0 : 4;
        } elseif ($value !== null) {
            $score += 2;
        }
    }

    return $score;
}

function cmsResolveConfiguredTreeItem(string $rootDir, string $relativePath, bool $includeHidden = false): ?array
{
    if (!class_exists('PoffConfig')) {
        return null;
    }

    $config = PoffConfig::read($rootDir, PoffConfig::MAX_FOLDER_DIRECTORY_ENTRIES);
    $tree = is_array($config['tree'] ?? null) ? $config['tree'] : [];
    $resolved = cmsResolveConfiguredTreeItemInList($tree, $relativePath, '', $includeHidden);
    if (!is_array($resolved)) {
        return null;
    }

    $resolved['rootConfig'] = $config;
    return $resolved;
}

function cmsNormalizeRouteSlug(string $value): string
{
    return strtolower(trim(str_replace('\\', '/', $value), "/ \t\n\r\0\x0B"));
}

function cmsRouteSlugFromPath(string $value): string
{
    $path = trim(str_replace('\\', '/', $value), "/ \t\n\r\0\x0B");
    if ($path === '') {
        return '';
    }

    return class_exists('PoffConfig')
        ? PoffConfig::slugify(basename($path))
        : cmsNormalizeRouteSlug(basename($path));
}

function cmsResolveSlugRouteInTree(
    string $rootDir,
    string $relativeDir,
    string $slug,
    int $depth = 0,
    bool $includeHidden = false,
    ?array &$scan = null
): ?array {
    $scan ??= [];
    if ($depth > 8 || !class_exists('PoffConfig')) {
        return null;
    }

    if ((!$includeHidden && cmsIsHiddenSystemPath($relativeDir)) || cmsPathHasSymlinkComponent($rootDir, $relativeDir)) {
        return null;
    }
    $directoryTarget = cmsResolvePhysicalTarget($rootDir, $relativeDir);
    if (!is_array($directoryTarget) || ($directoryTarget['type'] ?? '') !== 'folder') {
        return null;
    }
    $dir = (string) $directoryTarget['dir'];

    $tree = PoffConfig::readRouteTree($dir, $scan);
    foreach ($tree as $item) {
        if (!is_array($item) || (!$includeHidden && (($item['visible'] ?? true) === false))) {
            continue;
        }

        $name = trim((string) ($item['name'] ?? ''));
        if ($name === '' || (!$includeHidden && cmsIsHiddenSystemEntry($name))) {
            continue;
        }
        $routePath = trim((string) ($item['routePath'] ?? $item['path'] ?? $name), "/\\");
        $routeSlug = trim((string) ($item['routeSlug'] ?? ''));
        if ($routeSlug === '') {
            $routeSlug = cmsRouteSlugFromPath($routePath !== '' ? $routePath : $name);
        }
        $itemSlug = cmsNormalizeRouteSlug((string) ($item['slug'] ?? PoffConfig::slugify((string) ($item['title'] ?? $name))));
        $itemPath = trim((string) ($item['path'] ?? $name), "/\\");
        $itemRouteSlug = cmsRouteSlugFromPath($itemPath);
        $relativePath = $relativeDir !== '' ? trim($relativeDir, "/\\") . '/' . $itemPath : $itemPath;
        if (str_contains($relativePath, '..') || (!$includeHidden && cmsIsHiddenSystemPath($relativePath))) {
            continue;
        }
        $type = (string) ($item['type'] ?? 'file');

        if ($routeSlug === $slug || $itemSlug === $slug || $itemRouteSlug === $slug) {
            // A direct match returns before recursive directory validation.
            if (cmsPathHasSymlinkComponent($rootDir, $relativePath)
                || PoffFilesystemPathPolicy::crossesNodeBoundary($rootDir, $relativePath)) {
                continue;
            }
            return [
                'path' => $relativePath,
                'type' => $type === 'folder' ? 'folder' : 'file',
                'isFile' => $type !== 'folder',
                'slug' => (string) ($item['slug'] ?? $itemSlug),
                'routeSlug' => $routeSlug,
                'routePath' => $routePath,
            ];
        }

        if ($type === 'folder') {
            $found = cmsResolveSlugRouteInTree($rootDir, $relativePath, $slug, $depth + 1, $includeHidden, $scan);
            if ($found !== null) {
                return $found;
            }
        }
    }

    return null;
}

function cmsHandleNodeIdentityRoute(string $rootDir): void
{
    header('Cache-Control: no-store');
    try {
        $nodeId = PoffNodeIdentity::read($rootDir);
    } catch (RuntimeException) {
        cmsJsonResponse(['error' => 'Node identity is invalid.'], 500);
    }
    if ($nodeId === null) {
        cmsJsonResponse(['error' => 'Node identity not found.'], 404);
    }
    cmsJsonResponse(['nodeId' => $nodeId]);
}

function cmsHandleResolveRoute(string $rootDir): void
{
    $workId = trim((string) ($_GET['workId'] ?? ''));
    if ($workId !== '') {
        $nodeId = trim((string) ($_GET['nodeId'] ?? ''));
        $validWorkId = class_exists('PoffConfig')
            ? PoffConfig::normalizeWorkId($workId) !== ''
            : preg_match('/^poff_[a-z0-9._-]{1,120}$/iD', $workId) === 1;
        if (
            PoffNodeIdentity::normalizeId($nodeId) === ''
            || !$validWorkId
        ) {
            cmsJsonResponse(['resolved' => false, 'error' => 'Invalid Work reference.'], 400);
        }

        try {
            $localNodeId = class_exists('PoffNodeIdentity') ? PoffNodeIdentity::read($rootDir) : null;
        } catch (Throwable) {
            cmsJsonResponse(['resolved' => false, 'error' => 'Node identity is invalid.'], 500);
        }
        if ($localNodeId === null || !hash_equals($localNodeId, $nodeId)) {
            cmsJsonResponse(['resolved' => false, 'error' => 'Node or Work not found.'], 404);
        }
        if (!class_exists('PoffConfig')) {
            cmsJsonResponse(['resolved' => false, 'error' => 'Work resolver unavailable.'], 503);
        }

        $includeHiddenWorks = (string) ($_GET['edit'] ?? '') === 'true'
            && function_exists('cmsIsEditorAuthenticated')
            && cmsIsEditorAuthenticated($rootDir);
        $matches = PoffConfig::findWorkLocationsById($rootDir, $workId, $includeHiddenWorks);
        if ($matches === []) {
            cmsJsonResponse(['resolved' => false, 'error' => 'Node or Work not found.'], 404);
        }
        if (count($matches) > 1) {
            cmsJsonResponse([
                'resolved' => false,
                'ambiguous' => true,
                'error' => 'Work ID matches more than one visible Work.',
                'nodeId' => $nodeId,
                'workId' => $workId,
                'matches' => $matches,
            ], 409);
        }

        $match = $matches[0];
        if (($_GET['open'] ?? '') === '1') {
            $target = $match['type'] === 'folder' ? 'path' : 'file';
            $url = '?view=1&' . $target . '=' . rawurlencode((string) $match['path']);
            if ($includeHiddenWorks) {
                $url .= '&edit=true';
            }
            header('Cache-Control: no-store');
            header('Location: ' . $url, true, 302);
            exit;
        }
        cmsJsonResponse([
            'resolved' => true,
            'nodeId' => $nodeId,
            'workId' => $workId,
            'path' => (string) $match['path'],
            'type' => (string) $match['type'],
            'isFile' => (string) $match['type'] !== 'folder',
        ]);
    }

    $slug = cmsNormalizeRouteSlug((string) ($_GET['slug'] ?? $_GET['route'] ?? ''));
    if ($slug === '' || str_contains($slug, '..')) {
        cmsJsonResponse(['resolved' => false, 'error' => 'Invalid route.'], 400);
    }

    $includeHidden = (string) ($_GET['edit'] ?? '') === 'true'
        && function_exists('cmsIsEditorAuthenticated')
        && cmsIsEditorAuthenticated($rootDir);
    $resolved = cmsResolveSlugRouteInTree($rootDir, '', $slug, 0, $includeHidden);
    if ($resolved === null) {
        cmsJsonResponse(['resolved' => false, 'error' => 'Route not found.'], 404);
    }

    cmsJsonResponse(['resolved' => true] + $resolved);
}

/** Public fields consumed by the remote presentation adapter. */
function cmsPublicSnapshotContext(array $context): array
{
    $work = is_array($context['work'] ?? null) ? $context['work'] : [];
    $layout = is_array($work['layout'] ?? null) ? $work['layout'] : [];
    $publicLayout = [];
    foreach (['sectionTemplate', 'defaultSectionTemplate', 'css', 'js'] as $key) {
        if (is_string($layout[$key] ?? null)) {
            $publicLayout[$key] = $layout[$key];
        }
    }
    return [
        'title' => (string) ($context['title'] ?? ''),
        'mimeType' => (string) ($context['mimeType'] ?? ''),
        'work' => ['type' => (string) ($work['type'] ?? ''), 'layout' => $publicLayout],
    ];
}

function cmsHandleSnapshotRoute(string $rootDir): void
{
    $hasNodeId = array_key_exists('nodeId', $_GET);
    $hasWorkId = array_key_exists('workId', $_GET);
    $identityNodeId = '';
    $identityWorkId = '';
    if ($hasNodeId || $hasWorkId) {
        if (!$hasNodeId || !$hasWorkId || array_key_exists('file', $_GET) || array_key_exists('path', $_GET)) {
            cmsJsonResponse(['resolved' => false, 'error' => 'Invalid Work snapshot reference.'], 400);
        }
        $nodeId = class_exists('PoffNodeIdentity') ? PoffNodeIdentity::normalizeId($_GET['nodeId']) : '';
        $workId = is_string($_GET['workId']) || is_numeric($_GET['workId'])
            ? trim((string) $_GET['workId'])
            : '';
        $validWorkId = class_exists('PoffConfig')
            ? PoffConfig::normalizeWorkId($workId) !== ''
            : preg_match('/^poff_[a-z0-9._-]{1,120}$/iD', $workId) === 1;
        if ($nodeId === '' || !$validWorkId) {
            cmsJsonResponse(['resolved' => false, 'error' => 'Invalid Work snapshot reference.'], 400);
        }
        $identityNodeId = $nodeId;
        $identityWorkId = $workId;
        if (!class_exists('PoffNodeIdentity') || !class_exists('PoffConfig')) {
            cmsJsonResponse(['resolved' => false, 'error' => 'Work resolver unavailable.'], 503);
        }
        try {
            $localNodeId = PoffNodeIdentity::read($rootDir);
        } catch (Throwable) {
            cmsJsonResponse(['resolved' => false, 'error' => 'Node identity is invalid.'], 500);
        }
        if ($localNodeId === null || !hash_equals($localNodeId, $nodeId)) {
            cmsJsonResponse(['resolved' => false, 'error' => 'Node or Work not found.'], 404);
        }
        try {
            $matches = PoffConfig::findWorkLocationsById($rootDir, $workId, false);
        } catch (LengthException) {
            cmsJsonResponse(['resolved' => false, 'error' => 'Work resolver exceeds safe limits.'], 413);
        }
        if ($matches === []) {
            cmsJsonResponse(['resolved' => false, 'error' => 'Node or Work not found.'], 404);
        }
        if (count($matches) !== 1) {
            cmsJsonResponse(['resolved' => false, 'ambiguous' => true, 'error' => 'Work identity is ambiguous.'], 409);
        }
        if (($matches[0]['type'] ?? '') !== 'file') {
            cmsJsonResponse(['resolved' => false, 'error' => 'Folder snapshots are not available through this route.'], 404);
        }
        $requestedPath = trim((string) ($matches[0]['path'] ?? ''));
    } else {
        $requestedPath = $_GET['file'] ?? $_GET['path'] ?? '';
        if (!is_string($requestedPath)) {
            cmsJsonResponse(['resolved' => false, 'error' => 'Invalid path.'], 400);
        }
    }
    $snapshotTarget = cmsResolveViewerSnapshotTarget($rootDir, $requestedPath);
    if ($snapshotTarget === null) {
        cmsJsonResponse(['resolved' => false, 'error' => 'Invalid path.'], 400);
    }

    $resolved = $snapshotTarget['target'];
    if (empty($resolved['path'])) {
        cmsJsonResponse(['resolved' => false, 'error' => 'Snapshot not available.'], 404);
    }

    $relativePath = $snapshotTarget['relativePath'];
    $snapshot = buildFileViewerSnapshotPayload(
        $relativePath,
        (string) $resolved['path'],
        null,
        class_exists('PoffConfig') ? cmsResolveConfiguredTreeItem($rootDir, $relativePath) : null,
        $rootDir
    );

    $response = [
        'resolved' => true,
        'kind' => $snapshot['type'],
        'renderedHtml' => $snapshot['renderedHtml'],
        'assetsBaseUrl' => cmsCurrentRequestBaseUrl(),
        'meta' => [
            'title' => $snapshot['title'],
            'type' => $snapshot['type'],
            'path' => $snapshot['path'],
        ],
        'context' => cmsPublicSnapshotContext($snapshot['snapshotContext']),
    ];
    if ($identityNodeId !== '' && $identityWorkId !== '') {
        $response['nodeId'] = $identityNodeId;
        $response['workId'] = $identityWorkId;
    }
    cmsJsonResponse($response);
}
