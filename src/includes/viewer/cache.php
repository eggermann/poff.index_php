<?php

function cmsFolderViewerCacheDirectory(bool $create = true): string
{
    static $cacheDir = null;

    if (is_string($cacheDir) && $cacheDir !== '') {
        return !is_link($cacheDir) && is_dir($cacheDir) ? $cacheDir : '';
    }

    $temporaryRoot = realpath(sys_get_temp_dir());
    $projectRoot = function_exists('cmsProjectRootDir')
        ? realpath(cmsProjectRootDir())
        : realpath(getcwd() ?: '.');
    if (!is_string($temporaryRoot) || !is_string($projectRoot)) {
        return '';
    }

    $candidate = $temporaryRoot . DIRECTORY_SEPARATOR . 'poff-folder-viewer-cache-' . sha1($projectRoot);
    if (!$create) {
        return !is_link($candidate) && is_dir($candidate) && realpath($candidate) === $candidate
            ? $candidate : '';
    }
    if (is_link($candidate)
        || (!is_dir($candidate) && !@mkdir($candidate, 0700) && !is_dir($candidate))
        || is_link($candidate)
        || !@chmod($candidate, 0700)) {
        return '';
    }
    $resolvedCacheDir = realpath($candidate);
    if ($resolvedCacheDir !== $candidate) {
        return '';
    }
    $cacheDir = $resolvedCacheDir;
    return $cacheDir;
}

function cmsFolderViewerCachePath(string $fullPath, string $relativePath, bool $create = true): string
{
    $cacheDir = cmsFolderViewerCacheDirectory($create);
    return $cacheDir === '' ? '' : $cacheDir . DIRECTORY_SEPARATOR . sha1('tree-v2|' . $fullPath . '|' . $relativePath) . '.json';
}
