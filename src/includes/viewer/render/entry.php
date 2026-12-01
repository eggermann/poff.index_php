<?php
/**
 * Viewer rendering: HTML output for files and folders.
 */

function cmsFindConfirmedVirtualWork(string $rootDir, string $relativePath, bool $includeHidden, ?array $rootEntry): ?array
{
    $addresses = PoffRemoteNodeAddresses::load($rootDir);
    if ($addresses === []) {
        return null;
    }

    $virtualEntry = $rootEntry;
    $root = realpath($rootDir);
    for ($parent = dirname($relativePath); $parent !== '.' && $root !== false; $parent = dirname($parent)) {
        $folder = realpath($root . DIRECTORY_SEPARATOR . $parent);
        if ($folder === false || !str_starts_with($folder, rtrim($root, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR) || !is_dir($folder)) {
            continue;
        }
        $config = PoffConfig::read($folder, PoffConfig::MAX_FOLDER_DIRECTORY_ENTRIES);
        $tree = is_array($config['tree'] ?? null) ? $config['tree'] : [];
        $candidate = cmsResolveConfiguredTreeItemInList($tree, $relativePath, $parent, $includeHidden);
        if (($candidate['resolvedPath'] ?? '') === $relativePath) {
            $virtualEntry = $candidate;
            break;
        }
    }
    if ($virtualEntry === null || (!$includeHidden && ($virtualEntry['visible'] ?? true) === false)) {
        return null;
    }
    $url = PoffRemoteNodeAddresses::workUrl($addresses, $virtualEntry);
    if ($url === '') {
        return null;
    }
    $virtualEntry['linkUrl'] = $url;
    return $virtualEntry;
}

function cmsViewerCanShowHiddenVirtualItems(string $rootDir, string $relativePath): bool
{
    if ((string) ($_GET['edit'] ?? '') !== 'true'
        || !function_exists('cmsIsEditorAuthenticated')
        || !function_exists('cmsEditModeAllowedForDirectory')) {
        return false;
    }

    $resolvedRoot = realpath($rootDir);
    if (!is_string($resolvedRoot) || !is_dir($resolvedRoot)) {
        return false;
    }

    $candidate = $resolvedRoot . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relativePath);
    $directory = dirname($candidate);
    while ($directory !== '' && $directory !== DIRECTORY_SEPARATOR) {
        $resolvedDirectory = realpath($directory);
        if (is_string($resolvedDirectory) && is_dir($resolvedDirectory)) {
            $rootPrefix = rtrim($resolvedRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
            if ($resolvedDirectory !== $resolvedRoot && !str_starts_with($resolvedDirectory, $rootPrefix)) {
                return false;
            }
            return cmsEditModeAllowedForDirectory($resolvedDirectory, $resolvedRoot)
                && cmsIsEditorAuthenticated($resolvedRoot);
        }
        $parent = dirname($directory);
        if ($parent === $directory) {
            break;
        }
        $directory = $parent;
    }

    return false;
}

function renderViewer(string $baseDir, string $requestedPath): void
{
    try {
        $relativePath = sanitizeRelativePath($requestedPath);
        if (cmsIsHiddenSystemPath($relativePath)) {
            http_response_code(404);
            echo 'Path not found.';
            return;
        }

        if (strpos($relativePath, '..') !== false) {
            http_response_code(400);
            echo 'Invalid path.';
            return;
        }

        if (cmsPathHasSymlinkComponent($baseDir, $relativePath)) {
            http_response_code(404);
            echo 'Path not found.';
            return;
        }

        $fullPath = rtrim($baseDir, DIRECTORY_SEPARATOR);
        if ($relativePath !== '') {
            $fullPath .= DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relativePath);
        }
        $physicalTarget = cmsResolvePhysicalTarget($baseDir, $relativePath);
        if (is_array($physicalTarget)) {
            $fullPath = (string) ($physicalTarget['path'] ?? $physicalTarget['dir'] ?? $fullPath);
        } elseif (file_exists($fullPath) || is_link($fullPath)) {
            http_response_code(404);
            echo 'Path not found.';
            return;
        }
        if (!file_exists($fullPath)) {
            $includeHiddenVirtualItems = cmsViewerCanShowHiddenVirtualItems($baseDir, $relativePath);
            $virtualConfig = class_exists('PoffConfig')
                ? cmsResolveConfiguredTreeItem($baseDir, $relativePath, $includeHiddenVirtualItems)
                : null;
            $virtualType = strtolower(trim((string) (($virtualConfig['kind'] ?? ($virtualConfig['type'] ?? '')))));
            $virtualTarget = is_array($virtualConfig) ? cmsConfiguredTreeLinkTarget($virtualConfig) : '';
            $virtualRenderedHtml = is_array($virtualConfig) ? trim((string) ($virtualConfig['renderedHtml'] ?? '')) : '';
            $confirmed = class_exists('PoffConfig') ? cmsFindConfirmedVirtualWork(
                $baseDir,
                $relativePath,
                $includeHiddenVirtualItems,
                $virtualConfig
            ) : null;
            if ($confirmed !== null) {
                renderFileViewer($relativePath, $fullPath, null, $confirmed, $baseDir);
                return;
            }
            if (is_array($virtualConfig) && $virtualType !== 'folder' && ($virtualTarget !== '' || $virtualRenderedHtml !== '')) {
                renderFileViewer($relativePath, $fullPath, null, $virtualConfig, $baseDir);
                return;
            }
            http_response_code(404);
            echo 'Path not found.';
            return;
        }

        if (is_dir($fullPath)) {
            renderFolderViewer($relativePath, $fullPath, $baseDir);
            return;
        }

        renderFileViewer($relativePath, $fullPath, null, null, $baseDir);
    } catch (LengthException) {
        http_response_code(413);
        header('Content-Type: text/html; charset=UTF-8');
        echo '<main><h1>Folder is too large to display</h1><p>The complete view exceeds PageOff’s safe tree limits.</p></main>';
    }
}
