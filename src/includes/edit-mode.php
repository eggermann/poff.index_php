<?php
require_once __DIR__ . '/Core/FilesystemPathPolicy.php';

function cmsEditModeDeniedMarkers(): array
{
    return ['.edit.not-allow', 'edit.not-allow'];
}

function cmsEditModeAllowedForDirectory(string $directory, ?string $scopeRoot = null): bool
{
    $current = realpath($directory);
    if ($current === false || !is_dir($current)) {
        return false;
    }

    $root = null;
    if ($scopeRoot !== null) {
        $root = realpath($scopeRoot);
        if (!is_string($root) || !is_dir($root)) {
            return false;
        }

        $rootPrefix = rtrim($root, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
        if ($current !== $root && !str_starts_with($current, $rootPrefix)) {
            return false;
        }
    }

    while ($current !== false) {
        foreach (cmsEditModeDeniedMarkers() as $marker) {
            if (is_file($current . DIRECTORY_SEPARATOR . $marker)) {
                return false;
            }
        }

        if ($root !== null && $current === $root) {
            return true;
        }

        if ($root !== null && PoffFilesystemPathPolicy::hasNodeBoundaryMarker($current)) {
            return false;
        }

        $parent = dirname($current);
        if ($parent === $current) {
            break;
        }
        $current = realpath($parent);
    }

    return $root === null;
}
